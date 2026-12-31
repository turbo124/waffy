<?php

declare(strict_types=1);

namespace Turbo124\Waffy;

use InvalidArgumentException;

final class Address
{
    public static function networkKey(string $address): string
    {
        $parts = explode('/', self::normalize($address));
        $packed = (string) inet_pton($parts[0]);

        return bin2hex($packed) . '/' . ($parts[1] ?? strlen($packed) * 8);
    }

    public static function normalize(string $value, bool $cloudflare = false): string
    {
        $parts = explode('/', $value, 2);
        $ip = $parts[0];
        $prefix = $parts[1] ?? null;
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('Invalid IP address.');
        }

        $bytes = (string) inet_pton($ip);
        $bits = strlen($bytes) * 8;
        $minimum = $cloudflare ? ($bits === 32 ? 8 : 12) : 0;
        if ($prefix === null) {
            return (string) inet_ntop($bytes);
        }
        if (!preg_match('/^(0|[1-9][0-9]{0,2})$/D', $prefix)
            || (int) $prefix < $minimum || (int) $prefix > $bits) {
            throw new InvalidArgumentException("CIDR prefix must be between $minimum and $bits.");
        }

        // Mask host bits so equivalent networks share one key.
        $length = (int) $prefix;
        for ($i = 0; $i < strlen($bytes); ++$i) {
            $keep = max(0, min(8, $length - 8 * $i));
            $bytes[$i] = chr(ord($bytes[$i]) & (255 << (8 - $keep)));
        }

        return inet_ntop($bytes) . ($length === $bits ? '' : "/$prefix");
    }
}
