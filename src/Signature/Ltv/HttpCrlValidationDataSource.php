<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Signature\Ltv;

use DragonOfMercy\PhpPdf\Exception\PdfException;

/**
 * Default ValidationDataSource: embeds every certificate in the chain and, for
 * each non-root certificate, fetches the CRL named by its first http(s)
 * distribution point. Other schemes are ignored: the URLs come from the
 * certificate, so they must never reach a local file or stream wrapper.
 * Redirects are not followed, for the same reason.
 * CRL-only; see HttpOcspValidationDataSource for OCSP. Network or parse
 * failures throw rather than silently dropping revocation data.
 *
 * @internal
 */
final class HttpCrlValidationDataSource implements ValidationDataSource
{
    /**
     * @param (\Closure(string): string)|null $fetch receives the CRL URL and
     *        returns the response body; null fetches it over HTTP
     */
    public function __construct(private readonly ?\Closure $fetch = null) {}

    public function collect(array $chainPem): ValidationMaterial
    {
        $certs = [];
        $crls = [];
        foreach ($chainPem as $pem) {
            $certs[] = CertificateChain::pemToDer($pem);
            if (CertificateChain::isSelfSigned($pem)) {
                continue;
            }
            $urls = CertificateChain::crlUrls($pem);
            if ($urls === []) {
                throw new PdfException('Certificate has no CRL distribution point; cannot make it LTV');
            }
            $httpUrl = array_find($urls, static fn(string $url): bool => preg_match('~^https?://~i', $url) === 1);
            if ($httpUrl === null) {
                throw new PdfException("Certificate has no http(s) CRL distribution point, got '" . implode("', '", $urls) . "'");
            }
            $crls[] = $this->fetchCrlDer($httpUrl);
        }
        return ValidationMaterial::of($certs, $crls);
    }

    private function fetchCrlDer(string $url): string
    {
        $body = $this->fetch === null ? self::httpGet($url) : ($this->fetch)($url);
        if (str_starts_with(ltrim($body), '-----BEGIN X509 CRL-----')) {
            $body = CertificateChain::pemToDer($body, 'X509 CRL');
        }
        if (!str_starts_with($body, "\x30")) {
            throw new PdfException("Response from {$url} is not a CRL");
        }
        return $body;
    }

    private static function httpGet(string $url): string
    {
        $context = stream_context_create(['http' => ['timeout' => 10, 'follow_location' => 0]]);
        $body = @file_get_contents($url, false, $context);
        // An unfollowed redirect still returns its body, so check the status too.
        $statusLine = http_get_last_response_headers()[0] ?? '';
        if ($body === false || $body === '' || preg_match('~^HTTP/\S+ 3~', $statusLine) === 1) {
            throw new PdfException("Failed to fetch CRL from {$url}");
        }
        return $body;
    }
}
