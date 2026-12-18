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
            'qr' => $rows->mapWithKeys(fn ($r) => [$r->id => $this->qrSvg($this->qrTarget($r))]),
        ])->output();
    }

    /** Same QR convention as admission tickets (image service), embedded as data URI; null => the reference is printed instead. */
    public function qrSvg(string $text): ?string
    {
        if (app()->runningUnitTests()) {
            return null;
        }
        try {
            $response = \Illuminate\Support\Facades\Http::timeout(8)->get('https://api.qrserver.com/v1/create-qr-code/', ['size' => '220x220', 'data' => $text]);

            return $response->successful() ? 'data:image/png;base64,'.base64_encode($response->body()) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function qrUrl(StayReservation $r): string
    {
        return 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&data='.urlencode($this->qrTarget($r));
    }
}
