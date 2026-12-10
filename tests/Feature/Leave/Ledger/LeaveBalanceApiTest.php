<?php

namespace Tests\Feature\Leave\Ledger;

use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Leave\LeaveLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class LeaveBalanceApiTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function it_returns_per_type_balances_for_a_user(): void
    {
        Permission::findOrCreate('leave.own.view');
        $u = User::factory()->create();
        $u->givePermissionTo('leave.own.view');
        $t = LeaveSetting::create(['type' => 'Casual', 'days' => 10, 'accrual_rate' => 10]);
        $ledger = app(LeaveLedgerService::class);
        $ledger->post($u->id, $t->id, 2026, 'opening', 10);
        $ledger->post($u->id, $t->id, 2026, 'consumption', -2.5);

        $this->actingAs($u)
            ->getJson(route('leave-balances', ['user_id' => $u->id, 'year' => 2026]))
            ->assertOk()
            ->assertJsonPath('balances.0.type', 'Casual')
            ->assertJsonPath('balances.0.taken', 2.5)
            ->assertJsonPath('balances.0.remaining', 7.5);
    }

    /** @test */
    public function it_includes_default_entitlement_for_a_type_without_ledger_rows(): void
    {
        Permission::findOrCreate('leave.own.view');
        $u = User::factory()->create();
        $u->givePermissionTo('leave.own.view');
        $tracked = LeaveSetting::create(['type' => 'Casual', 'days' => 10, 'accrual_rate' => 10]);
        $untracked = LeaveSetting::create(['type' => 'Sick', 'days' => 6]);
        app(LeaveLedgerService::class)->post($u->id, $tracked->id, 2026, 'opening', 10);

        $response = $this->actingAs($u)
            ->getJson(route('leave-balances', ['user_id' => $u->id, 'year' => 2026]))
            ->assertOk();

        $balances = collect($response->json('balances'))->keyBy('leave_type_id');
        $this->assertEquals(10.0, $balances[$tracked->id]['remaining']);
        $this->assertEquals(6.0, $balances[$untracked->id]['entitled']);
        $this->assertEquals(6.0, $balances[$untracked->id]['remaining']);
    }

    /** @test */
    public function a_leave_manager_cannot_read_balances_or_ledger_outside_their_scope(): void
    {
        Permission::findOrCreate('leave.own.view');
        Permission::findOrCreate('leaves.manage');
        $manager = User::factory()->create();
        $otherUser = User::factory()->create();
        $manager->givePermissionTo(['leave.own.view', 'leaves.manage']);

        $this->actingAs($manager)
            ->getJson(route('leave-balances', ['user_id' => $otherUser->id, 'year' => 2026]))
            ->assertOk()
            ->assertJsonPath('user_id', $manager->id);

        $this->actingAs($manager)
            ->getJson(route('leave-ledger', ['user_id' => $otherUser->id, 'year' => 2026]))
            ->assertOk()
            ->assertJsonPath('user_id', $manager->id);
    }
}
