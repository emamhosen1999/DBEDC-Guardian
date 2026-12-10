<?php

namespace App\Http\Controllers;

use App\Models\HRM\LeaveLedger;
use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Access\DepartmentScope;
use App\Services\Leave\LeaveBalanceSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LeaveBalanceController extends Controller
{
    /**
     * Per-type balances use ledger transactions when tracked and legacy entitlement otherwise.
     */
    public function index(Request $request): JsonResponse
    {
        $year = (int) $request->input('year', now()->year);
        $requestedUserId = $this->requestedUserId($request);

        $targetUser = User::query()->find($requestedUserId);
        $leaveTypes = LeaveSetting::query()->where('type', '!=', 'Weekend')->orderBy('type')->get();
        $summary = $targetUser
            ? app(LeaveBalanceSummaryService::class)
                ->summarize(collect([$targetUser]), $leaveTypes, $year)[(string) $targetUser->getKey()] ?? null
            : null;
        $ledgerByType = LeaveLedger::query()
            ->where('user_id', $requestedUserId)
            ->where('period_year', $year)
            ->get();

        $ledgerByType = $ledgerByType->groupBy('leave_type');
        $balances = $leaveTypes->map(function (LeaveSetting $leaveType) use ($ledgerByType, $summary) {
            $typeId = (int) $leaveType->id;
            $txns = $ledgerByType->get($typeId, collect());
            $sum = fn (array $kinds) => (float) $txns->whereIn('txn_type', $kinds)->sum('amount');
            $balance = $summary['by_type'][$typeId] ?? [
                'allocated' => 0,
                'used' => 0,
                'balance' => 0,
            ];
            $entitled = $txns->isNotEmpty() ? $sum(['opening']) : (float) ($leaveType->days ?? 0);
            $accrued = $sum(['accrual']);
            $carried = $sum(['carry_forward']);
            $taken = (float) $balance['used'];
            $remaining = (float) $balance['balance'];

            return [
                'leave_type_id' => $typeId,
                'type' => $leaveType->type,
                'entitled' => round($entitled, 1),
                'accrued' => round($accrued, 1),
                'carried' => round($carried, 1),
                'taken' => round($taken, 1),
                'remaining' => round($remaining, 1),
            ];
        })->values();

        return response()->json([
            'year' => $year,
            'user_id' => $requestedUserId,
            'balances' => $balances->values(),
        ]);
    }

    /**
     * Immutable ledger transaction history for a user/year (admin/self).
     */
    public function ledger(Request $request): JsonResponse
    {
        $year = (int) $request->input('year', now()->year);
        $requestedUserId = $this->requestedUserId($request);

        $types = LeaveSetting::pluck('type', 'id');

        $rows = LeaveLedger::query()
            ->where('user_id', $requestedUserId)
            ->where('period_year', $year)
            ->orderByDesc('id')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'type' => $types[$r->leave_type] ?? 'Unknown',
                'txn_type' => $r->txn_type,
                'amount' => (float) $r->amount,
                'balance_after' => (float) $r->balance_after,
                'reason' => $r->reason,
                'created_at' => optional($r->created_at)->toDateTimeString(),
            ]);

        return response()->json([
            'year' => $year,
            'user_id' => $requestedUserId,
            'transactions' => $rows,
        ]);
    }

    private function requestedUserId(Request $request): string
    {
        $actor = Auth::user();
        $requestedUserId = (string) ($request->input('user_id') ?: $actor->getKey());

        if ($requestedUserId !== (string) $actor->getKey()
            && (! ($actor->can('leaves.approve') || $actor->can('leaves.manage'))
                || ! app(DepartmentScope::class)->canActOn($actor, $requestedUserId))) {
            return (string) $actor->getKey();
        }

        return $requestedUserId;
    }
}
