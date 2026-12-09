<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Payment;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Datos del dashboard (inicio). Todo se calcula respecto a `?date=YYYY-MM-DD`,
 * la fecha local del navegador: el servidor corre en UTC y order_date y
 * payment_date son fechas sin hora, así que "hoy" lo decide el cliente.
 *
 * - Cobrado = pagos por payment_date (incluye pagos de órdenes canceladas: es
 *   dinero que se recibió).
 * - Vendido y órdenes = por order_date, sin las canceladas.
 */
class DashboardController extends Controller
{
    /** Días de la gráfica diaria (incluye el día consultado). */
    public const DAYS = 30;

    /** Días hacia adelante de "Próximas entregas" (incluye hoy). */
    public const DELIVERY_DAYS = 7;

    public const RECENT_ORDERS = 8;

    public const TOP_PRODUCTS = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $today = Carbon::parse($validated['date'] ?? now()->toDateString())->startOfDay();
        $yesterday = $today->copy()->subDay();
        $monthStart = $today->copy()->startOfMonth();
        $previousMonthStart = $monthStart->copy()->subMonth();
        // El mismo tramo del mes pasado (1 al día de hoy, o al último día si ese mes es más corto)
        $previousMonthEnd = $previousMonthStart->copy()->day(min($today->day, $previousMonthStart->daysInMonth));

        return response()->json([
            'date' => $today->toDateString(),
            'today' => $this->period($today, $today),
            'yesterday' => $this->period($yesterday, $yesterday),
            'month' => $this->period($monthStart, $today),
            'previous_month' => $this->period($previousMonthStart, $previousMonthEnd),
            'receivable' => $this->receivable(),
            'daily' => $this->daily($today),
            'payment_methods' => $this->paymentMethods($monthStart, $today),
            'pipeline' => $this->pipeline(),
            'top_products' => $this->topProducts($monthStart, $today),
            'recent_orders' => $this->recentOrders(),
            'upcoming_deliveries' => $this->upcomingDeliveries($today),
        ]);
    }

    /** Cobrado, vendido, órdenes y ticket promedio entre dos fechas (inclusive). */
    private function period(Carbon $from, Carbon $to): array
    {
        $payments = Payment::query()->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()]);
        $orders = $this->activeOrders()->whereBetween('order_date', [$from->toDateString(), $to->toDateString()]);

        $ordersCount = (clone $orders)->count();
        $sold = $this->decimal((clone $orders)->sum('total'));

        return [
            'collected' => $this->money((clone $payments)->sum('amount')),
            'payments_count' => (clone $payments)->count(),
            'orders_count' => $ordersCount,
            'sold' => (string) $sold,
            'average_ticket' => $ordersCount > 0
                ? (string) $sold->dividedBy($ordersCount, 2, RoundingMode::HalfUp)
                : '0.00',
        ];
    }

    /** Saldo pendiente de las órdenes no canceladas. */
    private function receivable(): array
    {
        $pending = $this->activeOrders()->whereRaw('orders.total > '.self::PAID_SQL);

        return [
            'amount' => $this->money((clone $pending)->sum(DB::raw('orders.total - '.self::PAID_SQL))),
            'orders_count' => $pending->count(),
        ];
    }

    /** Cobrado, vendido y número de órdenes por día de los últimos DAYS días (con ceros). */
    private function daily(Carbon $today): array
    {
        $from = $today->copy()->subDays(self::DAYS - 1)->toDateString();
        $to = $today->toDateString();

        $collected = Payment::query()
            ->whereBetween('payment_date', [$from, $to])
            ->selectRaw('payment_date as day, sum(amount) as amount')
            ->groupBy('payment_date')
            ->pluck('amount', 'day');

        $orders = $this->activeOrders()
            ->whereBetween('order_date', [$from, $to])
            ->selectRaw('order_date as day, sum(total) as amount, count(*) as orders')
            ->groupBy('order_date')
            ->get()
            ->keyBy(fn ($row) => substr((string) $row->getRawOriginal('day'), 0, 10));

        $collected = $collected->mapWithKeys(fn ($amount, $day) => [substr((string) $day, 0, 10) => $amount]);

        $days = [];
        for ($day = $today->copy()->subDays(self::DAYS - 1); $day->lte($today); $day->addDay()) {
            $key = $day->toDateString();
            $row = $orders->get($key);
            $days[] = [
                'date' => $key,
                'collected' => $this->money($collected->get($key)),
                'sold' => $this->money($row?->getRawOriginal('amount')),
                'orders' => (int) ($row?->getRawOriginal('orders') ?? 0),
            ];
        }

        return $days;
    }

    /** Cobrado en el mes por método de pago, de mayor a menor. */
    private function paymentMethods(Carbon $from, Carbon $to): array
    {
        return Payment::query()
            ->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('method, sum(amount) as amount, count(*) as payments')
            ->groupBy('method')
            ->get()
            ->map(fn ($row) => [
                'method' => $row->method,
                'label' => Payment::METHODS[$row->method] ?? $row->method,
                'amount' => $this->money($row->getRawOriginal('amount')),
                'payments' => (int) $row->getRawOriginal('payments'),
            ])
            ->sortByDesc(fn ($row) => (float) $row['amount'])
            ->values()
            ->all();
    }

    /** Órdenes en curso por estado (sin finalizadas ni canceladas), en el orden del flujo. */
    private function pipeline(): array
    {
        $counts = Order::query()
            ->selectRaw('order_status_id, count(*) as orders')
            ->groupBy('order_status_id')
            ->pluck('orders', 'order_status_id');

        return collect([
            OrderStatus::PENDING_PAYMENT,
            OrderStatus::CONFIRMING_DESIGN,
            OrderStatus::IN_PROGRESS,
            OrderStatus::READY_FOR_DELIVERY,
        ])->map(fn (int $id) => [
            'id' => $id,
            'name' => OrderStatus::NAMES[$id],
            'orders' => (int) ($counts[$id] ?? 0),
        ])->all();
    }

    /** Productos que más vendieron en el mes (por importe), sin órdenes canceladas. */
    private function topProducts(Carbon $from, Carbon $to): array
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('orders.order_status_id', '!=', OrderStatus::CANCELLED)
            ->whereBetween('orders.order_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('products.id as product_id, products.name as name, sum(order_items.subtotal) as amount, sum(order_items.quantity) as quantity, count(distinct orders.id) as orders')
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('amount')
            ->limit(self::TOP_PRODUCTS)
            ->get()
            ->map(fn ($row) => [
                'product_id' => (int) $row->getRawOriginal('product_id'),
                'name' => $row->getRawOriginal('name'),
                'amount' => $this->money($row->getRawOriginal('amount')),
                'quantity' => (string) BigDecimal::of((string) $row->getRawOriginal('quantity'))->toScale(2, RoundingMode::HalfUp),
                'orders' => (int) $row->getRawOriginal('orders'),
            ])
            ->all();
    }

    /** Últimas órdenes registradas (de la más nueva a la más vieja). */
    private function recentOrders()
    {
        return Order::query()
            ->with(['customer', 'status'])
            ->withSum('payments as paid', 'amount')
            ->orderByDesc('id')
            ->limit(self::RECENT_ORDERS)
            ->get();
    }

    /** Entregas desde hoy y hasta DELIVERY_DAYS días, de órdenes no canceladas. */
    private function upcomingDeliveries(Carbon $today)
    {
        return Delivery::query()
            ->with(['order.customer', 'order.status', 'station.transportLine.transportSystem'])
            ->whereHas('order', fn ($q) => $q->where('order_status_id', '!=', OrderStatus::CANCELLED))
            ->where('delivery_datetime', '>=', $today->toDateString().' 00:00:00')
            ->where('delivery_datetime', '<', $today->copy()->addDays(self::DELIVERY_DAYS)->toDateString().' 00:00:00')
            ->orderBy('delivery_datetime')
            ->get();
    }

    // ---------------------------------------------------------------------

    /** Lo pagado de cada orden. */
    private const PAID_SQL = '(select coalesce(sum(amount), 0) from payments where payments.order_id = orders.id)';

    private function activeOrders(): Builder
    {
        return Order::query()->where('order_status_id', '!=', OrderStatus::CANCELLED);
    }

    private function decimal(mixed $value): BigDecimal
    {
        return BigDecimal::of((string) ($value ?? 0))->toScale(2, RoundingMode::HalfUp);
    }

    /** Monto como lo manda el resto de la API: "1500.00". */
    private function money(mixed $value): string
    {
        return (string) $this->decimal($value);
    }
}
