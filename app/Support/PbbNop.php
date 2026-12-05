<?php

namespace App\Support;

final class PbbNop
{
    public static function normalize(string $nop): string
    {
        // NOP is an identifier: never cast digits to a number or drop "0".
        return preg_replace('/\D+/', '', $nop) ?? '';
    }
}
