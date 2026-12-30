<?php

namespace App\Support\Export;

use App\Support\DocumentSequences;
use Illuminate\Support\HtmlString;

/**
 * A document's number in a print view: inside a text (whole) and in the foot of a page (foot). It holds the fiscal
 * year's name, which a user writes (database `document_sequences`).
 */
final class PrintText
{
    /**
     * $text escaped for HTML, each document number in it kept on one line (print.layout, `.number`): the browser may
     * break a line after a hyphen. As the screens draw it (frontend DocText).
     */
    public static function whole(?string $text): HtmlString
    {
        $numbers = '/(\b(?:'.implode('|', DocumentSequences::PREFIXES).')-.{1,20}?-\d{5,})/u';
        // The one group of $numbers puts each number at an odd place.
        $parts = preg_split($numbers, (string) $text, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [(string) $text];

        return new HtmlString(implode('', array_map(
            fn (string $part, int $at) => $at % 2 === 0 ? e($part) : '<span class="number">'.e($part).'</span>', $parts, array_keys($parts))));
    }

    /**
     * $number for print.layout's foot (decision 164), as the inside of a CSS string: isolated left to right, since an Arabic
     * year's name would turn its parts around, and every character but an ASCII letter, digit or hyphen escaped.
     * Null for a draft, which has no number.
     */
    public static function foot(?string $number): ?string
    {
        return $number === null ? null : (string) preg_replace_callback('/[^A-Za-z0-9-]/u',
            fn (array $char) => sprintf('\\%06X', mb_ord($char[0])), "\u{2066}{$number}\u{2069}");
    }
}
