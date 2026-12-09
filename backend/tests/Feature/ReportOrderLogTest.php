<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportOrderLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_analytics_returns_orders_in_selected_range_including_voided_orders(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(12, 0));
        $owner = $this->createUser('owner');
        $cashier = $this->createUser('cashier');
        $selectedOrder = $this->createOrder($cashier, '2026-12-03 10:00:00');
        $voidedOrder = $this->createOrder($cashier, '2026-12-05 10:00:00', 'Duplicate order');
        $outsideOrder = $this->createOrder($cashier, '2026-12-06 10:00:00');

        $response = $this->actingAs($owner)->getJson('/api/reports/analytics?from=2026-12-03&to=2026-12-05');

        $response->assertOk()
            ->assertJsonCount(2, 'orders')
            ->assertJsonFragment(['order_id' => $selectedOrder->order_id])
            ->assertJsonFragment(['order_id' => $voidedOrder->order_id])
            ->assertJsonMissing(['order_id' => $outsideOrder->order_id])
            ->assertJsonPath('period_orders', 1)
            ->assertJsonPath('period_sales', 100);
    }

    public function test_daily_order_log_only_returns_orders_from_today(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(12, 0));
        $cashier = $this->createUser('cashier');
        $yesterdayOrder = $this->createOrder($cashier, '2026-12-08 23:59:59');
        $todayOrder = $this->createOrder($cashier, '2026-12-09 00:00:00');

        $response = $this->actingAs($cashier)->getJson('/api/reports/daily');

        $response->assertOk()
            ->assertJsonCount(1, 'recent_orders')
            ->assertJsonFragment(['order_id' => $todayOrder->order_id])
            ->assertJsonMissing(['order_id' => $yesterdayOrder->order_id]);
    }

    private function createUser(string $role): User
    {
        static $employeeNumber = 0;

        return User::create([
            'name' => ucfirst($role),
            'employee_no' => $role.'-'.++$employeeNumber,
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function createOrder(User $cashier, string $createdAt, ?string $voidReason = null): Order
    {
        return Order::create([
            'order_id' => (string) Str::uuid(),
            'cashier_id' => $cashier->id,
            'payment_method' => 'cash',
            'total' => 100,
            'void_reason' => $voidReason,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
