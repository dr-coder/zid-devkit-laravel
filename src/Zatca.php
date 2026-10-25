<?php

namespace ZidDevKit\Laravel;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * ZATCA simplified-invoice QR (Phase 1 fields): TLV records → Base64. For Phase 2, pass tags 6–9 from your signing solution in $extra.
 *   Zatca::qr('متجري', '310122393500003', '115.00', '15.00');
 */
class Zatca
{
    public static function tlv(array $fields): string
    {
        ksort($fields);
        $out = '';
        foreach ($fields as $tag => $value) {
            $value = (string) $value;
            if (strlen($value) > 255) {
                throw new InvalidArgumentException("ZATCA QR tag {$tag} is ".strlen($value).' bytes (max 255)');
            }
            $out .= chr((int) $tag).chr(strlen($value)).$value;
        }

        return base64_encode($out);
    }

    public static function qr(string $seller, string $vatNumber, string|float $total, string|float|null $vatTotal = null,
        DateTimeInterface|string|null $timestamp = null, array $extra = []): string
    {
        if (! preg_match('/^3\d{13}3$/', $vatNumber)) {
            throw new InvalidArgumentException('VAT number must be 15 digits starting and ending with 3');
        }
        $money = fn ($v) => number_format(round((float) $v + 0.0, 2, PHP_ROUND_HALF_UP), 2, '.', '');
        $vatTotal ??= (float) $total * 0.15 / 1.15;
        $ts = $timestamp instanceof DateTimeInterface ? $timestamp->format('Y-m-d\TH:i:s\Z')
            : ($timestamp ?? gmdate('Y-m-d\TH:i:s\Z'));

        return self::tlv([1 => $seller, 2 => $vatNumber, 3 => $ts, 4 => $money($total), 5 => $money($vatTotal)] + $extra);
    }
}
