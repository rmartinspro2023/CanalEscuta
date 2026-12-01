<?php

namespace CanalEscuta;

final class Protocol
{
    public const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    public const SIZE = 16;
    public const REGEX = '/^[2-9A-HJKMNP-Z]{16}$/';

    public static function generate(): string
    {
        $protocol = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::SIZE; $i++) {
            $protocol .= self::ALPHABET[random_int(0, $max)];
        }
        return $protocol;
    }

    public static function hmac(string $protocol): string
    {
        $pepper = getenv('PROTOCOL_PEPPER') ?: 'dev-pepper-change-in-production';
        return hash_hmac('sha256', $protocol, $pepper, true);
    }

    public static function normalize(string $protocol): string
    {
        return strtoupper(trim($protocol));
    }

    public static function valid(string $protocol): bool
    {
        return (bool) preg_match(self::REGEX, $protocol);
    }
}
