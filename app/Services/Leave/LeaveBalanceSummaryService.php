<?php

namespace App\Services\Leave;

use App\Models\HRM\LeaveLedger;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeaveBalanceSummaryService
{
    /**
     * @return array<string, array{total_allocated: int|float, total_used: int|float, total_balance: int|float, by_type: array<int, array{allocated: int|float, used: int|float, pending: int|float, rejected: int|float, balance: int|float}>}>
     */
    public function summarize(Collection $users, Collection $leaveTypes, int $year, ?Collection $leaveRecords = null): array
    {
        $userIds = $users->map(fn (User $user): string => (string) $user->getKey())->unique()->values();

        if ($userIds->isEmpty()) {
            return [];
        }

        $ledgerByUserAndType = Schema::hasTable('leave_ledger')
            ? LeaveLedger::query()
                ->whereIn('user_id', $userIds)
                ->where('period_year', $year)
                ->orderBy('id')
                ->get()
                ->groupBy(fn (LeaveLedger $entry): string => (string) $entry->user_id)
                ->map(fn (Collection $entries): Collection => $entries->groupBy(fn (LeaveLedger $entry): int => (int) $entry->leave_type))
            : collect();

        $recordsByUserAndType = $this->leaveRecords($userIds, $year, $leaveRecords)
            ->groupBy(fn (object $leave): string => (string) $leave->user_id)
            ->map(fn (Collection $records): Collection => $records->groupBy('leave_type'));

        $summaries = [];

        foreach ($users as $user) {
            $userId = (string) $user->getKey();
            $byType = [];

            foreach ($leaveTypes as $leaveType) {
                $typeId = (int) $leaveType->id;
                $ledgerEntries = $ledgerByUserAndType->get($userId, collect())->get($typeId, collect());
                $leaveRows = $recordsByUserAndType->get($userId, collect())->get($typeId, collect());
                $approvedDays = $this->sumLeaveStatuses($leaveRows, ['approved']);

                if ($ledgerEntries->isNotEmpty()) {
                    $allocated = $this->sumTransactionTypes($ledgerEntries, ['opening', 'accrual', 'carry_forward']);
                    $ledgerUsed = max(0.0, -$this->sumTransactionTypes($ledgerEntries, ['consumption', 'consumption_reversal']));
                    $unpostedApprovedDays = max(0.0, $approvedDays - $ledgerUsed);
                    $used = $ledgerUsed + $unpostedApprovedDays;
                    $balance = (float) $ledgerEntries->last()->balance_after - $unpostedApprovedDays;
                } else {
                    $allocated = (float) ($leaveType->days ?? 0);
                    $used = $approvedDays;
                    $balance = max(0.0, $allocated - $used);
                }

                $byType[$typeId] = [
                    'allocated' => $this->normalizeDays($allocated),
                    'used' => $this->normalizeDays($used),
                    'pending' => $this->normalizeDays($this->sumLeaveStatuses($leaveRows, ['new', 'pending'])),
                    'rejected' => $this->normalizeDays($this->sumLeaveStatuses($leaveRows, ['declined', 'rejected'])),
                    'balance' => $this->normalizeDays($balance),
                ];
            }

            $summaries[$userId] = [
                'total_allocated' => $this->normalizeDays(array_sum(array_column($byType, 'allocated'))),
                'total_used' => $this->normalizeDays(array_sum(array_column($byType, 'used'))),
                'total_balance' => $this->normalizeDays(array_sum(array_column($byType, 'balance'))),
                'by_type' => $byType,
            ];
        }

        return $summaries;
    }

    /**
     * @param  array<int, string>  $transactionTypes
     */
    private function sumTransactionTypes(Collection $entries, array $transactionTypes): float
    {
        return (float) $entries->whereIn('txn_type', $transactionTypes)->sum('amount');
    }

    /**
     * @param  array<int, string>  $statuses
     */
    private function sumLeaveStatuses(Collection $leaves, array $statuses): float
    {
        return (float) $leaves
            ->filter(fn (object $leave): bool => in_array(strtolower((string) $leave->status), $statuses, true))
            ->sum('no_of_days');
    }

    private function normalizeDays(int|float|string|null $days): int|float
    {
        $normalized = round((float) ($days ?? 0), 1);

        return floor($normalized) === $normalized ? (int) $normalized : $normalized;
    }

    /**
     * @param  Collection<int, string>  $userIds
     */
    private function leaveRecords(Collection $userIds, int $year, ?Collection $leaveRecords): Collection
    {
        if ($leaveRecords !== null) {
            return $leaveRecords;
        }

        if (! Schema::hasTable('leaves')) {
            return collect();
        }

        $userColumn = Schema::hasColumn('leaves', 'user_id')
            ? 'user_id'
            : (Schema::hasColumn('leaves', 'user') ? 'user' : null);

        if ($userColumn === null) {
            return collect();
        }

        return DB::table('leaves')
            ->whereIn($userColumn, $userIds)
            ->whereYear('from_date', $year)
            ->get([
                "{$userColumn} as user_id",
                'leave_type',
                'status',
                'no_of_days',
            ]);
    }
}
