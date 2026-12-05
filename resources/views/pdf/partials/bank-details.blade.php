{{--
    Pie del PDF: datos para pagar por transferencia.
    Los valores vienen de config/business.php (variables BANK_* del .env);
    los que estén vacíos no se muestran. Edita este archivo para cambiar el diseño.
--}}
@php
    $fields = collect([
        'Banco' => $bank['bank_name'] ?? null,
        'Titular' => $bank['account_holder'] ?? null,
        'CLABE' => $bank['clabe'] ?? null,
        'Cuenta' => $bank['account_number'] ?? null,
        'Tarjeta' => $bank['card_number'] ?? null,
    ])->filter();
@endphp

<table style="width: 100%;">
    <tr>
        <td style="vertical-align: top; width: 62%;">
            <div style="font-weight: bold; margin-bottom: 3pt;">Datos para transferencia</div>
            @if ($fields->isEmpty())
                <div style="color: #9ca3af;">Datos bancarios pendientes de configurar (BANK_* en .env).</div>
            @else
                <table>
                    @foreach ($fields as $label => $value)
                        <tr>
                            <td style="color: #6b7280; padding: 0 8pt 1pt 0; width: 48pt;">{{ $label }}</td>
                            <td style="padding: 0 0 1pt 0; letter-spacing: 0.3pt;">{{ $value }}</td>
                        </tr>
                    @endforeach
                </table>
            @endif
            <p>En caso de requerir factura, favor de indicarlo antes de realizar el pago.
        </td>
        {{-- <td style="vertical-align: top; color: #6b7280;">
            Usa el folio <strong style="color: #1f2937;">#{{ $order->id }}</strong> como concepto o referencia de la transferencia.
        </td> --}}
    </tr>
</table>
