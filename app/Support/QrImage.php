<?php

namespace App\Support;

use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * S3: every ticket QR code (web pages, PDFs, e-mails, admin, scanner, mobile API) is drawn on this server. The payload
 * is encoded exactly as given (the same value the scanner already reads), so a code scans identically to the ones the
 * old external renderer drew; the payload never leaves the server. There is deliberately no switch back to a third-party
 * renderer: the payload is what admits a person to an event.
 */
class QrImage
{
    /** An <img src> for the payload: a PNG data URI. $size is kept for callers' readability; the image scales in CSS. */
    public static function src(string $payload, int $size = 260): string
    {
        return self::pngDataUri($payload);
    }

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
