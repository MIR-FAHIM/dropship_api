<?php

namespace App\Service\Connector;

/**
 * Text that people typed (chats, notes, tickets), made safe to send to Claude: phone, card, bank and ID numbers,
 * emails, passwords and codes are replaced. A name or an address inside a sentence can not be recognised and stays.
 */
class PrivateText
{
    private const MAX = 1000;

    public static function clean(?string $text, int $max = self::MAX): ?string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        if (str_starts_with($text, '📍')) {
            return '[location]';
        }
        if (str_starts_with($text, '👤')) {
            return '[contact card]';
        }
        $text = mb_scrub($text);
        $text = preg_replace('/[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+/u', '[email hidden]', $text);
        // "password: abc", "OTP 1234", "পাসওয়ার্ড হলো abc1"
        $text = preg_replace('/((?:pass\s?word|passcode|\bpass\b|\bpin\b|\botp\b|পাসও(?:য়|য়)ার্ড|পিন|ওটিপি)(?:\s*(?:is|code|হলো|হচ্ছে|কোড))*\s*(?:[:=\-]+\s*|(?=\S*[\d০-৯])))\S+/iu', '$1[hidden]', $text);
        // 10 digits or more, also Bangla digits and with spaces or dashes. Order numbers and dates stay.
        $text = preg_replace_callback('/ORD-[\w-]+|(?<!\d)20\d\d-[01]\d-[0-3]\d(?!\d)|\+?[\d০-৯](?:[\s\-().\/]{0,3}[\d০-৯]){9,}/u',
            fn ($m) => preg_match('/^(ORD-|20\d\d-[01]\d-[0-3]\d$)/', $m[0]) ? $m[0] : '[number hidden]', $text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
    }
}
