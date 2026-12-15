<?php
declare(strict_types=1);

namespace Chat\Core;

/**
 * Normalizacion de telefonos.
 * - digits(): deja solo digitos.
 * - key(): ultimos 10 digitos; sirve para reconocer el mismo abonado aunque llegue como
 *   +54 9 11..., 54 11..., 011 15... (formatos tipicos de Argentina).
 */
final class Phone
{
    public static function digits(string $s): string
    {
        return preg_replace('/\D+/', '', $s) ?? '';
    }

    public static function key(string $digits): string
    {
        $d = self::digits($digits);
        return strlen($d) > 10 ? substr($d, -10) : $d;
    }

    public static function pretty(string $digits): string
    {
        return '+' . $digits;
    }
}
