<?php
declare(strict_types=1);

namespace Tapin;

final class Values
{
    private const DIGITS = [
        '۰'=>'0', '۱'=>'1', '۲'=>'2', '۳'=>'3', '۴'=>'4', '۵'=>'5', '۶'=>'6', '۷'=>'7', '۸'=>'8', '۹'=>'9',
        '٠'=>'0', '١'=>'1', '٢'=>'2', '٣'=>'3', '٤'=>'4', '٥'=>'5', '٦'=>'6', '٧'=>'7', '٨'=>'8', '٩'=>'9',
    ];

    public static function label(mixed $value): string
    {
        $value = strtr((string) $value, ['ي'=>'ی', 'ك'=>'ک', "\u{200c}"=>' ', "\u{200f}"=>'', "\u{200e}"=>'']);
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    public static function money(mixed $value): int
    {
        if (is_float($value)) {
            if (!is_finite($value) || floor($value) !== $value || abs($value) > 999999999999999) {
                throw new \InvalidArgumentException('مبلغ باید عدد صحیح ریالی و حداکثر ۱۵ رقم باشد.');
            }
            return (int) $value;
        }

        $text = trim(strtr((string) $value, self::DIGITS + ['−'=>'-', '٬'=>',']));
        if (!preg_match('/\A[+-]?(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+|[0-9]{1,3}(?:[ \x{00a0}\x{202f}][0-9]{3})+)\z/u', $text)) {
            throw new \InvalidArgumentException('مبلغ باید عدد صحیح ریالی با جداکنندهٔ معتبر باشد.');
        }
        $digits = ltrim(str_replace([',', ' ', "\u{00a0}", "\u{202f}"], '', $text), '+-0');
        if (strlen($digits) > 15) {
            throw new \InvalidArgumentException('مبلغ باید حداکثر ۱۵ رقم باشد.');
        }
        return (int) (($text[0] === '-' ? '-' : '') . ($digits === '' ? '0' : $digits));
    }

    public static function add(int $left, int $right): int
    {
        $sum = $left + $right;
        if (!is_int($sum) || $sum === PHP_INT_MIN) {
            throw new \OverflowException('مجموع از محدودهٔ عدد صحیح پشتیبانی‌شده خارج است.');
        }
        return $sum;
    }
}
