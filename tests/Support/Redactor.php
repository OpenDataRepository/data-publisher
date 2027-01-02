<?php

namespace ODR\Tests\Support;

/**
 * Masks things that must not appear in test output: the dev database is a copy of production, so
 * real users' emails can show up in a response body.  Addresses ending @example.invalid are the
 * suite's own throwaway accounts and stay readable.
 */
final class Redactor
{
    /** @var string[] exact values to mask wherever they appear */
    private static array $known = array();

    public static function addKnown(string $value): void
    {
        if (strlen($value) >= 6)
            self::$known[$value] = $value;
    }

    public static function mask(string $text): string
    {
        foreach (self::$known as $k)
            $text = str_replace($k, '[redacted]', $text);

        // JWTs
        $text = preg_replace('/eyJ[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]*/', '[jwt]', $text) ?? $text;
        // "Authorization: Bearer xxx"
        $text = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-~+\/=]{8,}/i', '$1[token]', $text) ?? $text;
        // JSON / form values with telling names
        $text = preg_replace(
            '/("?(?:refresh_token|device_code|user_code|access_token|token|password|plainPassword|secret|api_key)"?\s*[:=]\s*"?)[^"&,}\s]{4,}/i',
            '$1[redacted]',
            $text
        ) ?? $text;
        // long hex strings (refresh tokens, device codes, hashes)
        $text = preg_replace('/\b[a-f0-9]{40,}\b/i', '[hex]', $text) ?? $text;
        // emails, except the suite's own
        $text = preg_replace_callback(
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}/',
            static fn(array $m) => str_ends_with(strtolower($m[0]), '@example.invalid') ? $m[0] : '[email]',
            $text
        ) ?? $text;

        return $text;
    }
}
