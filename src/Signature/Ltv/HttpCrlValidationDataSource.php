<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Signature\Ltv;

use DragonOfMercy\PhpPdf\Exception\PdfException;

/**
 * Default ValidationDataSource: embeds every certificate in the chain and, for
 * each non-root certificate, fetches the CRL named by its first http(s)
 * distribution point. Other schemes are ignored: the URLs come from the
 * certificate, so they must never reach a local file or stream wrapper.
 * Redirects are followed one by one with the same check.
 * CRL-only; see HttpOcspValidationDataSource for OCSP. Network or parse
 * failures throw rather than silently dropping revocation data.
 *
 * @internal
 */
final class HttpCrlValidationDataSource implements ValidationDataSource
{
    private const int MAX_REDIRECTS = 5;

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
            $httpUrl = array_find($urls, self::isHttp(...));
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
        // The stream wrapper would follow a redirect without checking its scheme.
        $context = stream_context_create(['http' => ['timeout' => 10, 'follow_location' => 0]]);
        $current = $url;
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $body = @file_get_contents($current, false, $context);
            $headers = $body === false ? [] : http_get_last_response_headers() ?? [];
            if (preg_match('~^HTTP/\S+ 3~', $headers[0] ?? '') !== 1) {
                if ($body === false || $body === '') {
                    throw new PdfException("Failed to fetch CRL from {$url}");
                }
                return $body;
            }
            $location = array_find($headers, static fn(string $header): bool => stripos($header, 'Location:') === 0);
            if ($location === null) {
                throw new PdfException("Failed to fetch CRL from {$url}: redirect without a target");
            }
            $current = self::redirectTarget($current, trim(substr($location, strlen('Location:'))));
            if (!self::isHttp($current)) {
                throw new PdfException("Failed to fetch CRL from {$url}: redirected to '{$current}', which is not http(s)");
            }
        }
        throw new PdfException("Failed to fetch CRL from {$url}: more than " . self::MAX_REDIRECTS . ' redirects');
    }

    private static function isHttp(string $url): bool
    {
        return preg_match('~^https?://~i', $url) === 1;
    }

    /** Resolves a Location header, which may be relative to the redirected URL. */
    private static function redirectTarget(string $from, string $location): string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $location) === 1) {
            return $location;
        }
        if (preg_match('~^(https?:)(//[^/?#]*)([^?#]*/)?~i', $from, $base) !== 1) {
            return $location;
        }
        return match (true) {
            str_starts_with($location, '//') => $base[1] . $location,
            str_starts_with($location, '/') => $base[1] . $base[2] . $location,
            default => $base[1] . $base[2] . ($base[3] ?? '/') . $location,
        };
    }
}
