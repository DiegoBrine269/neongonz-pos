<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrderRequest;
use App\Http\Requests\UpdateOrderRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\InvoiceGenerator;
use App\Support\PrivateFiles;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class OrdersController extends Controller
{
    public function __construct(private InvoiceGenerator $invoices) {}

    /** Archivos subidos en esta petición (se borran si algo falla). */
    private array $storedFiles = [];

    /** Archivos a borrar solo si la transacción se confirma. */
    private array $filesToDelete = [];

    /**
     * Lista paginada, de la más reciente a la más antigua.
     * Filtros: ?customer_id=, ?order_status_id=, ?from=YYYY-MM-DD, ?to=YYYY-MM-DD,
     * ?payment_status=pending|paid, ?search= (folio o cliente), ?per_page= (máx. 100)
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'customer_id' => ['sometimes', 'integer'],
            'order_status_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'payment_status' => ['sometimes', 'in:pending,paid'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        // Lo pagado de cada cotización, para filtrar por saldo
        $paidSql = '(select coalesce(sum(amount), 0) from payments where payments.order_id = orders.id)';
        $search = trim((string) ($filters['search'] ?? ''));

        $orders = Order::query()
            ->with(['customer', 'status', 'delivery.station.transportLine.transportSystem'])
            ->withCount('items')
            ->withSum('payments as paid', 'amount')
            ->when(($filters['payment_status'] ?? null) === 'pending', fn ($q) => $q->whereRaw("orders.total > $paidSql"))
            ->when(($filters['payment_status'] ?? null) === 'paid', fn ($q) => $q->whereRaw("orders.total <= $paidSql"))
            // Folio (#12 o 12) o cliente: cada palabra debe estar en nombre, apellido, correo o teléfono
            ->when($search !== '', function ($q) use ($search) {
                $folio = ltrim($search, '#');
                $words = preg_split('/\s+/', $search);
                $q->where(fn ($q) => $q
                    ->when(ctype_digit($folio), fn ($q) => $q->orWhere('orders.id', (int) $folio))
                    ->orWhereHas('customer', function ($c) use ($words) {
                        foreach ($words as $word) {
                            $c->where(fn ($c) => $c
                                ->where('first_name', 'like', "%{$word}%")
                                ->orWhere('last_name', 'like', "%{$word}%")
                                ->orWhere('email', 'like', "%{$word}%")
                                ->orWhere('phone', 'like', "%{$word}%"));
                        }
                    }));
            })
            ->when($filters['customer_id'] ?? null, fn ($q, $v) => $q->where('customer_id', $v))
            ->when($filters['order_status_id'] ?? null, fn ($q, $v) => $q->where('order_status_id', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('order_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('order_date', '<=', $v))
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20);

        return response()->json($orders);
    }

    public function store(StoreOrderRequest $request): JsonResponse
    {
        $data = $request->validated();

        $order = $this->transaction(function () use ($data) {
            $order = Order::create([...$this->orderFields($data), 'total' => 0]);

            $products = $this->products($data['items']);
            foreach ($data['items'] as $item) {
                $order->items()->create(
                    $this->itemFields($item, $products[$item['product_id']])
                );
            }

            // Anticipo opcional
            if (! empty($data['payment'])) {
                $order->payments()->create($data['payment']);
            }

            // Entrega opcional
            if (! empty($data['delivery'])) {
                $order->deliveries()->create($data['delivery']);
            }

            return $this->refreshTotal($order);
        });

        $this->invoices->refresh($order);

        return response()->json($this->loadDetail($order), 201);
    }

    public function show(Order $order): JsonResponse
    {
        return response()->json($this->loadDetail($order));
    }

    public function update(UpdateOrderRequest $request, Order $order): JsonResponse
    {
        $data = $request->validated();

        $this->transaction(function () use ($data, $order) {
            $order->update($this->orderFields($data));

            if (array_key_exists('items', $data)) {
                $this->syncItems($order, $data['items']);
            }

            if (array_key_exists('delivery', $data)) {
                $this->syncDelivery($order, $data['delivery']);
            }

            // Los productos y la entrega definen el total (y la cuota de entrega)
            if (array_key_exists('items', $data) || array_key_exists('delivery', $data)) {
                $this->refreshTotal($order);
            }
        });

        $this->invoices->refresh($order->refresh());

        return response()->json($this->loadDetail($order));
    }

    /**
     * Descarga el PDF de la cotización con el nombre con el que se guardó
     * (COT_{id}_{CLIENTE}.pdf). Si aún no existe, se perdió el archivo o tiene
     * un nombre viejo, lo genera.
     */
    public function invoice(Order $order): StreamedResponse
    {
        $invoice = $order->invoice;
        if (! $invoice
            || ! PrivateFiles::disk()->exists($invoice->file_path)
            || $invoice->downloadName() !== $this->invoices->fileName($order)) {
            $invoice = $this->invoices->generate($order);
        }

        return PrivateFiles::disk()->download(
            $invoice->file_path,
            $invoice->downloadName(),
            ['Content-Type' => 'application/pdf']
        );
    }

    public function destroy(Order $order): JsonResponse|Response
    {
        // La entrega y el PDF se generan a partir de la cotización: se eliminan con ella.
        if ($order->payments()->exists()) {
            return response()->json([
                'message' => 'Esta cotización tiene pagos y no se puede eliminar. Cámbiala a "Cancelado".',
            ], 409);
        }

        $this->transaction(function () use ($order) {
            foreach ($order->items as $item) {
                $this->forgetArtwork($item);
            }
            $order->items()->delete();
            $order->deliveries()->delete();
            foreach ($order->invoices as $invoice) {
                $this->filesToDelete[] = $invoice->file_path;
            }
            $order->invoices()->delete();
            $order->delete();
        });

        return response()->noContent();
    }

    // ---------------------------------------------------------------------

    private function orderFields(array $data): array
    {
        return array_intersect_key($data, array_flip(['customer_id', 'order_date', 'order_status_id']));
    }

    /**
     * Arma los campos de una partida. El subtotal se calcula aquí y el costo
     * se toma del producto (se conserva el de la partida si no cambió de producto).
     */
    private function itemFields(array $item, Product $product, ?OrderItem $existing = null): array
    {
        $keepsProduct = $existing && $existing->product_id === $product->id;

        $fields = [
            'product_id' => $product->id,
            'quantity' => $item['quantity'],
            'width' => $item['width'],
            'height' => $item['height'],
            'unit_price' => $item['unit_price'],
            'unit_cost' => $keepsProduct ? $existing->unit_cost : ($product->cost ?? 0),
            'subtotal' => (string) OrderItem::calculateSubtotal($item),
            'notes' => $item['notes'] ?? null,
        ];

        $file = $item['artwork_file'] ?? null;
        if ($file instanceof UploadedFile) {
            if ($existing) {
                $this->forgetArtwork($existing);
            }
            $fields['artwork_file_path'] = $this->storeArtwork($file);
        }

        return $fields;
    }

    /** Actualiza, crea y elimina partidas para que coincidan con $items. */
    private function syncItems(Order $order, array $items): void
    {
        $existing = $order->items()->get()->keyBy('id');
        $products = $this->products($items);
        $keptIds = [];

        foreach ($items as $item) {
            $product = $products[$item['product_id']];
            $current = isset($item['id']) ? $existing->get($item['id']) : null;

            if ($current) {
                $current->update($this->itemFields($item, $product, $current));
                $keptIds[] = $current->id;
            } else {
                $order->items()->create($this->itemFields($item, $product));
            }
        }

        $existing->except($keptIds)->each(function (OrderItem $item) {
            $this->forgetArtwork($item);
            $item->delete();
        });
    }

    /** Asigna, cambia (con datos) o quita (null) la entrega de la cotización. */
    private function syncDelivery(Order $order, ?array $delivery): void
    {
        $current = $order->delivery()->first();

        if (empty($delivery)) {
            $current?->delete();
        } elseif ($current) {
            $current->update($delivery);
        } else {
            $order->deliveries()->create($delivery);
        }
    }

    /** Total = suma de las partidas + cuota de entrega (Order::deliveryFeeFor). */
    private function refreshTotal(Order $order): Order
    {
        $itemsTotal = BigDecimal::of((string) $order->items()->sum('subtotal'));
        $fee = Order::deliveryFeeFor($itemsTotal, $order->deliveries()->exists());

        $order->update([
            'delivery_fee' => (string) $fee,
            'total' => (string) $itemsTotal->plus($fee)->toScale(2),
        ]);

        return $order;
    }

    private function products(array $items)
    {
        return Product::whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
    }

    private function loadDetail(Order $order): Order
    {
        return $order
            ->load([
                'customer', 'status', 'items.product.unit', 'payments',
                'delivery.station.transportLine.transportSystem',
            ])
            ->loadSum('payments as paid', 'amount');
    }

    private function storeArtwork(UploadedFile $file): string
    {
        $path = $file->store(OrderItem::ARTWORK_DIR, PrivateFiles::diskName());
        $this->storedFiles[] = $path;

        return $path;
    }

    private function forgetArtwork(OrderItem $item): void
    {
        if ($item->artwork_file_path) {
            $this->filesToDelete[] = $item->artwork_file_path;
        }
    }

    /**
     * Corre $callback en una transacción y mantiene los archivos en orden:
     * si falla, borra lo que se subió; si se confirma, borra lo reemplazado.
     */
    private function transaction(callable $callback): mixed
    {
        $disk = PrivateFiles::disk();

        try {
            $result = DB::transaction($callback);
        } catch (Throwable $e) {
            $disk->delete($this->storedFiles);
            throw $e;
        }

        $disk->delete($this->filesToDelete);

        return $result;
    }
}
