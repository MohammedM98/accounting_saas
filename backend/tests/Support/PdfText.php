<?php

namespace Tests\Support;

/**
 * Reads back the text of a PDF that headless Chromium printed, so the export tests need no PDF tool
 * on the machine (docs/packages/PK-04.md, PK-04-P3-04). Chromium writes each glyph of a right-to-left
 * run inside a ReversedChars block, in the order it is drawn (left to right), and gives a shaped glyph
 * its letters as ActualText; every other glyph is read through its font's ToUnicode map. Reversing
 * each such block glyph by glyph gives the Arabic text in the order it is read. Chromium draws each
 * word and space as its own text object, so the objects of one baseline are put back in order from
 * the right, as the page is read.
 */
final class PdfText
{
    /** The text of every page, one page after another, one line of text a line. */
    public static function of(string $pdf): string
    {
        return implode("\n", self::pages($pdf));
    }

    /**
     * The text of each page, in the file's order.
     *
     * @return list<string>
     */
    public static function pages(string $pdf): array
    {
        $objects = self::objects($pdf);
        $pages = [];
        foreach ($objects as [$dict]) {
            if (preg_match('/\/Type \/Page\b/', $dict) === 1 && preg_match('/\/Contents (\d+) 0 R/', $dict, $contents) === 1) {
                $pages[] = self::pageText((string) ($objects[(int) $contents[1]][1] ?? ''), self::fonts($dict, $objects));
            }
        }

        return $pages;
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

    /**
     * The page's text: each text object is a run at its position; the runs of one baseline make a
     * line, read from the right (the pages are right to left), and the lines from the top.
     *
     * @param  array<string, array{0: int, 1: array<int, string>}>  $fonts
     */
    private static function pageText(string $content, array $fonts): string
    {
        $font = [4, []];
        $at = [0.0, 0.0];
        $start = null; // where the text object draws its first glyph
        $runs = [];
        // The marked-content blocks open inside a text object, the outermost first: each block's kind,
        // the texts written inside it, and a span's ActualText.
        $stack = [self::block('plain')];
        preg_match_all('/\/(\w+) [\d.]+ Tf|<([0-9A-Fa-f]*)> Tj|(-?[\d.]+) (-?[\d.]+) (?:Tm|Td)|\/ReversedChars BMC|\/Span<<\/ActualText <([0-9A-Fa-f]*)> >> ?BDC|\/\w+ (?:<<.*?>> ?)?BDC|\/\w+ BMC|\bEMC\b|\bET\b/s',
            $content, $operators, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($operators as $op) {
            $token = (string) $op[0];
            if (str_ends_with($token, ' Tf')) {
                $font = $fonts[(string) $op[1]] ?? [4, []];
            } elseif (str_ends_with($token, ' Tm')) {
                $at = [(float) $op[3], (float) $op[4]];
            } elseif (str_ends_with($token, ' Td')) { // a move of the start of the line
                $at[0] += (float) $op[3]; // its rise lifts a mark above the letters, not the line
            } elseif (str_ends_with($token, ' Tj')) {
                $start ??= $at;
                foreach (str_split((string) $op[2], max(1, $font[0])) as $code) {
                    self::write($stack, $font[1][(int) hexdec($code)] ?? '');
                }
            } elseif ($token === 'EMC' || $token === 'ET') {
                // EMC closes the innermost block; ET closes every block its text object left open.
                while (count($stack) > 1) {
                    self::write($stack, self::close(array_pop($stack)));
                    if ($token === 'EMC') {
                        break;
                    }
                }
                if ($token === 'ET') {
                    $start ??= $at;
                    $runs[] = ['x' => $start[0], 'y' => round($start[1]), 'text' => self::close($stack[0])];
                    $stack = [self::block('plain')];
                    $start = null;
                }
            } else {
                $stack[] = self::block(match (true) {
                    $token === '/ReversedChars BMC' => 'reversed',
                    $op[5] !== null => 'span',
                    default => 'plain',
                }, $op[5] === null ? '' : self::utf16(substr($op[5], 4)));
            }
        }

        $lines = [];
        foreach ($runs as $run) {
            $lines[(string) $run['y']][] = $run;
        }
        ksort($lines, SORT_NUMERIC);

        return implode("\n", array_map(function (array $line) {
            usort($line, fn (array $a, array $b) => $b['x'] <=> $a['x']);

            return implode('', array_column($line, 'text'));
        }, $lines));
    }

    /**
     * Adds $text to the innermost open block.
     *
     * @param  list<array{kind: string, texts: list<string>, actual: string}>  $stack
     */
    private static function write(array &$stack, string $text): void
    {
        $block = array_pop($stack) ?? self::block('plain');
        $block['texts'][] = $text;
        $stack[] = $block;
    }

    /** @return array{kind: string, texts: list<string>, actual: string} */
    private static function block(string $kind, string $actual = ''): array
    {
        return ['kind' => $kind, 'texts' => [], 'actual' => $actual];
    }

    /**
     * The text of a closed block: a span's ActualText, a reversed run read backwards, else its texts.
     *
     * @param  array{kind: string, texts: list<string>, actual: string}  $block
     */
    private static function close(array $block): string
    {
        return match ($block['kind']) {
            'span' => $block['actual'],
            'reversed' => implode('', array_reverse($block['texts'])),
            default => implode('', $block['texts']),
        };
    }

    private static function utf16(string $hex): string
    {
        return (string) mb_convert_encoding((string) hex2bin($hex), 'UTF-8', 'UTF-16BE');
    }
}
