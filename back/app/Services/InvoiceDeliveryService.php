<?php

namespace App\Services;

use App\Mail\CancelledInvoiceMail;
use App\Mail\ElectronicInvoiceMail;
use App\Models\Configuracion;
use App\Models\Venta;
use Barryvdh\DomPDF\Facade\Pdf;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class InvoiceDeliveryService
{
    /**
     * Arma el PDF en memoria: solo se usa como adjunto del correo y no se guarda
     * en disco, porque la representación gráfica se reconstruye de la venta.
     */
    public function renderPdf(Venta $sale): string
    {
        $sale->loadMissing(['detalles', 'cliente', 'usuario:id,name,username']);
        $company = Configuracion::firstOrFail();
        $queryUrl = rtrim(config('siat.portal_url'), '/').'/consulta/QR?'.http_build_query([
            'nit' => $company->nit,
            'cuf' => $sale->cuf,
            'numero' => $sale->id,
            't' => 2,
        ]);
        $qr = new Builder(
            writer: new PngWriter,
            data: $queryUrl,
            errorCorrectionLevel: ErrorCorrectionLevel::High,
            size: 260,
            margin: 4,
        );
        $qrDataUri = $qr->build()->getDataUri();

        return Pdf::loadView('facturas.electronica', compact('sale', 'company', 'qrDataUri'))
            ->setPaper([0, 0, 226.77, 841.89])
            // Sin subsetting dompdf incrusta DejaVu Sans completa (~880 KB por factura).
            ->setOption('enable_font_subsetting', true)
            ->output();
    }

    public function send(Venta $sale): bool
    {
        $email = $sale->cliente_email ?: $sale->cliente?->email;
        if (! $email) {
            return false;
        }
        if (! $sale->xml_path || ! Storage::disk('local')->exists($sale->xml_path)) {
            throw new RuntimeException('No se encontró el XML para enviar al cliente');
        }
        Mail::to($email)->send(new ElectronicInvoiceMail($sale, $this->renderPdf($sale), $sale->xml_path));
        $sale->update(['email_enviado_en' => now(), 'email_error' => null]);
        error_log('[CORREO][FACTURA] Enviado: '.json_encode(['venta_id' => $sale->id, 'destinatario' => $email], JSON_UNESCAPED_UNICODE));

        return true;
    }

    public function sendCancellation(Venta $sale, ?string $reason = null): bool
    {
        $sale->loadMissing(['detalles', 'cliente', 'usuario:id,name,username']);
        $email = $sale->cliente_email ?: $sale->cliente?->email;
        if (! $email) {
            return false;
        }

        // Se vuelve a generar para que el adjunto incluya la marca ANULADA.
        Mail::to($email)->send(new CancelledInvoiceMail($sale->fresh(['detalles', 'cliente', 'usuario']), $reason, $this->renderPdf($sale)));
        $sale->update(['email_enviado_en' => now(), 'email_error' => null]);
        error_log('[CORREO][ANULACION] Enviado: '.json_encode(['venta_id' => $sale->id, 'destinatario' => $email, 'motivo' => $reason], JSON_UNESCAPED_UNICODE));

        return true;
    }
}
