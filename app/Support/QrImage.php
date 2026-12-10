<?php

namespace App\Support;

use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Renders a QR code on this server. The payload is encoded exactly as given (same value the scanner already reads), so
 * the code scans identically to the externally rendered one; nothing about the ticket leaves the server.
 */
class QrImage
{
    public static function pngDataUri(string $payload, int $scale = 8): string
    {
        $options = new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'scale' => $scale,
            'quietzoneSize' => 2,
            'outputBase64' => true,
        ]);

        return (new QRCode($options))->render($payload);
    }
}
