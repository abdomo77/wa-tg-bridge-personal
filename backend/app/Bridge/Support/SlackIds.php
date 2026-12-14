<?php

namespace App\Bridge\Support;

use InvalidArgumentException;

/**
 * Reversible mapping between Slack string ids and the integer columns the bridge stores for its destination
 * (telegram_id, live_telegram_id, tg_message_id, tg_chat_id). Keeps the schema and router unchanged.
 *
 *  - Member ids (U0ABC123, W…, B…): base36, at most 12 characters (36^12 < PHP_INT_MAX).
 *  - Message timestamps ("1734123456.123456", always 6 decimals): the digits without the dot.
 */
final class SlackIds
{
    private const DIGITS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public static function memberToInt(string $id): int
    {
        $id = strtoupper(trim($id));
        if (! preg_match('/^[A-Z][A-Z0-9]{1,11}$/', $id)) {
            throw new InvalidArgumentException('Not a Slack id');
        }
        $n = 0;
        foreach (str_split($id) as $c) {
            $n = $n * 36 + strpos(self::DIGITS, $c);
        }

        return $n;
    }

    public static function intToMember(int $n): string
    {
        if ($n <= 0) {
            throw new InvalidArgumentException('Not an encoded Slack id');
        }
        $s = '';
        while ($n > 0) {
            $s = self::DIGITS[$n % 36].$s;
            $n = intdiv($n, 36);
        }

        return $s;
    }

    public static function isMemberId(string $value): bool
    {
        return (bool) preg_match('/^[UWB][A-Z0-9]{6,11}$/', strtoupper(trim($value)));
    }

    public static function tsToInt(string $ts): int
    {
        if (! preg_match('/^\d{9,11}\.\d{6}$/', $ts)) {
            throw new InvalidArgumentException('Not a Slack message ts');
        }

        return (int) str_replace('.', '', $ts);
    }

    public static function intToTs(int $n): string
    {
        $s = (string) $n;

        return substr($s, 0, -6).'.'.substr($s, -6);
    }
}
