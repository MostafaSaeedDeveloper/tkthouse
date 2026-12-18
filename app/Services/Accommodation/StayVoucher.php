<?php

namespace App\Services\Accommodation;

use App\Models\Order;
use App\Models\StayReservation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;

/**
 * The stay voucher: a reservation document, never an admission ticket. Its QR encodes a URL to an AUTHORISED, read-only staff
 * page keyed by a separately namespaced random token ("stay_…"), which can never resolve as an admission ticket number.
 */
class StayVoucher
{
    /** @return Collection<int, StayReservation> */
    public function reservations(Order $order): Collection
    {
        return StayReservation::query()->with('unit')->where('order_id', $order->id)
            ->whereIn('status', StayReservation::COMMITTED)->orderBy('id')->get();
    }

    public function qrTarget(StayReservation $r): string
    {
        return route('admin.accommodation.voucher', ['token' => $r->voucher_token]);
    }

    /** Groups identical lines ("2 × Hut · Full stay") for the summary while keeping one reference per unit. */
    public function groups(Collection $rows): Collection
    {
        return $rows->groupBy(fn (StayReservation $r) => $r->stay_period_id.'|'.$r->stay_unit_type_id)->values();
    }

    public function pdf(Order $order): string
    {
        $order->loadMissing('customer');
        $rows = $this->reservations($order);

        return Pdf::loadView('emails.stays.voucher-pdf', [
            'order' => $order,
            'rows' => $rows,
            'qr' => $rows->mapWithKeys(fn ($r) => [$r->id => $this->qrImage($this->qrTarget($r))]),
        ])->output();
    }

    /**
     * The booking QR, generated LOCALLY (chillerlan/php-qrcode) as a data URI: PNG when GD is available, SVG otherwise. Its content
     * (the authorised staff URL with the stay token) never leaves the server: no third-party image service is called. Null when
     * generation fails: the voucher then prints the booking reference instead. Admission ticket QR codes are not affected.
     */
    public function qrImage(string $text): ?string
    {
        try {
            $png = extension_loaded('gd');
            $options = new \chillerlan\QRCode\QROptions([
                'outputType' => $png ? \chillerlan\QRCode\Output\QROutputInterface::GDIMAGE_PNG : \chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
                'outputBase64' => true,
                'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M,
                'scale' => 5,
                'addQuietzone' => true,
            ]);

            return (new \chillerlan\QRCode\QRCode($options))->render($text);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Stay voucher QR could not be generated; the booking reference is printed instead.', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
