<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Signature;

use Closure;

/**
 * Post-serialization patcher. Locates the single signature placeholder, fills
 * /ByteRange with the real offsets, signs the two byte ranges, and writes the
 * signature hex into /Contents - all in place so the total byte length (and
 * therefore the xref offsets) is preserved. The signer is injectable for
 * testing; production delegates to SignatureFormat::signer().
 */
final readonly class SignaturePatcher
{
    /** @var (Closure(string): string)|null */
    private ?Closure $injectedSigner;

    /**
     * @param (callable(string): string)|null $signer returns DER bytes for the given data; null uses SignatureFormat::signer()
     */
    public function __construct(?callable $signer = null)
    {
        $this->injectedSigner = $signer !== null ? Closure::fromCallable($signer) : null;
    }

    public function patch(string $bytes, Signature $sig): string
    {
        $signer = $this->injectedSigner ?? function (string $data) use ($sig): string {
            $der = $sig->format->signer()->sign($data, $sig->certificate);
            if ($sig->tsa !== null) {
                $der = (new SignatureTimestamper($sig->tsa->hash))->timestamp($der, $sig->tsa->client);
            }
            return $der;
        };

        return (new ContentRangePatcher())->patch($bytes, 0, $sig->maxSignatureBytes * 2, $signer);
    }
}
