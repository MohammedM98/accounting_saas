<?php

namespace Tests\Support;

/**
 * Reads back the text of a PDF that headless Chromium printed, so the export tests need no PDF tool
 * on the machine (docs/packages/PK-04.md, PK-04-P3-04). Chromium writes each glyph of a right-to-left
 * run inside a ReversedChars block, in the order it is drawn (left to right), and gives a shaped glyph
 * its letters as ActualText; every other glyph is read through its font's ToUnicode map. Reversing
 * each such block glyph by glyph gives the Arabic text in the order it is read. A line that mixes
 * runs keeps its runs in drawing order, so a test looks for a whole run (a name), not a whole line.
 */
final class PdfText
{
    /** The text of every page, one page after another, a line break after each text object. */
    public static function of(string $pdf): string
    {
        $objects = self::objects($pdf);
        $pages = [];
        foreach ($objects as [$dict]) {
            if (preg_match('/\/Type \/Page\b/', $dict) === 1 && preg_match('/\/Contents (\d+) 0 R/', $dict, $contents) === 1) {
                $pages[] = self::pageText((string) ($objects[(int) $contents[1]][1] ?? ''), self::fonts($dict, $objects));
            }
        }

        return implode("\n", $pages);
    }

    /** The PDF's bytes followed by every stream inflated: what a reader of the file could find in it. */
    public static function raw(string $pdf): string
    {
        return $pdf.implode("\n", array_filter(array_column(self::objects($pdf), 1)));
    }

    /**
     * Each object's dictionary and its stream, inflated when it is compressed.
     *
     * @return array<int, array{0: string, 1: ?string}>
     */
    private static function objects(string $pdf): array
    {
        preg_match_all('/(\d+) 0 obj(.*?)endobj/s', $pdf, $matches, PREG_SET_ORDER);
        $objects = [];
        foreach ($matches as [, $number, $body]) {
            $stream = null;
            if (preg_match('/^(.*?)stream\r?\n(.*)\r?\nendstream/s', $body, $parts) === 1) {
                $body = $parts[1];
                $stream = str_contains($parts[1], '/FlateDecode') ? (string) @gzuncompress($parts[2]) : $parts[2];
            }
            $objects[(int) $number] = [$body, $stream];
        }

        return $objects;
    }

    /**
     * The page's fonts by resource name: the hex digits of one glyph code and its ToUnicode map.
     *
     * @param  array<int, array{0: string, 1: ?string}>  $objects
     * @return array<string, array{0: int, 1: array<int, string>}>
     */
    private static function fonts(string $page, array $objects): array
    {
        preg_match('/\/Font <<(.*?)>>/s', $page, $dict);
        preg_match_all('/\/(\w+) (\d+) 0 R/', $dict[1] ?? '', $refs, PREG_SET_ORDER);
        $fonts = [];
        foreach ($refs as [, $name, $ref]) {
            $font = $objects[(int) $ref][0] ?? '';
            $cmap = preg_match('/\/ToUnicode (\d+) 0 R/', $font, $to) === 1 ? (string) ($objects[(int) $to[1]][1] ?? '') : '';
            $fonts[$name] = [preg_match('/\/Subtype \/Type0/', $font) === 1 ? 4 : 2, self::toUnicode($cmap)];
        }

        return $fonts;
    }

    /** @return array<int, string> */
    private static function toUnicode(string $cmap): array
    {
        $map = [];
        preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $chars);
        foreach ($chars[1] as $block) {
            preg_match_all('/<(\w+)>\s*<(\w+)>/', $block, $pairs, PREG_SET_ORDER);
            foreach ($pairs as [, $code, $text]) {
                $map[(int) hexdec($code)] = self::utf16($text);
            }
        }
        preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $ranges);
        foreach ($ranges[1] as $block) {
            preg_match_all('/<(\w+)>\s*<(\w+)>\s*<(\w+)>/', $block, $triples, PREG_SET_ORDER);
            foreach ($triples as [, $low, $high, $first]) {
                for ($code = (int) hexdec($low); $code <= (int) hexdec($high); $code++) {
                    $map[$code] = self::utf16(str_pad(dechex((int) hexdec($first) + $code - (int) hexdec($low)), strlen($first), '0', STR_PAD_LEFT));
                }
            }
        }

        return $map;
    }

    /** @param  array<string, array{0: int, 1: array<int, string>}>  $fonts */
    private static function pageText(string $content, array $fonts): string
    {
        $font = [4, []];
        // Marked-content blocks: [kind, the texts written inside, the ActualText of a span].
        $stack = [['plain', [], '']];
        preg_match_all('/\/(\w+) [\d.]+ Tf|<([0-9A-Fa-f]*)> Tj|\/ReversedChars BMC|\/Span<<\/ActualText <([0-9A-Fa-f]*)> >> ?BDC|\/\w+ (?:<<.*?>> ?)?BDC|\/\w+ BMC|\bEMC\b|\bET\b/s',
            $content, $operators, PREG_SET_ORDER);
        foreach ($operators as $op) {
            $token = $op[0];
            $top = count($stack) - 1;
            if (str_ends_with($token, ' Tf')) {
                $font = $fonts[$op[1]] ?? [4, []];
            } elseif (str_ends_with($token, ' Tj')) {
                foreach (str_split($op[2], $font[0]) as $code) {
                    $stack[$top][1][] = $font[1][(int) hexdec($code)] ?? '';
                }
            } elseif ($token === '/ReversedChars BMC') {
                $stack[] = ['reversed', [], ''];
            } elseif (str_contains($token, '/ActualText')) {
                $stack[] = ['span', [], self::utf16(substr($op[3], 4))];
            } elseif (str_ends_with($token, 'BDC') || str_ends_with($token, 'BMC')) {
                $stack[] = ['plain', [], ''];
            } elseif ($token === 'EMC' && $top > 0) {
                [$kind, $texts, $actual] = array_pop($stack);
                $stack[$top - 1][1][] = match ($kind) {
                    'span' => $actual,
                    'reversed' => implode('', array_reverse($texts)),
                    default => implode('', $texts),
                };
            } elseif ($token === 'ET') {
                $stack[$top][1][] = "\n";
            }
        }

        return implode('', $stack[0][1]);
    }

    private static function utf16(string $hex): string
    {
        return (string) mb_convert_encoding((string) hex2bin($hex), 'UTF-8', 'UTF-16BE');
    }
}
