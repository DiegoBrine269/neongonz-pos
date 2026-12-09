<?php

use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
 * GET /api/dashboard?date=YYYY-MM-DD: todo se calcula respecto a la fecha que
 * manda el navegador (su "hoy").
 */

const DASHBOARD_TODAY = '2026-12-09';

function dashboard(array $query = ['date' => DASHBOARD_TODAY])
{
    return test()->getJson('/api/dashboard?'.http_build_query($query))->assertOk();
}

/** Orden con estado, fecha y total. */
function dashboardOrder(string $date, string|float $total, int $status = OrderStatus::IN_PROGRESS, array $attributes = []): Order
{
    return Order::factory()->create([
        'order_status_id' => orderStatusId($status),
        'order_date' => $date,
        'total' => $total,
        ...$attributes,
    ]);
}

function dashboardPayment(Order $order, string $date, string|float $amount, string $method = 'efectivo'): Payment
{
    return Payment::factory()->for($order)->create([
        'payment_date' => $date, 'amount' => $amount, 'method' => $method,
    ]);
}

it('pide sesión', function () {
    $this->getJson('/api/dashboard')->assertUnauthorized();
});

describe('con sesión', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());
    });

    it('valida la fecha', function () {
        $this->getJson('/api/dashboard?date=hoy')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);
    });

    it('sin datos responde todo en cero', function () {
        dashboard()
            ->assertJsonPath('date', DASHBOARD_TODAY)
            ->assertJsonPath('today', [
                'collected' => '0.00', 'payments_count' => 0, 'orders_count' => 0,
                'sold' => '0.00', 'average_ticket' => '0.00',
            ])
            ->assertJsonPath('receivable', ['amount' => '0.00', 'orders_count' => 0])
            ->assertJsonCount(30, 'daily')
            ->assertJsonPath('daily.0.date', '2026-11-10')
            ->assertJsonPath('daily.29', ['date' => DASHBOARD_TODAY, 'collected' => '0.00', 'sold' => '0.00', 'orders' => 0])
            ->assertJsonPath('payment_methods', [])
            ->assertJsonPath('top_products', [])
            ->assertJsonPath('recent_orders', [])
            ->assertJsonPath('upcoming_deliveries', [])
            ->assertJsonCount(4, 'pipeline');
    });

    it('cobrado de hoy: suma los pagos con fecha de hoy, aunque la orden sea de otro día', function () {
        $old = dashboardOrder('2026-11-01', 1000);
        dashboardPayment($old, DASHBOARD_TODAY, 300);
        dashboardPayment($old, DASHBOARD_TODAY, 150.50, 'transferencia');
        dashboardPayment($old, '2026-12-08', 200); // ayer
        // Pago de una orden cancelada: se recibió, cuenta
        dashboardPayment(dashboardOrder('2026-12-01', 100, OrderStatus::CANCELLED), DASHBOARD_TODAY, 100);

        dashboard()
            ->assertJsonPath('today.collected', '550.50')
            ->assertJsonPath('today.payments_count', 3)
            ->assertJsonPath('yesterday.collected', '200.00');
    });

    it('órdenes y vendido de hoy por fecha de la orden, sin canceladas', function () {
        dashboardOrder(DASHBOARD_TODAY, 500);
        dashboardOrder(DASHBOARD_TODAY, 250, OrderStatus::PENDING_PAYMENT);
        dashboardOrder(DASHBOARD_TODAY, 9999, OrderStatus::CANCELLED);
        dashboardOrder('2026-12-08', 100);

        dashboard()
            ->assertJsonPath('today.orders_count', 2)
            ->assertJsonPath('today.sold', '750.00')
            ->assertJsonPath('today.average_ticket', '375.00')
            ->assertJsonPath('yesterday.orders_count', 1)
            ->assertJsonPath('yesterday.sold', '100.00');
    });

    it('el mes va del día 1 a hoy y se compara con el mismo tramo del mes pasado', function () {
        dashboardOrder('2026-12-01', 300);
        dashboardOrder(DASHBOARD_TODAY, 200);
        dashboardOrder('2026-12-10', 999); // después de hoy: no cuenta
        dashboardOrder('2026-11-05', 400);
        dashboardOrder('2026-11-20', 999); // después del día 9 del mes pasado: no cuenta

        dashboard()
            ->assertJsonPath('month.orders_count', 2)
            ->assertJsonPath('month.sold', '500.00')
            ->assertJsonPath('month.average_ticket', '250.00')
            ->assertJsonPath('previous_month.orders_count', 1)
            ->assertJsonPath('previous_month.sold', '400.00');
    });

    it('el tramo del mes pasado se recorta si ese mes es más corto', function () {
        dashboardOrder('2026-02-28', 100);
        dashboardOrder('2026-03-01', 999);

        dashboard(['date' => '2026-03-31'])
            ->assertJsonPath('previous_month.orders_count', 1)
            ->assertJsonPath('previous_month.sold', '100.00');
    });

    it('por cobrar: saldo de las órdenes no canceladas', function () {
        $partial = dashboardOrder('2026-12-01', 1000);
        dashboardPayment($partial, '2026-12-01', 400);
        dashboardOrder('2026-12-02', 250); // sin pagos
        $paid = dashboardOrder('2026-12-03', 300);
        dashboardPayment($paid, '2026-12-03', 300);
        dashboardOrder('2026-12-04', 800, OrderStatus::CANCELLED);

        dashboard()
            ->assertJsonPath('receivable.amount', '850.00')
            ->assertJsonPath('receivable.orders_count', 2);
    });

    it('gráfica diaria: 30 días con cobrado, vendido y órdenes', function () {
        $order = dashboardOrder('2026-12-07', 500);
        dashboardOrder('2026-12-07', 100);
        dashboardPayment($order, '2026-12-07', 200);
        dashboardPayment($order, DASHBOARD_TODAY, 50);
        dashboardPayment($order, '2026-11-09', 999); // hace 30 días: fuera

        $daily = dashboard()->json('daily');

        expect(collect($daily)->firstWhere('date', '2026-12-07'))->toBe([
            'date' => '2026-12-07', 'collected' => '200.00', 'sold' => '600.00', 'orders' => 2,
        ])
            ->and(end($daily)['collected'])->toBe('50.00')
            ->and(collect($daily)->sum(fn ($d) => (float) $d['collected']))->toBe(250.0);
    });

    it('métodos de pago del mes, de mayor a menor', function () {
        $order = dashboardOrder('2026-12-01', 5000);
        dashboardPayment($order, '2026-12-02', 100, 'efectivo');
        dashboardPayment($order, '2026-12-03', 50, 'efectivo');
        dashboardPayment($order, '2026-12-04', 1000, 'transferencia');
        dashboardPayment($order, '2026-11-30', 999, 'tarjeta_debito'); // mes pasado

        dashboard()->assertJsonPath('payment_methods', [
            ['method' => 'transferencia', 'label' => 'Transferencia', 'amount' => '1000.00', 'payments' => 1],
            ['method' => 'efectivo', 'label' => 'Efectivo', 'amount' => '150.00', 'payments' => 2],
        ]);
    });

    it('órdenes en curso por estado, sin finalizadas ni canceladas', function () {
        dashboardOrder('2026-12-01', 1, OrderStatus::PENDING_PAYMENT);
        dashboardOrder('2026-12-01', 1, OrderStatus::IN_PROGRESS);
        dashboardOrder('2026-12-01', 1, OrderStatus::IN_PROGRESS);
        dashboardOrder('2026-12-01', 1, OrderStatus::FINISHED);
        dashboardOrder('2026-12-01', 1, OrderStatus::CANCELLED);

        dashboard()->assertJsonPath('pipeline', [
            ['id' => 1, 'name' => 'Pendiente de pago', 'orders' => 1],
            ['id' => 2, 'name' => 'Por confirmar diseño', 'orders' => 0],
            ['id' => 3, 'name' => 'En proceso', 'orders' => 2],
            ['id' => 4, 'name' => 'Lista para entrega', 'orders' => 0],
        ]);
    });

    it('productos más vendidos del mes por importe, sin canceladas', function () {
        $letrero = Product::factory()->create(['name' => 'Letrero']);
        $taza = Product::factory()->create(['name' => 'Taza']);
        $a = dashboardOrder('2026-12-02', 0);
        $b = dashboardOrder('2026-12-05', 0);
        OrderItem::factory()->for($a)->for($letrero)->create(['quantity' => 1, 'subtotal' => 1500]);
        OrderItem::factory()->for($b)->for($letrero)->create(['quantity' => 2, 'subtotal' => 900]);
        OrderItem::factory()->for($a)->for($taza)->create(['quantity' => 10, 'subtotal' => 1200]);
        // Cancelada y del mes pasado: no cuentan
        OrderItem::factory()->for(dashboardOrder('2026-12-03', 0, OrderStatus::CANCELLED))->for($taza)->create(['subtotal' => 99999]);
        OrderItem::factory()->for(dashboardOrder('2026-11-03', 0))->for($taza)->create(['subtotal' => 99999]);

        dashboard()->assertJsonPath('top_products', [
            ['product_id' => $letrero->id, 'name' => 'Letrero', 'amount' => '2400.00', 'quantity' => '3.00', 'orders' => 2],
            ['product_id' => $taza->id, 'name' => 'Taza', 'amount' => '1200.00', 'quantity' => '10.00', 'orders' => 1],
        ]);
    });

    it('últimas órdenes: las 8 más recientes con cliente, estado y lo pagado', function () {
        $orders = collect(range(1, 10))->map(fn () => dashboardOrder('2026-12-01', 100));
        dashboardPayment($orders->last(), '2026-12-01', 40);

        $response = dashboard()
            ->assertJsonCount(8, 'recent_orders')
            ->assertJsonPath('recent_orders.0.id', $orders->last()->id)
            ->assertJsonPath('recent_orders.0.paid', '40.00')
            ->assertJsonStructure(['recent_orders' => [['id', 'order_date', 'total', 'paid', 'customer' => ['first_name'], 'status' => ['name']]]]);

        expect($response->json('recent_orders.7.id'))->toBe($orders[2]->id);
    });

    it('próximas entregas: de hoy a 7 días, en orden, sin canceladas', function () {
        $order = dashboardOrder('2026-12-01', 100);
        $later = Delivery::factory()->for($order)->create(['delivery_datetime' => '2026-12-15 10:00']);
        $soon = Delivery::factory()->for(dashboardOrder('2026-12-01', 100))->create(['delivery_datetime' => DASHBOARD_TODAY.' 08:00']);
        Delivery::factory()->for(dashboardOrder('2026-12-01', 100))->create(['delivery_datetime' => '2026-12-08 18:00']); // ayer
        Delivery::factory()->for(dashboardOrder('2026-12-01', 100))->create(['delivery_datetime' => '2026-12-16 09:00']); // en 7 días
        Delivery::factory()->for(dashboardOrder('2026-12-01', 100, OrderStatus::CANCELLED))->create(['delivery_datetime' => '2026-12-10 09:00']);

        dashboard()
            ->assertJsonCount(2, 'upcoming_deliveries')
            ->assertJsonPath('upcoming_deliveries.0.id', $soon->id)
            ->assertJsonPath('upcoming_deliveries.0.delivery_datetime', DASHBOARD_TODAY.' 08:00')
            ->assertJsonPath('upcoming_deliveries.1.id', $later->id)
            ->assertJsonStructure(['upcoming_deliveries' => [['order' => ['id', 'customer' => ['first_name']], 'station' => ['name']]]]);
    });

    it('sin fecha usa la de hoy del servidor', function () {
        $this->travelTo('2026-12-09 12:00');

        dashboard([])->assertJsonPath('date', '2026-12-09');
    });
});
