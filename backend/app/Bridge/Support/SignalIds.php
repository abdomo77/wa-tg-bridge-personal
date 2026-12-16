<?php

namespace App\Bridge\Support;

/**
 * Signal identities mapped to the integer ids the router uses. A destination's ACI (UUID) becomes a 52-bit hash
 * (stable, positive, exact as a JavaScript number). Message ids need no mapping: Signal identifies a message by
 * its sent timestamp in milliseconds, which fits the unsigned BIGINT columns.
 */
final class SignalIds
{
    public static function aciToInt(string $aci): int
    {
        return max(1, hexdec(substr(sha1('aci:'.strtolower(trim($aci))), 0, 13)));
    }

    public static function validAci(?string $aci): bool
    {
        return is_string($aci) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $aci) === 1;
    }

    /**
     * What a user may type as a destination: a phone number (+E.164) or a Signal username (name.01).
     *
     * @return array{type: 'number'|'username', value: string}|null
     */
    public static function parseRecipient(string $input): ?array
    {
        $value = trim($input);
        $digits = preg_replace('/[\s\-().]/', '', $value) ?? '';
        if (preg_match('/^\+?[1-9]\d{7,14}$/', $digits)) {
            return ['type' => 'number', 'value' => '+'.ltrim($digits, '+')];
        }
        $username = strtolower(preg_replace('/^(u:|@)/i', '', $value) ?? '');
        if (preg_match('/^[a-z_][a-z0-9_]{2,31}\.\d{2,9}$/', $username)) {
            return ['type' => 'username', 'value' => $username];
        }

        return null;
    }
}
