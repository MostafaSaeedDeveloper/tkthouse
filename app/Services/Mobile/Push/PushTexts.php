<?php

namespace App\Services\Mobile\Push;

/** Customer-facing push texts in English and Arabic. Kept short and free of personal or payment details. */
final class PushTexts
{
    /** @return array{0: string, 1: string} [title, body] */
    public static function for(string $type, array $vars, ?string $locale): array
    {
        $ar = str_starts_with((string) $locale, 'ar');
        $n = $vars['order'] ?? '';
        $e = $vars['event'] ?? '';

        return match ($type) {
            'order.paid' => $ar
                ? ['تم تأكيد الدفع', "تم تأكيد الدفع للطلب #$n. جارٍ تجهيز تذاكرك."]
                : ['Payment confirmed', "Payment for order #$n is confirmed. Your tickets are being prepared."],
            'tickets.issued' => $ar
                ? ['تذاكرك جاهزة', "تذاكر $e جاهزة في التطبيق."]
                : ['Your tickets are ready', "Your tickets for $e are ready in the app."],
            'order.approved' => $ar
                ? ['تمت الموافقة على حجزك', "أكمل الدفع للطلب #$n لتأكيد حجزك."]
                : ['Booking approved', "Complete the payment for order #$n to confirm your booking."],
            'order.rejected' => $ar
                ? ['لم تتم الموافقة على الحجز', "لم تتم الموافقة على الطلب #$n."]
                : ['Booking not approved', "Order #$n was not approved."],
            'order.canceled' => $ar
                ? ['تم إلغاء الطلب', "تم إلغاء الطلب #$n."]
                : ['Order canceled', "Order #$n was canceled."],
            'order.refunded' => $ar
                ? ['تم استرداد المبلغ', "تمت معالجة استرداد للطلب #$n."]
                : ['Refund processed', "A refund for order #$n was processed."],
            'event.changed' => $ar
                ? ['تحديث على الفعالية', "تم تحديث تفاصيل $e. راجع الموعد والمكان."]
                : ['Event update', "Details for $e have changed. Check the date and venue."],
            'event.canceled' => $ar
                ? ['تم إلغاء الفعالية', "تم إلغاء $e. سنتواصل معك بخصوص طلبك."]
                : ['Event canceled', "$e was canceled. We will contact you about your order."],
            'event.reminder' => $ar
                ? ['اقترب موعد الفعالية', "$e تبدأ قريبًا. تذاكرك في التطبيق."]
                : ['Your event is coming up', "$e starts soon. Your tickets are in the app."],
            default => $ar ? ['TKT House', 'لديك تحديث جديد.'] : ['TKT House', 'You have a new update.'],
        };
    }
}
