<?php

namespace App\Services\Store;

/**
 * Canonical string is caller + "\n" + unix timestamp + "\n" + sha256(raw body).
 * The signature is hex HMAC-SHA256 of that string. Callers must sign the exact bytes they send.
 */
final class StoreHmac
{
    public static function sign(string $secret, string $caller, string $timestamp, string $rawBody): string
    {
        return hash_hmac('sha256', $caller."\n".$timestamp."\n".hash('sha256', $rawBody), $secret);
    }

    public static function matches(string $secret, string $caller, string $timestamp, string $rawBody, string $given): bool
    {
        if ($secret === '' || $given === '') {
            return false;
        }

        return hash_equals(self::sign($secret, $caller, $timestamp, $rawBody), $given);
    }
}
