<?php

namespace App\Services\Store;

/**
 * Same rules as WPSaleHub\Platform\Slugs in the store repo.
 * The real provisioner still runs `wp wsh validate-slug` (it also knows
 * the network's illegal_names). This check is the first gate only.
 */
final class StoreSlug
{
    public const MIN_LENGTH = 3;

    public const MAX_LENGTH = 30;

    public const RESERVED = [
        'www', 'admin', 'api', 'app', 'mail', 'ai', 'support', 'help', 'status',
        'blog', 'docs', 'cdn', 'static', 'login', 'billing', 'pay',
    ];

    public const PHISHING_WORDS = ['bkash', 'nagad', 'rocket', 'bank', 'verify', 'login', 'otp', 'secure'];

    /**
     * @return array{valid: bool, slug: string, error: string}
     */
    public static function validate(string $raw): array
    {
        $slug = strtolower(trim($raw));
        $fail = static fn (string $error): array => ['valid' => false, 'slug' => $slug, 'error' => $error];

        if ($slug === '') {
            return $fail('Slug is empty.');
        }
        $len = strlen($slug);
        if ($len < self::MIN_LENGTH || $len > self::MAX_LENGTH) {
            return $fail(sprintf('Slug must be %d-%d characters.', self::MIN_LENGTH, self::MAX_LENGTH));
        }
        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $slug)) {
            return $fail('Use only a-z, 0-9 and hyphens; no hyphen at the start or end.');
        }
        if (str_contains($slug, '--')) {
            return $fail('Double hyphens are not allowed.');
        }
        if (ctype_digit($slug)) {
            return $fail('Slug cannot be only numbers.');
        }
        if (in_array($slug, self::RESERVED, true)) {
            return $fail('This name is reserved.');
        }
        foreach (self::PHISHING_WORDS as $word) {
            if (str_contains($slug, $word)) {
                return $fail(sprintf('Slug may not contain "%s".', $word));
            }
        }

        return ['valid' => true, 'slug' => $slug, 'error' => ''];
    }
}
