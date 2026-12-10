<?php

use Illuminate\Database\Eloquent\Model;
use Tests\Arch\Scan;

/*
| The platform owner never reads a company's books (screens S5 section 1.2, PK-10 section 1): no class
| under app/Modules/Platform names a class of the Accounting, Trade or Reports modules, and no string
| there names one of their tables (in SQL or as a table()). The tables are read from those modules'
| models, so a package that adds a model of the books adds its table here.
*/

/** @return list<string> the tables of the models of the books' modules */
function booksTables(): array
{
    $tables = [];
    foreach (['Accounting', 'Trade', 'Reports'] as $module) {
        foreach (glob(Scan::backend()."/app/Modules/{$module}/Models/*.php") ?: [] as $file) {
            $class = "App\\Modules\\{$module}\\Models\\".basename($file, '.php');
            if (is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $tables[] = (new $class)->getTable();
            }
        }
    }

    return array_values(array_unique($tables));
}

/**
 * "path:line  what" for each name of a books class and each string naming a books table under $root.
 *
 * @param  list<string>  $tables
 * @return list<string>
 */
function platformLeaks(string $root, array $tables): array
{
    $found = [];
    $words = '/\b('.implode('|', array_map(fn (string $t) => preg_quote($t, '/'), $tables)).')\b/';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! str_ends_with((string) $file, '.php')) {
            continue;
        }
        $path = ltrim(substr((string) $file, strlen(Scan::backend())), '/');
        foreach (PhpToken::tokenize((string) file_get_contents((string) $file)) as $token) {
            if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && preg_match('/^\\\\?App\\\\Modules\\\\(Accounting|Trade|Reports)\\\\/', $token->text, $m) === 1) {
                $found[] = "{$path}:{$token->line}  {$m[1]}";
            }
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                // A class named in a string (the container, a morph map) reaches the books too.
                if (preg_match('/App\\\\{1,2}Modules\\\\{1,2}(Accounting|Trade|Reports)\\\\/', $token->text, $m) === 1) {
                    $found[] = "{$path}:{$token->line}  {$m[1]}";
                }
                preg_match_all($words, $token->text, $m);
                foreach ($m[1] as $table) {
                    $found[] = "{$path}:{$token->line}  table {$table}";
                }
            }
        }
    }
    sort($found, SORT_NATURAL);

    return $found;
}

it('the platform module imports nothing of Accounting or Trade', function () {
    $tables = booksTables();
    $fixture = 'tests/Arch/fixtures/platform/Modules/Platform/Queries/Leaky.php';

    expect($tables)->toContain('accounts', 'journal_entries', 'journal_lines', 'currencies', 'periods')
        ->and(platformLeaks(Scan::fixture('platform'), $tables))->toBe([
            "{$fixture}:5  Accounting",
            "{$fixture}:7  Trade",
            "{$fixture}:17  table journal_lines",
            "{$fixture}:19  Reports",
            "{$fixture}:21  table accounts",
        ])
        ->and(platformLeaks(Scan::backend().'/app/Modules/Platform', $tables))->toBe([]);
});
