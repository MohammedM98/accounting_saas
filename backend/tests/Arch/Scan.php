<?php

namespace Tests\Arch;

use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The static scans of the architecture tests (docs/tests.md section 5). Each scan reads the
 * PHP tokens of every file under a folder, so comments never count, and returns one line per
 * finding: "path:line  what", the path relative to backend/. The lines of allow-list.php are
 * dropped. A scan is run on its fixture folder first and must find something there.
 */
final class Scan
{
    /** Write methods of an Eloquent model or its query builder (R-10). */
    private const WRITES = [
        'create', 'createQuietly', 'forceCreate', 'forceCreateQuietly', 'make', 'insert', 'insertOrIgnore',
        'insertGetId', 'insertUsing', 'update', 'updateOrCreate', 'updateOrInsert', 'updateQuietly', 'upsert',
        'firstOrCreate', 'createOrFirst', 'save', 'saveQuietly', 'push', 'increment', 'decrement',
        'delete', 'deleteQuietly', 'forceDelete', 'destroy', 'truncate', 'restore', 'touch',
    ];

    /** The arithmetic operators of R-09 and conventions C3: + - * / and their short forms. */
    private const ARITHMETIC = ['+', '-', '*', '/', T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_INC, T_DEC];

    public const TENANT_TRAIT = 'App\\Support\\BelongsToTenant';

    /**
     * The Models namespace of every module folder under $modules, read from the disk, so a new
     * module is checked without editing the test.
     *
     * @return list<string>
     */
    public static function modelNamespaces(string $modules, string $namespace): array
    {
        return array_map(
            fn (string $folder): string => $namespace.'\\'.basename(dirname($folder)).'\\Models',
            glob($modules.'/*/Models', GLOB_ONLYDIR) ?: [],
        );
    }

    public static function backend(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function fixture(string $name): string
    {
        return __DIR__.'/fixtures/'.$name;
    }

    /**
     * R-08: withoutGlobalScope, withoutGlobalScopes and DB::table( anywhere under $root.
     *
     * @return list<string>
     */
    public static function tenancy(string $root): array
    {
        return self::scan($root, function (array $t, int $i): ?string {
            if (self::isName($t[$i], ['withoutGlobalScope', 'withoutGlobalScopes'])) {
                return $t[$i]->text;
            }

            return self::isStaticCall($t, $i, 'DB', ['table']) ? 'DB::table(' : null;
        });
    }

    /**
     * R-09: no float type, float cast, floatval, round, number_format or arithmetic on an
     * amount-named operand under $modules; no ->float( or ->double( under $migrations.
     *
     * @return list<string>
     */
    public static function money(string $modules, string $migrations): array
    {
        $code = self::scan($modules, function (array $t, int $i): ?string {
            $token = $t[$i];
            if ($token->is(T_DOUBLE_CAST)) {
                return '(float)';
            }
            if (self::isName($token, ['float']) && ! self::isCall($t, $i)) {
                return 'float type';
            }
            if (self::isFunctionCall($t, $i, ['floatval', 'doubleval', 'round', 'number_format'])) {
                return self::last($token->text).'(';
            }
            if ($token->is(self::ARITHMETIC)) {
                foreach ([...self::operandBefore($t, $i), ...self::operandAfter($t, $i)] as $name) {
                    if (self::isAmountName($name)) {
                        return "arithmetic {$token->text} on {$name}";
                    }
                }
            }

            return null;
        });

        $schema = self::scan($migrations, function (array $t, int $i): ?string {
            return self::isMethodCall($t, $i, ['float', 'double']) ? "->{$t[$i]->text}(" : null;
        });

        return [...$code, ...$schema];
    }

    /**
     * R-10: outside Modules/Accounting/Services/PostingService.php, no write on JournalEntry or
     * JournalLine and no journal table name in DB::table( or in an insert, update or delete string.
     *
     * @return list<string>
     */
    public static function postingGateway(string $root): array
    {
        return self::scan($root, function (array $t, int $i, string $path) use ($root): ?string {
            if (self::relative($path, $root) === 'Modules/Accounting/Services/PostingService.php') {
                return null;
            }
            $token = $t[$i];
            if (self::isName($token, ['JournalEntry', 'JournalLine'])) {
                $model = self::last($token->text);
                if (($t[$i - 1] ?? null)?->is(T_NEW)) {
                    return "new {$model}";
                }
                if (($t[$i + 1] ?? null)?->is(T_DOUBLE_COLON) && ($write = self::writeInStatement($t, $i + 1)) !== null) {
                    return "{$model}::…{$write}(";
                }
            }
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])
                && preg_match('/journal_(entries|lines)/i', $token->text, $table) === 1) {
                if (($t[$i - 1] ?? null)?->text === '(' && self::isName($t[$i - 2] ?? null, ['table'])) {
                    return "table('{$table[0]}')";
                }
                if (preg_match('/\b(insert|update|delete|replace|truncate|alter|drop)\b/i', $token->text, $verb) === 1) {
                    return strtolower($verb[1])." on {$table[0]}";
                }
            }

            return null;
        });
    }

    /**
     * Conventions C3: a controller does not query and does not calculate.
     *
     * @return list<string>
     */
    public static function controllers(string $modules): array
    {
        $found = [];
        foreach (glob($modules.'/*/Http/Controllers', GLOB_ONLYDIR) ?: [] as $folder) {
            $found = [...$found, ...self::scan($folder, function (array $t, int $i): ?string {
                $token = $t[$i];
                if (self::isName($token, ['DB', 'Money']) && ($t[$i + 1] ?? null)?->is(T_DOUBLE_COLON)) {
                    return self::last($token->text).'::';
                }
                if ($token->is(T_STRING) && ($t[$i + 1] ?? null)?->text === '(') {
                    $before = $t[$i - 1] ?? null;
                    $name = $token->text;
                    if ($before?->is(T_DOUBLE_COLON) && preg_match('/^(query|all|where\w*|find\w*)$/i', $name) === 1) {
                        return "::{$name}(";
                    }
                    if ($before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                        && preg_match('/^(where\w*|get|first|sum|count|avg|min|max|pluck|paginate)$/i', $name) === 1) {
                        return "->{$name}(";
                    }
                    if (! $before?->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION])
                        && preg_match('/^bc(add|sub|mul|div|mod|pow|powmod|sqrt|comp|round|floor|ceil)$/i', $name) === 1) {
                        return "{$name}(";
                    }
                }

                return $token->is(self::ARITHMETIC) ? "arithmetic {$token->text}" : null;
            })];
        }
        sort($found, SORT_NATURAL);

        return $found;
    }

    /**
     * Runs $check on every significant token of every PHP file under $root.
     *
     * @param  callable(list<PhpToken>, int, string): ?string  $check
     * @return list<string>
     */
    private static function scan(string $root, callable $check): array
    {
        if (! is_dir($root)) {
            return [];
        }
        /** @var array<string, array<string, string>> $allowed */
        $allowed = require __DIR__.'/allow-list.php';
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $path = (string) $file;
            if (! str_ends_with($path, '.php')) {
                continue;
            }
            $tokens = array_values(array_filter(
                PhpToken::tokenize((string) file_get_contents($path)),
                fn (PhpToken $token): bool => ! $token->isIgnorable(),
            ));
            $relative = self::relative($path, self::backend());
            foreach (array_keys($tokens) as $i) {
                $what = $check($tokens, $i, $path);
                if ($what !== null && ! isset($allowed[$relative][$what])) {
                    $found[] = "{$relative}:{$tokens[$i]->line}  {$what}";
                }
            }
        }
        sort($found, SORT_NATURAL);

        return $found;
    }

    private static function relative(string $path, string $root): string
    {
        return ltrim(substr($path, strlen($root)), '/');
    }

    private static function last(string $name): string
    {
        $parts = explode('\\', $name);

        return end($parts);
    }

    /** @param list<string> $names */
    private static function isName(?PhpToken $token, array $names): bool
    {
        return $token !== null
            && $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
            && in_array(strtolower(self::last($token->text)), array_map(strtolower(...), $names), true);
    }

    /** @param list<PhpToken> $t */
    private static function isCall(array $t, int $i): bool
    {
        return ($t[$i + 1] ?? null)?->text === '(';
    }

    /**
     * A call of a global function: not a method, not a declaration, not namespaced.
     *
     * @param  list<PhpToken>  $t
     * @param  list<string>  $names
     */
    private static function isFunctionCall(array $t, int $i, array $names): bool
    {
        $token = $t[$i];
        $global = $token->is(T_STRING) || ($token->is(T_NAME_FULLY_QUALIFIED) && substr_count($token->text, '\\') === 1);

        return $global && self::isName($token, $names) && self::isCall($t, $i)
            && ! ($t[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW]);
    }

    /**
     * @param  list<PhpToken>  $t
     * @param  list<string>  $names
     */
    private static function isMethodCall(array $t, int $i, array $names): bool
    {
        return self::isName($t[$i], $names) && self::isCall($t, $i)
            && ($t[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]);
    }

    /**
     * @param  list<PhpToken>  $t
     * @param  list<string>  $methods
     */
    private static function isStaticCall(array $t, int $i, string $class, array $methods): bool
    {
        return self::isName($t[$i], [$class]) && ($t[$i + 1] ?? null)?->is(T_DOUBLE_COLON)
            && self::isName($t[$i + 2] ?? null, $methods) && self::isCall($t, $i + 2);
    }

    /**
     * The first write method called after $i in the same statement, closures in it included.
     *
     * @param  list<PhpToken>  $t
     */
    private static function writeInStatement(array $t, int $i): ?string
    {
        $depth = 0;
        for ($j = $i; isset($t[$j]); $j++) {
            $text = $t[$j]->text;
            $depth += match ($text) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            if ($depth < 0 || ($depth === 0 && $text === ';')) {
                return null;
            }
            if (self::isName($t[$j], self::WRITES) && self::isCall($t, $j)
                && $t[$j - 1]->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                return $t[$j]->text;
            }
        }

        return null;
    }

    /**
     * Names of the operand that ends just before $i: `$total`, `$line->amount`, `$row['debit']`,
     * `$this->balance()`. Arguments inside parentheses are skipped.
     *
     * @param  list<PhpToken>  $t
     * @return list<string>
     */
    private static function operandBefore(array $t, int $i): array
    {
        $names = [];
        for ($j = $i - 1; $j >= 0; $j--) {
            $token = $t[$j];
            if ($token->text === ')' || $token->text === ']') {
                [$j, $inner] = self::matching($t, $j, -1);
                $names = [...$names, ...$inner];
            } elseif (self::isOperandPart($token)) {
                $names[] = self::nameOf($token);
            } else {
                break;
            }
        }

        return $names;
    }

    /**
     * @param  list<PhpToken>  $t
     * @return list<string>
     */
    private static function operandAfter(array $t, int $i): array
    {
        $names = [];
        for ($j = $i + 1; isset($t[$j]); $j++) {
            $token = $t[$j];
            if (($token->text === '(' && $j > $i + 1) || $token->text === '[') {
                [$j, $inner] = self::matching($t, $j, 1);
                $names = [...$names, ...$inner];
            } elseif (self::isOperandPart($token)) {
                $names[] = self::nameOf($token);
            } else {
                break;
            }
        }

        return $names;
    }

    /**
     * Walks from a bracket to its partner; returns the partner's index and, for square brackets,
     * the string keys directly inside (`['amount']`).
     *
     * @param  list<PhpToken>  $t
     * @return array{int, list<string>}
     */
    private static function matching(array $t, int $j, int $step): array
    {
        $square = in_array($t[$j]->text, ['[', ']'], true);
        $keys = [];
        $depth = 0;
        for (; isset($t[$j]); $j += $step) {
            $text = $t[$j]->text;
            $depth += in_array($text, ['(', '['], true) ? $step : (in_array($text, [')', ']'], true) ? -$step : 0);
            if ($square && $depth === 1 && $t[$j]->is(T_CONSTANT_ENCAPSED_STRING)) {
                $keys[] = trim($text, '\'"');
            }
            if ($depth === 0) {
                break;
            }
        }

        return [$j, $keys];
    }

    private static function isOperandPart(PhpToken $token): bool
    {
        return $token->is([T_VARIABLE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED,
            T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_LNUMBER, T_DNUMBER]);
    }

    private static function nameOf(PhpToken $token): string
    {
        return ltrim(self::last($token->text), '$');
    }

    /**
     * Named like an amount: contains amount, total, debit, credit, balance or price, or has the
     * word rate (`$rate`, `$exchangeRate`, `exchange_rates`, but not `$generated`).
     */
    private static function isAmountName(string $name): bool
    {
        $snake = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name));

        return preg_match('/amount|total|debit|credit|balance|price|(^|_)rates?(_|$)/', $snake) === 1;
    }
}
