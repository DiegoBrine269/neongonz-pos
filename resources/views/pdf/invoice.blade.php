@php
    $money = fn ($value) => '$'.number_format((float) $value, 2);
    $qty = fn ($value) => rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
    $hasDimensions = fn ($item) => (float) $item->width > 0 && (float) $item->height > 0;
    $date = fn ($value, $format = 'j \d\e F \d\e Y') => $value?->locale('es')->translatedFormat($format);

    $fee = (float) $order->delivery_fee;
    $itemsTotal = (float) $order->total - $fee;
    $paid = (float) ($order->paid ?? 0);
    $balance = max((float) $order->total - $paid, 0);
    $brand = $business['brand_color'] ?? '#FF0000';
    $delivery = $order->delivery;
    $line = $delivery?->station?->transportLine;

    // Logo incrustado en base64: dompdf no necesita leer archivos fuera de su chroot
    $logoPath = public_path('img/logo.png');
    $logo = is_file($logoPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath)) : null;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Cotización #{{ $order->id }} · {{ $business['name'] }}</title>
    <style>
        @page { margin: 105pt 36pt 130pt 36pt; }
        * { font-family: 'DejaVu Sans', sans-serif; }
        body { font-size: 9pt; color: #1f2937; }

        header { position: fixed; top: -80pt; left: 0; right: 0; height: 64pt; border-bottom: 2pt solid {{ $brand }}; }
        header .layout td.logo { width: 1%; padding-right: 10pt; vertical-align: middle; }
        header .logo img { height: 54pt; }
        header .layout td.brand { vertical-align: middle; }
        header .name { font-size: 22pt; font-weight: bold; color: {{ $brand }}; }
        header .contact { font-size: 8pt; color: #6b7280; margin-top: 2pt; }
        header .doc { text-align: right; vertical-align: top; }
        header .doc .title { font-size: 13pt; font-weight: bold; letter-spacing: 1pt; }
        header .doc .meta { font-size: 8pt; color: #6b7280; margin-top: 2pt; }

        footer { position: fixed; bottom: -112pt; left: 0; right: 0; height: 100pt; border-top: 1pt solid #e5e7eb; padding-top: 6pt; font-size: 8pt; }

        table { width: 100%; border-collapse: collapse; }
        .layout td { vertical-align: top; padding: 0; }
        h2 { font-size: 8pt; text-transform: uppercase; letter-spacing: 0.5pt; color: #6b7280; margin: 0 0 4pt; }
        .box { border: 1pt solid #e5e7eb; border-radius: 4pt; padding: 8pt; }
        .muted { color: #6b7280; }
        .right { text-align: right; }
        .nowrap { white-space: nowrap; }

        .items { margin-top: 14pt; }
        .items th { background: #f3f4f6; font-size: 8pt; text-align: left; padding: 5pt 6pt; border-bottom: 1pt solid #e5e7eb; }
        .items td { padding: 6pt; border-bottom: 1pt solid #f3f4f6; vertical-align: top; }
        .items .notes { font-size: 8pt; color: #6b7280; }
        .items .photo { width: 64pt; text-align: center; }
        .items .photo img { max-width: 60pt; max-height: 60pt; border-radius: 3pt; }
        .items td.photo { font-size: 7pt; color: #9ca3af; vertical-align: middle; }

        .totals { width: 45%; margin-left: 55%; margin-top: 10pt; }
        .totals td { padding: 3pt 6pt; }
        .totals .total td { font-size: 11pt; font-weight: bold; border-top: 1pt solid #1f2937; padding-top: 5pt; }
        .totals .total td.amount { color: {{ $brand }}; }
        .totals .balance td { font-weight: bold; }

        .payments { margin-top: 14pt; }
        .payments th { font-size: 8pt; text-align: left; padding: 3pt 6pt; border-bottom: 1pt solid #e5e7eb; color: #6b7280; }
        .payments td { padding: 3pt 6pt; }
        .items th.right, .payments th.right { text-align: right; }
        .line-dot { display: inline-block; width: 6pt; height: 6pt; border-radius: 3pt; }
    </style>
</head>
<body>
    <header>
        <table class="layout">
            <tr>
                @if ($logo)
                    <td class="logo"><img src="{{ $logo }}" alt="{{ $business['name'] }}"></td>
                @endif
                <td class="brand">
                    <div class="name">{{ $business['name'] }}</div>
                    @if ($business['phone'] || $business['email'])
                        <div class="contact">
                            {{ collect([$business['phone'], $business['email']])->filter()->join(' · ') }}
                        </div>
                    @endif
                </td>
                <td class="doc">
                    <div class="title">COTIZACIÓN</div>
                    <div class="meta">Folio #{{ $order->id }}</div>
                    <div class="meta">Estatus: {{ $order->status?->name ?? '—' }}</div>
                    <div class="meta">{{ $date($order->order_date) }}</div>
                </td>
            </tr>
        </table>
    </header>

    <footer>
        @include('pdf.partials.bank-details', ['bank' => $business['bank'], 'order' => $order])
    </footer>

    <main>
        <table class="layout">
            <tr>
                <td style="width: {{ $delivery ? '50%' : '100%' }}; {{ $delivery ? 'padding-right: 6pt;' : '' }}">
                    <div class="box">
                        <h2>Cliente</h2>
                        <strong>{{ $order->customer?->first_name }} {{ $order->customer?->last_name }}</strong>
                        @if ($order->customer?->email)<div class="muted">{{ $order->customer->email }}</div>@endif
                        @if ($order->customer?->phone)<div class="muted">{{ $order->customer->phone }}</div>@endif
                    </div>
                </td>
                @if ($delivery)
                    <td style="width: 50%; padding-left: 6pt;">
                        <div class="box">
                            <h2>Entrega</h2>
                            <strong>{{ $delivery->station?->name }}</strong>
                            @if ($line)
                                <div class="muted">
                                    {{ $line->transportSystem?->name }} ·
                                    @if ($line->color)<span class="line-dot" style="background: {{ $line->color }};"></span>@endif
                                    Línea {{ ltrim($line->line_number, '0') ?: '0' }}
                                </div>
                            @endif
                            <div class="muted">{{ $date($delivery->delivery_datetime, 'j \d\e F \d\e Y, H:i \h') }}</div>
                        </div>
                    </td>
                @endif
            </tr>
        </table>

        <table class="items">
            <thead>
                <tr>
                    <th class="right">Cant.</th>
                    <th>Producto</th>
                    <th class="photo">Imagen de ejemplo</th>
                    <th class="nowrap">Medidas</th>
                    <th class="right">Precio</th>
                    <th class="right">Importe</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($order->items as $item)
                    <tr>
                        <td class="right nowrap">{{ $qty($item->quantity) }} </td>
                        <td>
                            {{ $item->product?->name }}
                            @if ($item->notes)<div class="notes">{{ $item->notes }}</div>@endif
                        </td>
                        <td class="photo">
                            @if ($photo = $productPhotos[$item->product_id] ?? null)
                                <img src="{{ $photo }}" alt="{{ $item->product?->name }}">
                            @else
                                Sin imagen
                            @endif
                        </td>
                        <td class="nowrap">
                            {{ $hasDimensions($item) ? $qty($item->width).' × '.$qty($item->height).' cm' : '—' }}
                        </td>
                        <td class="right nowrap">
                            {{ $money($item->unit_price) }}@if ($hasDimensions($item))<span class="muted">/m²</span>@endif
                        </td>
                        <td class="right nowrap">{{ $money($item->subtotal) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <table class="totals">
            @if ($fee > 0)
                <tr><td class="muted">Productos</td><td class="right">{{ $money($itemsTotal) }}</td></tr>
                <tr><td class="muted">Cuota de entrega</td><td class="right">{{ $money($fee) }}</td></tr>
            @endif
            <tr class="total"><td>Total</td><td class="right amount">{{ $money($order->total) }}</td></tr>
            @if ($paid > 0)
                <tr><td class="muted">Pagado</td><td class="right">−{{ $money($paid) }}</td></tr>
                <tr class="balance"><td>Saldo pendiente</td><td class="right">{{ $money($balance) }}</td></tr>
            @endif
        </table>

        @if ($order->payments->isNotEmpty())
            <table class="payments">
                <thead>
                    <tr><th>Pagos recibidos</th><th>Método</th><th>Referencia</th><th class="right">Monto</th></tr>
                </thead>
                <tbody>
                    @foreach ($order->payments->sortBy('payment_date') as $payment)
                        <tr>
                            <td>{{ $date($payment->payment_date) }}</td>
                            <td>{{ $paymentMethods[$payment->method] ?? $payment->method }}</td>
                            <td class="muted">{{ $payment->reference ?: '—' }}</td>
                            <td class="right">{{ $money($payment->amount) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        <p class="muted" style="margin-top: 16pt; font-size: 8pt;">Precios en pesos mexicanos (MXN), no incluyen IVA.</p>
    </main>
</body>
</html>
