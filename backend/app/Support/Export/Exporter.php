<?php

namespace App\Support\Export;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Services\LogoService;
use App\Support\TenantContext;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The file answers of the program (screens S1, point 2: an export answers a file, not JSON;
 * docs/packages/PK-04.md section 1, decisions 80 and 84).
 *
 * Excel through openspout, written whole to a temporary folder, then answered as a stream, right to
 * left, every cell a StringCell: openspout would read a
 * string that starts with = as a formula, and an amount stays the text of its four decimals, never a
 * float. A PDF is a Blade view that extends print/layout, written to a temporary folder and printed by
 * headless Chromium called directly, the folder deleted whether the print succeeds or not. The page
 * allows no script and no outside load (its Content-Security-Policy, the guard that counts), and
 * Chromium is kept off the network as well: every host name resolves to nothing and every other
 * request goes to a dead proxy, loopback included. The fonts and the company's logo are embedded.
 */
final class Exporter
{
    /** The Excel file's content type. */
    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** The embedded fonts: IBM Plex Sans Arabic, the screens' font, Arabic and Latin, regular and semibold (OFL, resources/fonts/OFL.txt). */
    private const FONTS = [
        ['file' => 'ibm-plex-sans-arabic-arabic-400-normal.woff2', 'weight' => 400, 'range' => 'U+0600-06FF, U+0750-077F, U+08A0-08FF, U+200C-200F, U+FB50-FDFF, U+FE70-FEFF'],
        ['file' => 'ibm-plex-sans-arabic-arabic-600-normal.woff2', 'weight' => 600, 'range' => 'U+0600-06FF, U+0750-077F, U+08A0-08FF, U+200C-200F, U+FB50-FDFF, U+FE70-FEFF'],
        ['file' => 'ibm-plex-sans-arabic-latin-400-normal.woff2', 'weight' => 400, 'range' => 'U+0000-00FF, U+2000-206F, U+20AC, U+2212'],
        ['file' => 'ibm-plex-sans-arabic-latin-600-normal.woff2', 'weight' => 600, 'range' => 'U+0000-00FF, U+2000-206F, U+20AC, U+2212'],
    ];

    public function __construct(private readonly TenantContext $context, private readonly LogoService $logo) {}

    /**
     * An Excel file "$name <the company's date, UTC without a company>.xlsx" with one sheet: $headers, then $rows, every
     * cell the text of its value.
     *
     * @param  list<string>  $headers
     * @param  iterable<array<int, string|null>>  $rows
     */
    public function xlsx(string $name, array $headers, iterable $rows): StreamedResponse
    {
        // Written whole before the answer, in a folder of its own that also holds openspout's working
        // files: a failure midway is an error answer and leaves no partial file (AUDIT-FX-02).
        $folder = self::folder();
        try {
            $writer = new Writer(new Options(tempFolder: $folder));
            $writer->openToFile("{$folder}/file.xlsx");
            $writer->getCurrentSheet()->setSheetView(new SheetView(rightToLeft: true, freezeRow: 2));
            $writer->addRow(self::row($headers, (new Style)->withFontBold(true)));
            foreach ($rows as $cells) {
                $writer->addRow(self::row($cells));
            }
            $writer->close();
            $xlsx = (string) file_get_contents("{$folder}/file.xlsx");
        } finally {
            File::deleteDirectory($folder);
        }

        return new StreamedResponse(function () use ($xlsx): void {
            echo $xlsx;
        }, 200, $this->download($name, 'xlsx', self::XLSX));
    }

    /**
     * A PDF file "$name <the company's date>.pdf" printed from the Blade view $view, which extends
     * print.layout. $data holds the page's title and the view's own data; the frame adds the company,
     * the logo, the fonts and the date of printing, and its values win over the caller's.
     *
     * @param  array<string, mixed>  $data
     */
    public function pdf(string $view, array $data, string $name): Response
    {
        $views = view();
        if (! $views->exists($view)) {
            throw new InvalidArgumentException("No view {$view} to print.");
        }
        $html = $views->make($view, $this->frame() + $data)->render(); // the frame's values win over the caller's
        $folder = self::folder();
        try {
            File::put("{$folder}/page.html", $html);
            // Chromium leads a process group of its own (setsid), killed whole once the print ends, so a
            // print stopped at the time limit leaves none of its helper processes behind (AUDIT-FX-02).
            $process = Process::timeout((int) config('export.timeout'))
                ->env(['HOME' => $folder, 'XDG_CONFIG_HOME' => $folder, 'XDG_CACHE_HOME' => $folder])
                ->start(['setsid', ...$this->chromium($folder)]);
            $leader = $process->id(); // read now: a stopped process has no id
            try {
                $result = $process->wait();
            } finally {
                self::killGroup($leader);
            }
            $pdf = is_file("{$folder}/page.pdf") ? (string) file_get_contents("{$folder}/page.pdf") : '';
            if (! $result->successful() || ! str_starts_with($pdf, '%PDF-')) {
                throw new RuntimeException("Chromium could not print the PDF (exit {$result->exitCode()}): ".Str::limit($result->errorOutput(), 2000));
            }
        } finally {
            File::deleteDirectory($folder);
        }

        return new Response($pdf, 200, $this->download($name, 'pdf', 'application/pdf'));
    }

    /** A fresh temporary folder only this process can read. */
    private static function folder(): string
    {
        $folder = sys_get_temp_dir().'/export-'.Str::random(40);
        File::makeDirectory($folder, 0700);

        return $folder;
    }

    /** Kills what is left of the process group $leader leads; none left is fine. */
    private static function killGroup(?int $leader): void
    {
        if ($leader !== null && $leader > 1) {
            posix_kill(-$leader, 9); // SIGKILL; ESRCH when the group is already gone
        }
    }

    /**
     * The command that prints $folder/page.html to $folder/page.pdf: no header or footer of Chromium's
     * own (its date and the file:// path), a fresh profile in the folder, no network.
     *
     * @return list<string>
     */
    private function chromium(string $folder): array
    {
        return [
            (string) config('export.chromium'),
            '--headless',
            ...(config('export.no_sandbox') ? ['--no-sandbox'] : []),
            '--disable-gpu',
            '--disable-dev-shm-usage',
            '--disable-extensions',
            '--disable-background-networking',
            '--disable-component-update',
            '--disable-default-apps',
            '--disable-sync',
            '--no-first-run',
            '--no-default-browser-check',
            "--user-data-dir={$folder}/profile",
            '--host-resolver-rules=MAP * ~NOTFOUND',
            '--proxy-server=http://127.0.0.1:9',
            '--proxy-bypass-list=<-loopback>',
            '--no-pdf-header-footer',
            "--print-to-pdf={$folder}/page.pdf",
            "file://{$folder}/page.html",
        ];
    }

    /**
     * What print.layout shows around every page: the company's name and logo, the fonts and the date.
     *
     * @return array{company: string, logo: ?string, fonts: list<array{data: string, weight: int, range: string}>, printedAt: string}
     */
    private function frame(): array
    {
        $logo = $this->logo->file();
        $company = $this->company();

        return [
            'company' => $company->name,
            'logo' => $logo === null ? null : "data:{$logo['type']};base64,".base64_encode($logo['content']),
            'fonts' => array_map(fn (array $font) => ['data' => base64_encode((string) file_get_contents(resource_path("fonts/{$font['file']}"))),
                'weight' => $font['weight'], 'range' => $font['range']], self::FONTS),
            'printedAt' => now($company->timezone)->format('d/m/Y'), // the company's own day
        ];
    }

    /** The company whose file this is: its name, and its time zone, which dates the file and the page. Only with a company set. */
    private function company(): Tenant
    {
        return Tenant::query()->findOrFail($this->context->id(), ['name', 'timezone']);
    }

    /**
     * The headers of a download: an attachment named "$name <the company's date, UTC without a company>.$extension" (an ASCII
     * name for old clients), never kept by a cache. $name may hold what a user typed, a year's name or an account's code:
     * a slash, which no file name holds, becomes a hyphen there and nowhere else.
     *
     * @return array<string, string>
     */
    private function download(string $name, string $extension, string $type): array
    {
        // A platform file has no company: it is dated in UTC, the platform's time (decision 110).
        $file = strtr($name, '/\\', '--').' '.now($this->context->has() ? $this->company()->timezone : 'UTC')->format('Y-m-d').".{$extension}";
        $fallback = Str::ascii($file);

        return ['Content-Type' => $type, 'Cache-Control' => 'no-store, private',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $file, preg_replace('/[^A-Za-z0-9._-]+/', '-', $fallback) ?: 'export')];
    }

    /**
     * Each value as text. U+FFFE and U+FFFF become U+FFFD: XML refuses them, openspout does not escape them, and one
     * in a name would leave a file no program opens.
     *
     * @param  array<int, string|null>  $values
     */
    private static function row(array $values, ?Style $style = null): Row
    {
        return new Row(array_values(array_map(fn (?string $value) => new StringCell(
            str_replace(["\u{FFFE}", "\u{FFFF}"], "\u{FFFD}", (string) $value), $style), $values)));
    }
}
