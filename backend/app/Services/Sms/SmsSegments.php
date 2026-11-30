<?php

namespace App\Services\Sms;

/**
 * How many SMS parts a message costs. GSM-7 text: 160 characters, or 153 per part when split.
 * Anything outside GSM-7 (every Bangla message) is UCS-2: 70 characters, or 67 per part.
 */
class SmsSegments
{
    private const GSM = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    private const GSM_EXTENDED = '^{}\\[~]|€';

    /** @return array{segments: int, unicode: bool, length: int} */
    public static function count(string $message): array
    {
        $chars = mb_str_split($message);
        $unicode = false;
        $gsmLength = 0;
        foreach ($chars as $c) {
            if (str_contains(self::GSM_EXTENDED, $c)) {
                $gsmLength += 2; // escape + char
            } elseif (str_contains(self::GSM, $c)) {
                $gsmLength++;
            } else {
                $unicode = true;
                break;
            }
        }

        if ($unicode) {
            // UCS-2 counts UTF-16 code units: characters outside the BMP (emoji) take two.
            $length = intdiv(strlen(mb_convert_encoding($message, 'UTF-16BE', 'UTF-8')), 2);

            return ['segments' => $length <= 70 ? 1 : (int) ceil($length / 67), 'unicode' => true, 'length' => $length];
        }

        return ['segments' => $gsmLength <= 160 ? 1 : (int) ceil($gsmLength / 153), 'unicode' => false, 'length' => $gsmLength];
    }
}
