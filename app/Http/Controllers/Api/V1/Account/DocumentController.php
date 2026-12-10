<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Api\V1\Auth\AuthResponses;
use App\Http\Controllers\Controller;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Services\Invoices\InvoiceService;
use App\Support\QrImage;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/**
 * PDFs for the customer's own orders and tickets, behind the app token (no signed or public links). Uses the website's
 * own invoice service and ticket PDF view; the QR is rendered on this server with the SAME payload as today.
 */
class DocumentController extends Controller
{
    use AuthResponses;

    public function invoice(Request $request, string $orderNumber, InvoiceService $invoices)
    {
        $order = Order::query()->ownedByCustomer($request->user())->where('order_number', $orderNumber)->with(['customer', 'items'])->first();
        if (! $order) {
            return $this->error('not_found', 'Not found.', 404);
        }
        if (! $invoices->isInvoiceable($order)) {
            return $this->error('invoice_unavailable', 'An invoice is available once the order is paid.', 409);
        }

        return response($invoices->pdf($order), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$invoices->filename($order).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function ticket(Request $request, string $uuid)
    {
        $ticket = IssuedTicket::query()->ownedByCustomer($request->user())->where('uuid', $uuid)
            ->with(['order', 'dashboardTicket', 'orderItem.event.images'])->first();
        if (! $ticket) {
            return $this->error('not_found', 'Not found.', 404);
        }
        if ($ticket->dashboardTicket?->isRefundCanceled()) {
            return $this->error('ticket_canceled', 'This ticket was canceled after a refund.', 410);
        }

        $event = $ticket->orderItem?->event;
        $qrDataUri = QrImage::pngDataUri($ticket->qrPayload()); // the mobile PDF never uses the external renderer
        $pdf = Pdf::loadView('front.tickets.pdf', compact('ticket', 'event', 'qrDataUri'));

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="ticket-'.$ticket->ticket_number.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
