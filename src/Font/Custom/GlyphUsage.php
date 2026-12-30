<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom;

/**
 * Mutable collector of glyph IDs actually emitted into content streams, with
 * the codepoint each one was used for (the lowest when there are several),
 * bucketed by the FontRegistry usage key (CustomFontKey::toRegistryKey()).
 * This is the only mutable piece of the custom-font pipeline; it is injected
 * explicitly (never a singleton) so two Documents never share usage.
 *
 * @internal
 */
final class GlyphUsage
{
    /** @var array<string, array<int, int>> usageKey => used GID => lowest codepoint it was used for */
    private array $used = [];

    public function record(string $usageKey, int $gid, int $codepoint): void
    {
        $this->used[$usageKey][$gid] = min($this->used[$usageKey][$gid] ?? $codepoint, $codepoint);
    }

    /**
     * @return array<int, true> set of used GIDs ([] if the key was never seen)
     */
    public function usedGids(string $usageKey): array
    {
        return array_fill_keys(array_keys($this->codepointByGid($usageKey)), true);
    }

    /**
     * @return array<int, int> used GID => codepoint ([] if the key was never seen)
     */
    public function codepointByGid(string $usageKey): array
    {
        return $this->used[$usageKey] ?? [];
    }
}
