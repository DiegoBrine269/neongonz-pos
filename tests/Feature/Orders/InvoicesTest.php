<?php

use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Station;
use App\Models\TransportLine;
use App\Models\TransportSystem;
use App\Models\Unit;
use App\Models\User;
use App\Services\InvoiceGenerator;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

function invoicePayload(array $overrides = []): array
{
    return array_merge([
        'customer_id' => Customer::factory()->create()->id,
        'order_date' => '2026-12-01',
        'order_status_id' => OrderStatus::factory()->create()->id,
        'items' => [[
            'product_id' => Product::factory()->create()->id,
            'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => 800,
        ]],
    ], $overrides);
}

/** Cotización completa: partida por m², entrega en Metro y un pago. */
function invoiceOrder(): Order
{
    $customer = Customer::factory()->create(['first_name' => 'Ana', 'last_name' => 'López', 'email' => 'ana@x.com']);
    $order = Order::factory()->for($customer)->create([
        'order_date' => '2026-12-01', 'total' => 325, 'delivery_fee' => 25,
        'order_status_id' => OrderStatus::factory()->create(['name' => 'En producción'])->id,
    ]);
    $product = Product::factory()->for(Unit::factory()->create(['symbol' => 'pz']))->create(['name' => 'Letrero neón']);
    OrderItem::factory()->for($order)->for($product)->create([
        'quantity' => 2, 'width' => 50, 'height' => 20, 'unit_price' => 1500, 'subtotal' => 300, 'notes' => 'Rosa neón',
    ]);
    $line = TransportLine::factory()
        ->for(TransportSystem::factory()->create(['name' => 'Metro']))
        ->create(['line_number' => '02', 'color' => '#00529B']);
    Delivery::factory()->for($order)->for(Station::factory()->for($line)->create(['name' => 'Zócalo']))
        ->create(['delivery_datetime' => '2026-12-05 15:30']);
    Payment::factory()->for($order)->create([
        'amount' => 100, 'method' => 'transferencia', 'reference' => 'SPEI 77', 'payment_date' => '2026-12-01',
    ]);

    return $order;
}

beforeEach(function () {
    $this->disk = fakePrivateDisk();
});

describe('InvoiceGenerator', function () {
    it('arma el PDF con el negocio, el cliente, las partidas, la entrega, los totales y los pagos', function () {
        $html = app(InvoiceGenerator::class)->html(invoiceOrder());

        expect($html)
            // Encabezado
            ->toContain('Neón Gonz', 'COTIZACIÓN', 'Folio #', '1 de diciembre de 2026', 'Estatus: En producción')
            // Cliente y entrega
            ->toContain('Ana López', 'ana@x.com', 'Zócalo', 'Metro', 'Línea 2', '5 de diciembre de 2026, 15:30 h')
            // Partida por m²
            ->toContain('Letrero neón', 'Rosa neón', '50 × 20 cm', '2', '$1,500.00', '/m²', '$300.00')
            // Totales con cuota y saldo
            ->toContain('Cuota de entrega', '$25.00', '$325.00', 'Pagado', '−$100.00', 'Saldo pendiente', '$225.00')
            // Pagos
            ->toContain('Transferencia', 'SPEI 77');
    });

    it('muestra en el pie solo los datos bancarios configurados', function () {
        config([
            'business.bank.bank_name' => 'BBVA',
            'business.bank.account_holder' => 'Neón Gonz S.A. de C.V.',
            'business.bank.clabe' => '012180001234567891',
            'business.bank.card_number' => null,
        ]);
        $order = invoiceOrder();

        expect(app(InvoiceGenerator::class)->html($order))
            ->toContain('Datos para transferencia', 'BBVA', 'Neón Gonz S.A. de C.V.', '012180001234567891')
            ->toContain("Usa el folio <strong style=\"color: #1f2937;\">#{$order->id}</strong>")
            ->not->toContain('Tarjeta')
            ->not->toContain('pendientes de configurar');
    });

    it('avisa en el pie si faltan los datos bancarios', function () {
        config(['business.bank' => array_fill_keys(['bank_name', 'account_holder', 'clabe', 'account_number', 'card_number'], null)]);

        expect(app(InvoiceGenerator::class)->html(invoiceOrder()))
            ->toContain('Datos bancarios pendientes de configurar');
    });

    it('usa el nombre del negocio de la configuración', function () {
        config(['business.name' => 'Otro Negocio']);

        expect(app(InvoiceGenerator::class)->html(invoiceOrder()))->toContain('Otro Negocio');
    });

    it('guarda un PDF válido en el disco privado y una sola fila por cotización', function () {
        $order = invoiceOrder();
        $generator = app(InvoiceGenerator::class);

        $invoice = $generator->generate($order);
        $generator->generate($order); // regenerar reemplaza

        // Sin acentos, espacios ni símbolos
        expect($invoice->file_path)->toBe("invoices/COT_{$order->id}_ANA_LOPEZ.pdf");
        expect($this->disk->get($invoice->file_path))->toStartWith('%PDF-');
        expect($order->invoices()->count())->toBe(1);
    });

    it('si cambia el nombre del cliente, guarda el PDF con el nuevo nombre y borra el anterior', function () {
        $order = invoiceOrder();
        $generator = app(InvoiceGenerator::class);
        $old = $generator->generate($order)->file_path;

        $order->customer->update(['first_name' => 'María José', 'last_name' => "O'Neil"]);
        $invoice = $generator->generate($order->refresh());

        expect($invoice->file_path)->toBe("invoices/COT_{$order->id}_MARIAJOSE_ONEIL.pdf");
        $this->disk->assertExists($invoice->file_path);
        $this->disk->assertMissing($old);
        expect($order->invoices()->count())->toBe(1);
    });
});

/** Guarda una foto (PNG generado) en el disco privado y se la asigna al producto. */
function giveProductPhoto(Product $product, int $width, int $height): void
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);
    $path = Product::PHOTO_DIR."/foto-{$product->id}.png";
    fakePrivateDisk()->put($path, ob_get_clean());
    $product->photo = $path;
    $product->save();
}

/** Data URIs de las imágenes incrustadas en el HTML del PDF. */
function embeddedImages(string $html): array
{
    preg_match_all('/<img src="(data:image\/jpeg;base64,[^"]+)" alt="([^"]*)"/', $html, $matches);

    return array_combine($matches[2], $matches[1]);
}

describe('imagen de ejemplo de los productos', function () {
    beforeEach(function () {
        $this->disk = fakePrivateDisk();
    });

    it('agrega la columna con la foto del producto incrustada y reducida', function () {
        $order = invoiceOrder();
        giveProductPhoto($order->items->first()->product, 1200, 600);

        $html = app(InvoiceGenerator::class)->html($order->refresh());

        expect($html)->toContain('Imagen de ejemplo')->not->toContain('Sin imagen');
        $images = embeddedImages($html);
        expect($images)->toHaveKey('Letrero neón');

        // Miniatura JPEG con el lado mayor en PHOTO_SIZE y la proporción original
        $data = base64_decode(substr($images['Letrero neón'], strlen('data:image/jpeg;base64,')));
        [$width, $height, $type] = getimagesizefromstring($data);
        expect([$width, $height, $type])->toBe([InvoiceGenerator::PHOTO_SIZE, InvoiceGenerator::PHOTO_SIZE / 2, IMAGETYPE_JPEG]);
    });

    it('no agranda las fotos pequeñas', function () {
        $order = invoiceOrder();
        giveProductPhoto($order->items->first()->product, 100, 80);

        $images = embeddedImages(app(InvoiceGenerator::class)->html($order->refresh()));
        $data = base64_decode(substr($images['Letrero neón'], strlen('data:image/jpeg;base64,')));

        expect(array_slice(getimagesizefromstring($data), 0, 2))->toBe([100, 80]);
    });

    it('muestra "Sin imagen" en las partidas cuyo producto no tiene foto', function () {
        $order = invoiceOrder();
        $withPhoto = Product::factory()->create(['name' => 'Con foto']);
        giveProductPhoto($withPhoto, 300, 300);
        OrderItem::factory()->for($order)->for($withPhoto)->create();

        $html = app(InvoiceGenerator::class)->html($order->refresh());

        expect(array_keys(embeddedImages($html)))->toBe(['Con foto']);
        expect(substr_count($html, 'Sin imagen'))->toBe(1);
    });

    it('si el archivo de la foto no existe o no es imagen, el PDF sale sin ella', function () {
        $order = invoiceOrder();
        $product = $order->items->first()->product;
        $product->photo = 'products/no-existe.jpg';
        $product->save();
        $broken = Product::factory()->create(['name' => 'Dañada']);
        $this->disk->put('products/danada.jpg', 'no soy una imagen');
        $broken->photo = 'products/danada.jpg';
        $broken->save();
        OrderItem::factory()->for($order)->for($broken)->create();

        $html = app(InvoiceGenerator::class)->html($order->refresh());

        expect(embeddedImages($html))->toBe([]);
        expect(substr_count($html, 'Sin imagen'))->toBe(2);
    });

    it('genera un PDF válido con las fotos', function () {
        $order = invoiceOrder();
        giveProductPhoto($order->items->first()->product, 800, 800);

        $invoice = app(InvoiceGenerator::class)->generate($order->refresh());

        expect($this->disk->get($invoice->file_path))->toStartWith('%PDF-')->toContain('/Subtype /Image');
    });
});

describe('con sesión', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());
    });

    it('genera el PDF al crear la cotización', function () {
        $id = $this->postJson('/api/orders', invoicePayload())->assertCreated()->json('id');

        $invoice = Invoice::firstWhere('order_id', $id);
        expect($invoice)->not->toBeNull();
        $this->disk->assertExists($invoice->file_path);
    });

    it('lo regenera al editar la cotización y al cambiar sus pagos', function () {
        Carbon::setTestNow('2026-12-01 10:00:00');
        $id = $this->postJson('/api/orders', invoicePayload())->json('id');
        $order = Order::find($id);
        $generatedAt = fn () => $order->invoice()->first()->updated_at->toDateTimeString();

        Carbon::setTestNow('2026-12-01 11:00:00');
        $this->patchJson("/api/orders/{$id}", ['order_status_id' => OrderStatus::factory()->create()->id])->assertOk();
        expect($generatedAt())->toBe('2026-12-01 11:00:00');

        Carbon::setTestNow('2026-12-01 12:00:00');
        $payment = $this->postJson("/api/orders/{$id}/payments", [
            'amount' => 100, 'method' => 'efectivo', 'payment_date' => '2026-12-01',
        ])->assertCreated()->json('id');
        expect($generatedAt())->toBe('2026-12-01 12:00:00');

        Carbon::setTestNow('2026-12-01 13:00:00');
        $this->putJson("/api/payments/{$payment}", [
            'amount' => 150, 'method' => 'efectivo', 'payment_date' => '2026-12-01',
        ])->assertOk();
        expect($generatedAt())->toBe('2026-12-01 13:00:00');

        Carbon::setTestNow('2026-12-01 14:00:00');
        $this->deleteJson("/api/payments/{$payment}")->assertNoContent();
        expect($generatedAt())->toBe('2026-12-01 14:00:00');

        expect($order->invoices()->count())->toBe(1);
    });

    it('si falla el PDF, la cotización se guarda igual', function () {
        $this->mock(InvoiceGenerator::class, fn ($mock) => $mock->shouldReceive('generate')->andThrow(new RuntimeException('dompdf')))
            ->makePartial();

        $this->postJson('/api/orders', invoicePayload())->assertCreated();

        expect(Order::count())->toBe(1)->and(Invoice::count())->toBe(0);
    });

    describe('GET /api/orders/{id}/invoice', function () {
        it('descarga el PDF con el nombre con el que se guardó', function () {
            $order = invoiceOrder();
            app(InvoiceGenerator::class)->generate($order);

            $response = $this->get("/api/orders/{$order->id}/invoice")
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertDownload("COT_{$order->id}_ANA_LOPEZ.pdf");

            expect($response->streamedContent())->toStartWith('%PDF-');
        });

        it('regenera los PDF guardados con el nombre viejo (cotizacion-{id}.pdf)', function () {
            $order = invoiceOrder();
            $legacy = "invoices/cotizacion-{$order->id}.pdf";
            $this->disk->put($legacy, '%PDF-viejo');
            Invoice::create(['order_id' => $order->id, 'file_path' => $legacy]);

            $this->get("/api/orders/{$order->id}/invoice")
                ->assertOk()
                ->assertDownload("COT_{$order->id}_ANA_LOPEZ.pdf");

            $this->disk->assertMissing($legacy);
            expect($order->invoices()->count())->toBe(1);
        });

        it('lo genera si todavía no existe o se perdió el archivo', function () {
            $order = invoiceOrder();

            $this->get("/api/orders/{$order->id}/invoice")->assertOk()->assertDownload();
            expect($order->invoices()->count())->toBe(1);

            $this->disk->delete($order->invoice()->first()->file_path);
            $this->get("/api/orders/{$order->id}/invoice")->assertOk()->assertDownload();
        });

        it('responde 404 si la cotización no existe', function () {
            $this->getJson('/api/orders/999/invoice')->assertNotFound();
        });

        it('la ruta del archivo no se expone en el JSON', function () {
            $order = invoiceOrder();
            app(InvoiceGenerator::class)->generate($order);

            expect($order->invoice()->first()->toArray())->not->toHaveKey('file_path');
        });
    });

    it('al eliminar la cotización borra su PDF', function () {
        $id = $this->postJson('/api/orders', invoicePayload())->json('id');
        $path = Invoice::firstWhere('order_id', $id)->file_path;

        $this->deleteJson("/api/orders/{$id}")->assertNoContent();

        expect(Invoice::count())->toBe(0);
        $this->disk->assertMissing($path);
    });
});

it('pide sesión para descargar el PDF', function () {
    $this->getJson('/api/orders/1/invoice')->assertUnauthorized();
});
