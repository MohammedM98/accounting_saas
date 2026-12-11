<?php

namespace App\Modules\Accounting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * books:check (rules section 5, docs/tests.md section 6): runs each invariant query of
 * ../Invariants (one SQL file each, named by its number) over every company, or the one of
 * --tenant, and prints each row it returns as "tenant <id> invariant <n>: <column>=<value>, …".
 * Exit code 0 when every query is empty, 1 otherwise. Query 9 counts the numbers of the tables of
 * config/numbered_documents.php; queries 3 and 7 add to their journal part the document parts that
 * config/invariant_parts.php lists for their file. It only reads, across companies, on purpose (R-08 allow-list).
 */
final class BooksCheck extends Command
{
    protected $signature = 'books:check {--tenant= : check one company only}';

    protected $description = 'Checks the accounting invariants of every company (rules section 5)';

    public function handle(): int
    {
        $tenant = $this->option('tenant');
        // A typo must never check nothing and answer clean.
        if ($tenant !== null && ! ctype_digit((string) $tenant)) {
            $this->error('--tenant takes a company id.');

            return self::INVALID;
        }
        $found = 0;
        foreach (glob(dirname(__DIR__).'/Invariants/*.sql') ?: [] as $file) {
            $invariant = (int) basename($file);
            // The rollup's grand total of query 2 has no company; its companies' own rows are reported.
            $sql = 'SELECT * FROM ('.$this->query($file).') x WHERE x.tenant_id IS NOT NULL'
                .($tenant === null ? '' : ' AND x.tenant_id = ?');
            $rows = DB::select($sql, $tenant === null ? [] : [(int) $tenant]);
            // Query 10 returns an entry once per broken line; it is printed once.
            $lines = array_unique(array_map(fn (object $row) => $this->describe($invariant, (array) $row), $rows));
            foreach ($lines as $line) {
                $this->line($line);
            }
            $found += count($lines);
        }

        return $found === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function query(string $file): string
    {
        /** @var list<string> $tables */
        $tables = config('numbered_documents');
        $numbered = implode("\n  UNION ALL ", array_map(
            fn (string $table) => "SELECT tenant_id, number FROM {$table} WHERE number IS NOT NULL", $tables));
        /** @var list<string> $names */
        $names = config('invariant_parts.'.basename($file, '.sql'), []);
        $parts = implode('', array_map(fn (string $part) => "\n  UNION ALL "
            .rtrim((string) file_get_contents(dirname($file)."/parts/{$part}.sql"), ";\n "), $names));
        // Query 9 holds {numbered}, queries 3 and 7 {parts}, each once, outside its comments.

        return rtrim(str_replace(['{numbered}', '{parts}'], [$numbered, $parts], (string) file_get_contents($file)), ";\n ");
    }

    /** @param array<string, mixed> $row */
    private function describe(int $invariant, array $row): string
    {
        return "tenant {$row['tenant_id']} invariant {$invariant}: ".implode(', ', array_map(
            fn (string $column, mixed $value) => $column.'='.($value ?? 'NULL'), array_keys($row), array_values($row)));
    }
}
