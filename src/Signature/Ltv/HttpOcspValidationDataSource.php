<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Signature\Ltv;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Signature\Asn1\CertificateFields;
use DragonOfMercy\PhpPdf\Signature\Asn1\Der;
use DragonOfMercy\PhpPdf\Signature\Asn1\OcspRequestBuilder;

/**
 * OCSP-based ValidationDataSource, peer to HttpCrlValidationDataSource: embeds
 * every certificate in the chain and, for each non-root certificate, builds an
 * OCSPRequest against its issuer (matched by name in the chain), fetches the
 * response from the responder named in the certificate's AIA extension, and
 * embeds it. Network or parse failures and non-successful responses throw
 * rather than dropping revocation data. The OcspClient is injectable so tests can run offline.
 *
 * @internal
 */
final readonly class HttpOcspValidationDataSource implements ValidationDataSource
{
    private OcspClient $client;

    public function __construct(?OcspClient $client = null)
    {
        $this->client = $client ?? new HttpOcspClient();
    }

    /**
     * @param list<string> $chainPem the signer certificate first, then its
     *        issuer chain in any order, all PEM-encoded
     */
    public function collect(array $chainPem): ValidationMaterial
    {
        $certs = array_map(static fn(string $pem): string => CertificateChain::pemToDer($pem), $chainPem);
        $ocsps = [];
        foreach ($chainPem as $index => $pem) {
            if (CertificateChain::isSelfSigned($pem)) {
                continue;
            }
            $issuerDer = self::findIssuer($certs[$index], $certs);
            $urls = CertificateChain::ocspUrls($pem);
            if ($urls === []) {
                throw new PdfException('Certificate has no OCSP responder URL (AIA); cannot make it LTV');
            }
            $request = OcspRequestBuilder::build($certs[$index], $issuerDer);
            $response = $this->client->request($urls[0], $request);
            self::assertSuccessful($response, $urls[0]);
            $ocsps[] = $response;
        }
        return ValidationMaterial::of($certs, [], $ocsps);
    }

    /** @param list<string> $chainDer */
    private static function findIssuer(string $certDer, array $chainDer): string
    {
        $fields = CertificateFields::fromDer($certDer);
        foreach ($chainDer as $candidate) {
            if (CertificateFields::fromDer($candidate)->subjectNameDer() === $fields->issuerNameDer()) {
                return $candidate;
            }
        }
        throw new PdfException(
            'Certificate with serial ' . bin2hex($fields->serialNumber()) . ' has no issuer in chain; cannot build OCSP request',
        );
    }

    /** OCSPResponse ::= SEQUENCE { responseStatus ENUMERATED, ... }, 0 = successful. */
    private static function assertSuccessful(string $response, string $url): void
    {
        $outer = Der::readHeader($response, 0);
        if ($outer['tag'] !== 0x30 || $outer['length'] < 3) {
            throw new PdfException("Response from {$url} is not an OCSP response");
        }
        $status = Der::readHeader($response, $outer['valueStart']);
        if ($status['tag'] !== 0x0A || $status['length'] !== 1) {
            throw new PdfException("Response from {$url} is not an OCSP response");
        }
        $code = Der::readInt($response, $status);
        if ($code !== 0) {
            throw new PdfException("OCSP responder {$url} returned status {$code}, expected 0 (successful)");
        }
    }
}
