<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\StayReservation;
use App\Services\Accommodation\StayVoucher;
use App\Services\Invoices\InvoiceService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** Stay confirmation: the accommodation voucher (PDF) + invoice. Never an admission ticket. */
class StayVoucherMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order)
    {
        $this->order->loadMissing(['customer', 'items']);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your stay is confirmed: accommodation voucher - Order #'.$this->order->order_number);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.stays.voucher', with: [
            'order' => $this->order,
            'reservations' => $this->reservations(),
            'invoice' => $this->invoice(),
        ]);
    }

    public function attachments(): array
    {
        $pdf = app(StayVoucher::class)->pdf($this->order);
        $attachments = [Attachment::fromData(fn () => $pdf, 'stay-voucher-'.$this->order->order_number.'.pdf')->withMime('application/pdf')];

        if ($this->invoice() !== null) {
            try {
                $service = app(InvoiceService::class);
                $invoicePdf = $service->pdf($this->order);
                $attachments[] = Attachment::fromData(fn () => $invoicePdf, $service->filename($this->order))->withMime('application/pdf');
            } catch (\Throwable $e) {
                Log::warning('Invoice PDF could not be attached to the stay voucher', ['order_id' => $this->order->id, 'error' => $e->getMessage()]);
            }
        }

        return $attachments;
    }

    private function reservations()
    {
        return StayReservation::query()->where('order_id', $this->order->id)->whereIn('status', StayReservation::COMMITTED)->orderBy('id')->get();
    }

    private function invoice(): ?array
    {
        try {
            return app(InvoiceService::class)->ensure($this->order)->invoice_snapshot;
        } catch (\Throwable $e) {
            Log::warning('Invoice could not be issued', ['order_id' => $this->order->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
