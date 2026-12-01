<?php

namespace App\Support;

class Format
{
    public static function bytes(int $bytes, int $decimals = 2): string
    {
        $units = ['B', 'kB', 'MB', 'GB', 'TB', 'PB'];
        $factor = $bytes > 0 ? min((int) floor(log($bytes, 1024)), count($units) - 1) : 0;
        $n = $bytes / (1024 ** $factor);

        return ($n > 0 ? rtrim(rtrim(number_format($n, $decimals, '.', ''), '0'), '.') : '0').' '.$units[$factor];
    }
}
