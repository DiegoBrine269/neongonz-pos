<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Support\PrivateFiles;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;

/**
 * Genera el PDF de una cotización y lo guarda en el disco privado. Cada
 * cotización tiene un solo PDF que se reemplaza cuando cambia.
 */
class InvoiceGenerator
{
    /**
     * Regenera el PDF después de guardar cambios. Si falla, se reporta pero
     * no se interrumpe la petición: la descarga lo vuelve a generar.
     */
    public function refresh(Order $order): void
    {
        rescue(fn () => $this->generate($order));
    }

    public function generate(Order $order): Invoice
    {
        $pdf = Pdf::loadHTML($this->html($order))
            ->setPaper('letter')
            // Incrusta solo los caracteres usados de la fuente (~900 KB → decenas de KB)
            ->setOption('isFontSubsettingEnabled', true);

        // Número de página en el pie (dompdf lo dibuja después de maquetar)
        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        $dompdf->getCanvas()->page_text(520, 770, 'Página {PAGE_NUM} de {PAGE_COUNT}', 'DejaVu Sans', 7, [0.45, 0.45, 0.45]);

        $path = Invoice::DIR.'/'.$this->fileName($order);
        $disk = PrivateFiles::disk();
        $disk->put($path, $dompdf->output());

        $invoice = Invoice::firstOrNew(['order_id' => $order->id]);
        // Si cambió el nombre (p. ej. se editó el cliente), se borra el PDF anterior
        if ($invoice->file_path && $invoice->file_path !== $path) {
            $disk->delete($invoice->file_path);
        }
        $invoice->file_path = $path;
        $invoice->save();
        $invoice->touch(); // fecha de la última generación

        return $invoice;
    }

    /** Nombre del PDF: COT_12_JUAN_PEREZ.pdf (sin acentos, espacios ni símbolos). */
    public function fileName(Order $order): string
    {
        $clean = fn (?string $value) => preg_replace('/[^A-Z0-9]/', '', Str::upper(Str::ascii($value ?? '')));
        $name = collect([$order->customer->first_name, $order->customer->last_name])
            ->map($clean)
            ->filter()
            ->join('_');

        return "COT_{$order->id}_{$name}.pdf";
    }

    /** HTML del PDF (separado para poder probar su contenido). */
    public function html(Order $order): string
    {
        $order->load([
            'customer', 'status', 'items.product.unit', 'payments',
            'delivery.station.transportLine.transportSystem',
        ])->loadSum('payments as paid', 'amount');

        return view('pdf.invoice', [
            'order' => $order,
            'business' => config('business'),
            'paymentMethods' => Payment::METHODS,
            'productPhotos' => $this->productPhotos($order),
        ])->render();
    }

    /** Lado mayor (px) de las miniaturas de producto que se incrustan en el PDF. */
    public const PHOTO_SIZE = 240;

    /**
     * Fotos de los productos de la cotización como data URI (`[product_id => uri]`).
     * Se incrustan porque viven en el disco privado y dompdf no puede leerlas
     * por URL; se reducen para que el PDF no pese.
     *
     * @return array<int, string>
     */
    private function productPhotos(Order $order): array
    {
        return $order->items
            ->pluck('product')
            ->filter(fn (?Product $product) => $product?->photo)
            ->unique('id')
            ->mapWithKeys(fn (Product $product) => [$product->id => $this->photoDataUri($product->photo)])
            ->filter()
            ->all();
    }

    /** Miniatura JPEG de la foto, o null si no se puede leer (el PDF sale sin ella). */
    private function photoDataUri(string $path): ?string
    {
        $contents = rescue(fn () => PrivateFiles::disk()->get($path), report: false);
        $image = $contents && function_exists('imagecreatefromstring')
            ? @imagecreatefromstring($contents)
            : false;

        if (! $image) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::PHOTO_SIZE / max($width, $height));
        $thumbWidth = max(1, (int) round($width * $scale));
        $thumbHeight = max(1, (int) round($height * $scale));

        // Fondo blanco: JPEG no tiene transparencia (PNG/WebP con alfa)
        $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $width, $height);

        ob_start();
        imagejpeg($thumb, null, 82);

        return 'data:image/jpeg;base64,'.base64_encode(ob_get_clean());
    }
}
