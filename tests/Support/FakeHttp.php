<?php

declare(strict_types=1);

/*
 * Shadows the PHP HTTP functions called by the signature clients, so their
 * stream transport can be tested offline. Loading FakeHttp declares them; they
 * defer to the real functions unless a fake response is set.
 */

namespace DragonOfMercy\PhpPdf\Tests\Support {
    final class FakeHttp
    {
        /** @var array{body: string, statusLine: string}|null */
        public static ?array $response = null;

        /** @var array<mixed> stream context options of the last faked request */
        public static array $options = [];

        /** @param resource|null $context */
        public static function get(string $url, bool $include, mixed $context): string|false
        {
            if (self::$response === null) {
                return \file_get_contents($url, $include, $context);
            }
            self::$options = $context === null ? [] : stream_context_get_options($context);
            return self::$response['body'];
        }

        /** @return list<string>|null */
        public static function headers(): ?array
        {
            return self::$response === null ? \http_get_last_response_headers() : [self::$response['statusLine']];
        }
    }
}

namespace DragonOfMercy\PhpPdf\Signature {
    use DragonOfMercy\PhpPdf\Tests\Support\FakeHttp;

    /** @param resource|null $context */
    function file_get_contents(string $url, bool $include = false, mixed $context = null): string|false
    {
        return FakeHttp::get($url, $include, $context);
    }
}

namespace DragonOfMercy\PhpPdf\Signature\Ltv {
    use DragonOfMercy\PhpPdf\Tests\Support\FakeHttp;

    /** @param resource|null $context */
    function file_get_contents(string $url, bool $include = false, mixed $context = null): string|false
    {
        return FakeHttp::get($url, $include, $context);
    }

    /** @return list<string>|null */
    function http_get_last_response_headers(): ?array
    {
        return FakeHttp::headers();
    }
}
