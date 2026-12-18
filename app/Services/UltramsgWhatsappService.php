<?php

namespace App\Services;

use App\Support\SystemSettings;
use App\Models\Order;
use App\Models\Ticket;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class UltramsgWhatsappService
{
    public function sendTicket(Ticket $ticket, ?string $phoneOverride = null): bool
    {
        if (! $this->isTicketWhatsappSendingEnabled()) {
            Log::info('Ticket WhatsApp skipped: disabled from system settings.', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
            ]);

            return false;
        }

        $phone = $this->normalizePhone((string) ($phoneOverride ?? $ticket->holder_phone));
        if (! $phone) {
            Log::warning('Ticket WhatsApp skipped: holder phone is missing or invalid.', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
            ]);

            return false;
        }

        $holderName = trim((string) ($ticket->holder_name ?: 'Ticket Holder'));
        $ticketType = method_exists($ticket, 'ticketTypeLabel')
            ? trim((string) $ticket->ticketTypeLabel())
            : trim((string) $ticket->name);

        $caption = implode("\n", [
            '🎟️ Your ticket PDF is ready',
            'Holder: '.$holderName,
            'Ticket Type: '.($ticketType !== '' ? $ticketType : 'General'),
            'Ticket Number: '.$ticket->ticket_number,
        ]);

        $this->sendDocumentWithFallbacks(
            phone: $phone,
            ticket: $ticket,
            caption: $caption,
            context: [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
            ],
        );

        return true;
    }

    public function sendOrderTickets(Order $order): bool
    {
        if (! $this->isTicketWhatsappSendingEnabled()) {
            Log::info('Order WhatsApp skipped: disabled from system settings.', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ]);

            return false;
        }

        $order->loadMissing(['customer', 'issuedTickets']);

        $phone = $this->normalizePhone((string) ($order->customer->phone ?? ''));
        if (! $phone) {
            Log::warning('Order WhatsApp skipped: customer phone is missing or invalid.', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ]);

            return false;
        }

        $this->sendTextMessage($phone, implode("\n", [
            '✅ Payment completed successfully',
            'Order Number: '.$order->order_number,
            'Ticket PDFs are attached below 👇',
        ]));

        foreach ($order->issuedTickets as $ticket) {
            $dashboardTicket = $ticket->dashboardTicket;
            if (! $dashboardTicket || $dashboardTicket->status === 'canceled') {
                continue; // nothing to deliver for a missing or canceled ticket
            }

            $holderName = trim((string) ($ticket->holder_name ?: 'Ticket Holder'));
            $ticketType = $this->ticketTypeFromName((string) $ticket->ticket_name);
            $caption = implode("\n", [
                '🎟️ Ticket PDF',
                'Holder: '.$holderName,
                'Ticket Type: '.$ticketType,
                'Ticket Number: '.$ticket->ticket_number,
            ]);

            $this->sendDocumentWithFallbacks(
                phone: $phone,
                ticket: $dashboardTicket,
                caption: $caption,
                context: [
                    'order_id' => $order->id,
                    'ticket_number' => $ticket->ticket_number,
                ],
            );
        }

        return true;
    }

    private function sendTextMessage(string $phone, string $body): void
    {
        $response = Http::asForm()
            ->timeout(20)
            ->post($this->apiBasePath().'/messages/chat', [
                'token' => $this->apiToken(),
                'to' => ltrim($phone, '+'),
                'body' => $body,
                'priority' => 10,
            ]);

        $response->throw();

        $this->assertSent((array) $response->json(), $response->body());
    }

    private function sendDocumentMessage(string $phone, string $documentUrl, string $filename, string $caption): void
    {
        $response = Http::asForm()
            ->timeout(30)
            ->post($this->apiBasePath().'/messages/document', [
                'token' => $this->apiToken(),
                'to' => ltrim($phone, '+'),
                'document' => $documentUrl,
                'filename' => $filename,
                'caption' => $caption,
                'priority' => 10,
            ]);

        $response->throw();

        $this->assertSent((array) $response->json(), $response->body());
    }

    /**
     * S2: UltraMsg fetches the PDF from a short-lived grant (2 hours, 3 fetches) or receives it inline; the text fallback
     * carries a grant for the customer that expires after the event. No link is ever derived from the ticket number.
     */
    private function sendDocumentWithFallbacks(string $phone, Ticket $ticket, string $caption, array $context = []): void
    {
        $access = app(\App\Services\Tickets\TicketAccess::class);
        $ticketNumber = (string) $ticket->ticket_number;
        $filename = $this->ticketFilename($ticketNumber);
        $attempts = [
            ['type' => 'grant_url', 'document' => $access->url($ticket, 'whatsapp_fetch')],
        ];

        try {
            $pdfBase64 = base64_encode($this->renderPdfBinary($ticket));

            $attempts[] = ['type' => 'base64_data_uri', 'document' => 'data:application/pdf;base64,'.$pdfBase64];
            $attempts[] = ['type' => 'base64_raw', 'document' => $pdfBase64];
        } catch (Throwable $exception) {
            Log::warning('UltraMsg PDF render failed.', [
                ...$context,
                'ticket_number' => $ticketNumber,
                'error' => self::redact($exception->getMessage()),
            ]);
        }

        foreach ($attempts as $index => $attempt) {
            try {
                $this->sendDocumentMessage(
                    phone: $phone,
                    documentUrl: (string) $attempt['document'],
                    filename: $filename,
                    caption: $caption,
                );

                return;
            } catch (Throwable $exception) {
                Log::warning('UltraMsg document attempt failed.', [
                    ...$context,
                    'attempt' => $index + 1,
                    'attempt_type' => $attempt['type'],
                    'error' => self::redact($exception->getMessage()),
                ]);
            }
        }

        $this->sendTextMessage($phone, $caption."\nDownload Link: ".$access->url($ticket, 'whatsapp'));
    }

    private function renderPdfBinary(Ticket $ticket): string
    {
        return app(\App\Services\Tickets\TicketPdfRenderer::class)->binary($ticket);
    }

    /** Never write a download grant (or inline PDF) into the logs, even when a provider echoes it back in an error. */
    private static function redact(string $message): string
    {
        $message = (string) preg_replace('#/tickets/download/[A-Za-z0-9_-]+#', '/tickets/download/[redacted]', $message);
        $message = (string) preg_replace('#[A-Za-z0-9+/=]{200,}#', '[base64 redacted]', $message);

        return Str::limit($message, 500);
    }

    private function assertSent(array $payload, string $rawBody): void
    {
        $sent = data_get($payload, 'sent');

        if (! in_array($sent, [true, 'true', 1, '1'], true)) {
            throw new RuntimeException('UltraMsg accepted request but did not mark it as sent. Response: '.$rawBody);
        }
    }

    private function apiBasePath(): string
    {
        $account = \App\Integrations\IntegrationManager::runtimeAccount('ultramsg');
        $instanceId = (string) ($account ? $account->field('instance_id') : config('services.ultramsg.instance_id'));
        $baseUrl = rtrim((string) ($account ? ($account->field('base_url') ?: 'https://api.ultramsg.com') : config('services.ultramsg.base_url', 'https://api.ultramsg.com')), '/');

        if ($instanceId === '') {
            throw new RuntimeException('UltraMsg is not configured. Please set ULTRAMSG_INSTANCE_ID and ULTRAMSG_TOKEN.');
        }

        return $baseUrl.'/'.$instanceId;
    }

    private function apiToken(): string
    {
        $account = \App\Integrations\IntegrationManager::runtimeAccount('ultramsg');
        $token = (string) ($account ? $account->secret('token') : config('services.ultramsg.token'));

        if ($token === '') {
            throw new RuntimeException('UltraMsg is not configured. Please set ULTRAMSG_INSTANCE_ID and ULTRAMSG_TOKEN.');
        }

        return $token;
    }

    private function ticketFilename(string $ticketNumber): string
    {
        return 'ticket-'.Str::of($ticketNumber)->replace(['/', '\\', ' '], '-').'.pdf';
    }

    private function ticketTypeFromName(string $ticketName): string
    {
        if (! str_contains($ticketName, ' - ')) {
            return trim($ticketName) !== '' ? trim($ticketName) : 'General';
        }

        $type = trim((string) Str::after($ticketName, ' - '));

        return $type !== '' ? $type : 'General';
    }

    private function isTicketWhatsappSendingEnabled(): bool
    {
        // Environment kill switch (dev/staging) wins over the stored setting, which may be a copy of production's.
        if (! config('notifications.whatsapp_enabled')) {
            return false;
        }

        return (bool) SystemSettings::get('whatsapp_ticket_sending_enabled', true);
    }

    private function normalizePhone(string $phone): ?string
    {
        $normalized = preg_replace('/[^\d+]/', '', trim($phone));
        if (! $normalized) {
            return null;
        }

        $digitsOnly = preg_replace('/[^\d]/', '', $normalized);
        if (preg_match('/^01\d{9}$/', $digitsOnly)) {
            $normalized = '+20'.$digitsOnly;
        }

        if (str_starts_with($normalized, '00')) {
            $normalized = '+'.substr($normalized, 2);
        }

        if (! str_starts_with($normalized, '+')) {
            $normalized = '+'.$normalized;
        }

        if (! preg_match('/^\+\d{8,15}$/', $normalized)) {
            return null;
        }

        // Dev/staging allow-list: numbers outside it are treated as "no valid phone" and skipped.
        $allowlist = config('notifications.phone_allowlist');
        if ($allowlist !== null && ! in_array($normalized, array_map(fn ($p) => $this->normalizePhoneRaw($p), $allowlist), true)) {
            Log::info('WhatsApp recipient blocked by NOTIFY_PHONE_ALLOWLIST.');

            return null;
        }

        return $normalized;
    }

    private function normalizePhoneRaw(string $phone): string
    {
        $n = preg_replace('/[^\d+]/', '', trim($phone));

        return str_starts_with((string) $n, '+') ? $n : '+'.$n;
    }
}
