<?php

namespace App\Support;

/**
 * USSD lists. offers() and nextKey() are written the same way in the phone app
 * (ussd/UssdOffers.kt): it finds the picked offer by its text, so change both together.
 */
final class UssdMenu
{
    private const NEXT = '(?:next|more|পরবর্তী|পরের|আরও|আরো)(?:\s+(?:pages?|offers?|list|পেজ|পাতা|অফার))?';

    /** The numbered lines of a USSD screen: "1. TK49: 70MIN" → ['1' => 'TK49: 70MIN']. */
    /** @return array<string, string> number => text, as on the screen */
    public static function options(?string $screen): array
    {
        preg_match_all('/^[ \t]*(\d{1,2})[ \t]*[.):-][ \t]*(\S.*)$/mu', str_replace("\r", '', (string) $screen), $m, PREG_SET_ORDER);

        $options = [];
        foreach ($m as [, $number, $text]) {
            $options[$number] ??= trim($text);
        }

        return $options;
    }

    /**
     * The offers on one page: like options(), but an offer written over two lines is
     * one, and "Next", "Back", "Main menu", "Reply with …" are left out.
     *
     * @return array<string, string> number => text on one line
     */
    public static function offers(?string $screen): array
    {
        $offers = [];
        $current = null;
        $last = -1;
        foreach (self::lines($screen) as $line) {
            if (self::lineKey($line) !== null) {
                $current = null;

                continue;
            }
            $option = preg_match('/^(\d{1,2})\s*[.):-]\s*(\S.*)$/u', $line, $m) === 1;
            if ($option && preg_match('/^(?:back|prev(?:ious)?|main\s*menu|exit|cancel|log\s*out|পূর্ববর্তী|আগের)(?!\p{L})[^0-9]{0,20}(?:\d\s*\.?\s*log\s*out)?$/iu', $m[2])) {
                $current = null;
            } elseif ($option && (int) $m[1] > $last && ! preg_match('/^\d{1,2}:\d{2}(?!\d)/', $line)) {
                // A smaller number is not a new option: "1.5GB" on the second line of offer 3.
                $last = (int) $m[1];
                $current = $m[1];
                $offers[$current] = $m[2];
            } elseif (preg_match('/^(?:reply|enter|type|select|choose|press|input|send|dial|please)(?!\p{L})/iu', $line)) {
                $current = null;
            } elseif ($current !== null) {
                $offers[$current] .= ' ' . $line;
            }
        }

        return $offers;
    }

    /** What to type for the next page, as the screen says: "* Next", "Next Page *", "99. More" … null = the last page. */
    public static function nextKey(?string $screen): ?string
    {
        foreach (self::lines($screen) as $line) {
            if (($key = self::lineKey($line)) !== null) {
                return $key;
            }
        }

        return null;
    }

    /** The one price an offer names ("TK49: 70MIN", "5GB 199 Tk", "৳৫০"); null when it names none, two, or maybe a cashback: staff type it. */
    public static function price(string $text): ?float
    {
        $text = strtr($text, array_combine(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], range('0', '9')));
        if (preg_match('/cash\s*back|discount|commission|\bsave\b|\boff\b|ক্যাশব্যাক|ছাড়/iu', $text)) {
            return null;
        }
        $number = '(\d[\d,]*(?:\.\d{1,2})?)';
        preg_match_all("/(?:tk|bdt|taka|৳|টাকা)\s*[.:=]?\s*{$number}/iu", $text, $before);
        preg_match_all("/{$number}\s*(?:tk|bdt|taka|৳|টাকা|\/-)/iu", $text, $after);
        $prices = collect([...$before[1], ...$after[1]])->map(fn ($n) => (float) str_replace(',', '', $n))->filter()->unique();

        return $prices->count() === 1 ? $prices->first() : null;
    }

    /** What may be typed into a USSD menu by hand. */
    public static function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^[0-9*#]{1,12}$/', $value) ? $value : null;
    }

    /** @return array<int, string> */
    private static function lines(?string $screen): array
    {
        $lines = array_map(fn ($l) => trim((string) preg_replace('/\s+/u', ' ', $l)), preg_split('/\R/u', (string) $screen) ?: []);

        return array_values(array_filter($lines, fn ($l) => $l !== ''));
    }

    private static function lineKey(string $line): ?string
    {
        $verb = '(?:reply|press|type|enter|send|dial)';
        if (preg_match('/^(?:' . $verb . '\s+)?([*#]|\d{1,2})\s*[.):=>-]*\s*(?:(?:for|to\s+see)\s+)?' . self::NEXT . '[\s.:)>-]*$/iu', $line, $m)
            || preg_match('/^(?:(?:for|to\s+see)\s+)?' . self::NEXT . '\s*[=:(>-]*\s*(?:' . $verb . '\s+)?([*#]|\d{1,2})[\s.)]*$/iu', $line, $m)) {
            return $m[1];
        }

        return null;
    }
}
