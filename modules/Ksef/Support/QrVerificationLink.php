<?php

namespace Modules\Ksef\Support;

use DOMDocument;
use DOMXPath;
use Throwable;

/**
 * The KOD I verification link encoded in a KSeF invoice's QR code.
 *
 * KSeF 2.0 replaced the old /web/verify?nr= page with:
 *   {qr-base}/invoice/{seller NIP}/{issue date DD-MM-YYYY}/{hash}
 * where the hash is SHA-256 of the raw XML bytes, Base64URL without padding.
 * The old link is rejected by the Ministry's verifier.
 */
final class QrVerificationLink
{
    public static function forInvoiceXml(string $xml, ?string $environment = null): ?string
    {
        if (trim($xml) === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument;
            $loaded = $document->loadXML($xml, LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            if (! $loaded) {
                return null;
            }

            $xpath = new DOMXPath($document);

            $issueDate = trim((string) $xpath->query('//*[local-name()="P_1"]')?->item(0)?->nodeValue);
            $sellerNip = Nip::normalize((string) $xpath->query('//*[local-name()="Podmiot1"]//*[local-name()="NIP"]')?->item(0)?->nodeValue);

            if ($sellerNip === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $issueDate) !== 1) {
                return null;
            }

            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $issueDate);

            if ($date === false || $date->format('Y-m-d') !== $issueDate) {
                return null;
            }

            $base = self::baseUrl($environment);

            if ($base === null) {
                return null;
            }

            $hash = rtrim(strtr(base64_encode(hash('sha256', $xml, true)), '+/', '-_'), '=');

            return $base.'/invoice/'.$sellerNip.'/'.$date->format('d-m-Y').'/'.$hash;
        } catch (Throwable) {
            return null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** The verifier host for a KSeF environment (integration/TE, demo or prod). */
    public static function baseUrl(?string $environment = null): ?string
    {
        $environment ??= (string) config('ksef.environment', 'prod');
        $base = config('ksef.qr_endpoints.'.$environment);

        return is_string($base) && $base !== '' ? rtrim($base, '/') : null;
    }
}
