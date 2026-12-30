<?php

namespace Tests\Unit\Support\PrintText;

use App\Support\Export\PrintText;

/*
| BE-FX-12: a document's number in the printed texts, as DocText draws it on the screens (UI-FX-11): one piece that never
| breaks over two lines, the rest of the text escaped as Blade escapes it.
*/

it('keeps each document number of a text whole and escapes the rest', function () {
    $whole = fn (?string $text) => PrintText::whole($text)->toHtml();
    $number = fn (string $number) => "<bdi class=\"number\">{$number}</bdi>";

    expect($whole('فاتورة مبيعات SI-2026-00001'))->toBe('فاتورة مبيعات '.$number('SI-2026-00001'))
        ->and($whole('عكس القيد JV-2026-00001، JV-2026-123456.'))->toBe('عكس القيد '.$number('JV-2026-00001').'، '.$number('JV-2026-123456').'.')
        // The series is the fiscal year's name, whatever the company called it (up to 20 characters).
        ->and($whole('سند PV-2026/2027-00012 و RV-سنة 2026-00003'))->toBe('سند '.$number('PV-2026/2027-00012').' و '.$number('RV-سنة 2026-00003'))
        ->and($whole('SI-<b>"&-00001 <i>'))->toBe($number('SI-&lt;b&gt;&quot;&amp;-00001').' &lt;i&gt;')
        ->and($whole('تحصيل INV-778 بتاريخ 2026-03-05، هاتف 02-2951234'))->toBe('تحصيل INV-778 بتاريخ 2026-03-05، هاتف 02-2951234')
        // An outside reference and the number after it are two things: one box would print them in the wrong order.
        ->and($whole('تحصيل PV-12 هاتف 02-2951234'))->toBe('تحصيل PV-12 هاتف 02-2951234')
        ->and($whole('سند PV-12 عن SI-2026-00001'))->toBe('سند PV-12 عن '.$number('SI-2026-00001'))
        // Past 20 characters it may break where it does not fit, never pushing the amounts beside it off the page.
        ->and($whole('SI-السنة المالية 2026-00001'))->toBe('<bdi class="number long-number">SI-السنة المالية 2026-00001</bdi>')
        ->and($whole(null))->toBe('');
});
