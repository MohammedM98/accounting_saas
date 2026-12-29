<?php

namespace Tests\Arch;

use Illuminate\Database\Eloquent;
use Illuminate\Database\Eloquent\Relations;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Lang;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The static scans of the architecture tests (docs/tests.md section 5). Each scan reads the
 * PHP tokens of every file under a folder, so comments never count, and returns one line per
 * finding: "path:line  what", the path relative to backend/. Each reason in allow-list.php
 * excuses one finding of its kind in its file. A scan is run on its fixture folder first and must find something there.
 */
final class Scan
{
    /**
     * Write methods of an Eloquent model, its query builders, relations and traits (R-10). The test
     * "names every write method of Eloquent" holds this list against the framework's own methods.
     */
    public const WRITES = [
        'create', 'createQuietly', 'createMany', 'createManyQuietly', 'createOrFirst', 'createOrRestore',
        'forceCreate', 'forceCreateQuietly', 'forceCreateMany', 'forceCreateManyQuietly', 'firstOrCreate',
        'insert', 'insertOrIgnore', 'insertGetId', 'insertUsing', 'insertOrIgnoreUsing', 'insertOrIgnoreReturning',
        'fillAndInsert', 'fillAndInsertGetId', 'fillAndInsertOrIgnore',
        'update', 'updateQuietly', 'updateOrFail', 'updateOrCreate', 'updateOrInsert', 'updateFrom', 'rawUpdate', 'upsert',
        'save', 'saveQuietly', 'saveOrFail', 'saveOrIgnore', 'saveMany', 'saveManyQuietly', 'push', 'pushQuietly',
        'increment', 'incrementEach', 'incrementOrCreate', 'decrement', 'decrementEach',
        'delete', 'deleteQuietly', 'deleteOrFail', 'forceDelete', 'forceDeleteQuietly', 'destroy', 'forceDestroy',
        'truncate', 'prune', 'pruneAll', 'restore', 'restoreQuietly', 'restoreOrCreate',
        'touch', 'touchQuietly', 'touchOwners', 'touchIfTouching',
        'attach', 'attachOrFail', 'detach', 'detachOrFail', 'sync', 'syncOrFail', 'syncWithoutDetaching',
        'syncWithoutDetachingOrFail', 'syncWithPivotValues', 'syncWithPivotValuesOrFail', 'toggle', 'toggleOrFail',
        'updateExistingPivot', 'updateExistingPivotOrFail',
    ];

    /** Named like a write, but only an event hook, a column name, a lock or bookkeeping in memory. */
    public const NOT_WRITES = ['created', 'saved', 'updated', 'deleted', 'restored', 'forceDeleted', 'softDeleted',
        'createdAt', 'updatedAt', 'relatedUpdatedAt', 'touches', 'updateTimestamps', 'syncChanges', 'syncOriginal',
        'syncOriginalAttribute', 'syncOriginalAttributes', 'createModelByType', 'fillForInsert', 'bootSoftDeletes',
        'initializeSoftDeletes', 'throughParentSoftDeletes', 'getCreatedAtColumn', 'getUpdatedAtColumn',
        'getDeletedAtColumn', 'getQualifiedCreatedAtColumn', 'getQualifiedUpdatedAtColumn', 'getQualifiedDeletedAtColumn',
        'setCreatedAt', 'setUpdatedAt', 'getIncrementing', 'setIncrementing', 'getTouchedRelations',
        'setTouchedRelations', 'isIgnoringTouch', 'withoutTouching', 'withoutTouchingOn', 'lockForUpdate',
        'lockForNoKeyUpdate', 'refreshForUpdate', 'onDelete', 'whereAttachedTo', 'orWhereAttachedTo',
        'withSavepointIfNeeded'];

    /** Arithmetic operators (R-09, conventions C3): + - * / and also % and **, with their short forms. */
    private const ARITHMETIC = ['+', '-', '*', '/', '%', T_POW, T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL,
        T_DIV_EQUAL, T_MOD_EQUAL, T_POW_EQUAL, T_INC, T_DEC];

    private const CASTS = [T_INT_CAST, T_DOUBLE_CAST, T_STRING_CAST, T_BOOL_CAST, T_ARRAY_CAST, T_OBJECT_CAST];

    /** DB facade calls that build a query past the company scope (R-08); DB::transaction stays allowed. */
    private const RAW_BUILDER = ['table', 'query'];

    /** Raw SQL through the DB facade; refused in Modules/, where the company-owned code lives. */
    private const RAW_SQL = ['select', 'selectOne', 'scalar', 'cursor', 'insert', 'update', 'delete',
        'statement', 'unprepared', 'affectingStatement', 'selectFromWriteConnection', 'selectResultSets',
        'connection', 'getPdo', 'getReadPdo', 'getRawPdo', 'getRawReadPdo'];

    /**
     * Method and static calls refused in Modules/: a raw connection, or the base query under a
     * model query (both run SQL past the guards of TenantBuilder).
     */
    public const RAW_METHODS = ['getConnection', 'resolveConnection', 'getPdo', 'getReadPdo', 'getRawPdo',
        'getRawReadPdo', 'getQuery', 'getBaseQuery', 'toBase'];

    /** Join methods of the query builder; in Modules/ each must name the joined table's tenant_id in its arguments. */
    private const JOINS = ['join', 'leftJoin', 'rightJoin', 'crossJoin', 'joinWhere', 'leftJoinWhere', 'rightJoinWhere',
        'joinSub', 'leftJoinSub', 'rightJoinSub', 'crossJoinSub', 'joinLateral', 'leftJoinLateral', 'straightJoin',
        'straightJoinWhere', 'straightJoinSub'];

    /** Database connections a class can be handed by the container; refused in Modules/. */
    private const CONNECTIONS = ['ConnectionInterface', 'ConnectionResolverInterface', 'ConnectionResolver', 'DatabaseManager',
        'Connection', 'MySqlConnection'];

    /** Pivot relations, refused everywhere: attach, sync and detach write the pivot table without tenant_id. */
    private const PIVOTS = ['belongsToMany', 'morphToMany', 'morphedByMany'];

    /**
     * Names that drop the company scope, refused everywhere. The test "names every method of
     * Eloquent that drops the company scope" holds this list against the framework's own methods.
     */
    public const UNSCOPED = ['withoutGlobalScope', 'withoutGlobalScopes', 'withoutGlobalScopesExcept',
        'newQueryWithoutScope', 'newQueryWithoutScopes', 'newQueryForRestoration', 'newModelQuery', 'toQuery',
        'rawUpdate', 'fromQuery', 'setAllGlobalScopes'];

    /**
     * The other methods of Eloquent named after scopes, queries or raw SQL: each keeps the company
     * scope (it adds to a scoped query, reads, or describes the model), or is refused another way
     * (newPivotQuery: pivot relations, PIVOTS).
     */
    public const KEEPS_SCOPE = ['addGlobalScope', 'addGlobalScopes', 'addNestedHavingQuery', 'addNestedWhereQuery',
        'addWhereExistsQuery', 'afterQuery', 'applyAfterQueryCallbacks', 'applyBeforeQueryCallbacks', 'applyScopes',
        'baseSole', 'beforeQuery', 'bootHasGlobalScopes', 'callNamedScope', 'ddRawSql', 'dumpRawSql', 'fromRaw',
        'getAllGlobalScopes', 'getGlobalScope', 'getGlobalScopes', 'getRawBindings', 'getRawOriginal',
        'getRelationExistenceCountQuery', 'getRelationExistenceQuery', 'getRelationExistenceQueryForSelfJoin',
        'getRelationExistenceQueryForSelfRelation', 'getRelationExistenceQueryForThroughSelfRelation', 'groupByRaw',
        'hasGlobalScope', 'hasNamedScope', 'havingRaw', 'newPivotQuery', 'newQuery', 'newQueryWithoutRelationships',
        'orHavingRaw', 'orWhereIntegerInRaw', 'orWhereIntegerNotInRaw', 'orWhereRaw', 'orderByRaw', 'query', 'raw',
        'rawValue', 'registerGlobalScopes', 'removedScopes', 'resolveGlobalScopeAttributes', 'resolveRouteBindingQuery',
        'scopes', 'selectRaw', 'setQuery', 'setRawAttributes', 'toRawSql', 'whereIntegerInRaw', 'whereIntegerNotInRaw',
        'whereRaw', 'withGlobalScope'];

    /** The bcmath functions: only Money calls them (R-09). */
    private const BCMATH = ['bcadd', 'bcsub', 'bcmul', 'bcdiv', 'bcmod', 'bcpow', 'bcpowmod', 'bcsqrt', 'bccomp',
        'bcround', 'bcfloor', 'bcceil', 'bcdivmod'];

    /** Functions that calculate; a controller calls none of them (conventions C3). */
    private const MATH = [...self::BCMATH, 'array_sum', 'array_product', 'round', 'floor', 'ceil', 'abs', 'intdiv',
        'fmod', 'floatval', 'number_format', 'max', 'min'];

    /** Query builder methods that fetch or aggregate; a controller calls none of them (conventions C3). */
    private const QUERY = '/^(query|all|where\w*|find\w*|get|first\w*|latest|oldest|exists|doesntExist|value|sum|count|avg|average|min|max|pluck|paginate|simplePaginate|cursorPaginate|chunk\w*|lazy\w*)$/i';

    public const TENANT_TRAIT = 'App\\Support\\BelongsToTenant';

    /**
     * R-08: every Eloquent model declared under $root, in any folder, that does not use
     * BelongsToTenant, except the $ignoring classes (the global Tenant and Plan).
     *
     * @param  list<string>  $ignoring
     * @return list<string>
     */
    public static function modelsWithoutTenant(string $root, array $ignoring): array
    {
        return self::modelsWithout(self::TENANT_TRAIT, $root, $ignoring);
    }

    /**
     * R-11: every Eloquent model declared under $root, in any folder, that does not use Audited,
     * except the $ignoring classes (AuditLog).
     *
     * @param  list<string>  $ignoring
     * @return list<string>
     */
    public static function modelsWithoutAudit(string $root, array $ignoring): array
    {
        return self::modelsWithout('App\\Support\\Audited', $root, $ignoring);
    }

    /**
     * Every concrete model under $root that uses the Audited trait (R-11), read from the tokens.
     *
     * @return list<class-string<Eloquent\Model>>
     */
    public static function auditedModels(string $root): array
    {
        $found = array_values(array_filter(self::classesIn($root), fn (string $class): bool => is_subclass_of($class, Eloquent\Model::class)
            && ! (new ReflectionClass($class))->isAbstract() && in_array('App\\Support\\Audited', class_uses_recursive($class), true)));
        sort($found);

        return $found;
    }

    /**
     * @param  list<string>  $ignoring
     * @return list<string>
     */
    private static function modelsWithout(string $trait, string $root, array $ignoring): array
    {
        $found = array_values(array_filter(self::classesIn($root), fn (string $class): bool => ! in_array($class, $ignoring, true)
            && is_subclass_of($class, Eloquent\Model::class) && ! (new ReflectionClass($class))->isAbstract()
            && ! in_array($trait, class_uses_recursive($class), true)));
        sort($found);

        return $found;
    }

    /**
     * Every rule CODE constant under $root whose code has no line in lang/ar/errors.php: such a
     * rule turns its 422 into a 500 (ApiException refuses an unknown code). Needs the app booted.
     *
     * @return list<string>
     */
    public static function codesWithoutArabic(string $root): array
    {
        return self::scan($root, function (array $t, int $i): ?string {
            if (! $t[$i]->is(T_CONST) || ! self::isName($t[$i + 1] ?? null, ['CODE']) || ($t[$i + 2] ?? null)?->text !== '='
                || ! ($t[$i + 3] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING)) {
                return null;
            }
            $code = trim($t[$i + 3]->text, '\'"');

            return Lang::has('errors.'.$code, 'ar') ? null : $code;
        });
    }

    /**
     * The public methods of Eloquent's model, query builders, relations and model traits whose name
     * matches $pattern, read from the installed framework, so a method a Laravel update adds is seen.
     *
     * @return list<string>
     */
    public static function eloquentMethods(string $pattern): array
    {
        $names = [];
        foreach ([Eloquent\Model::class, Eloquent\Builder::class, QueryBuilder::class, Eloquent\Collection::class,
            Relations\Relation::class, Relations\HasOneOrMany::class, Relations\HasOneOrManyThrough::class,
            Relations\BelongsTo::class, Relations\BelongsToMany::class, Relations\MorphTo::class,
            Eloquent\SoftDeletes::class, Eloquent\Prunable::class, Eloquent\MassPrunable::class] as $class) {
            foreach ((new ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (preg_match($pattern, $method->name) === 1) {
                    $names[$method->name] = $method->name;
                }
            }
        }
        sort($names);

        return $names;
    }

    /** The attributes a pure calculator or entry builder may read on an object: plain columns, never a relation. */
    public const PURE_ATTRIBUTES = ['id', 'decimal_places',
        // InvoiceEntryBuilder: the columns of invoices, invoice_items, taxes and partners it reads (PK-07-P3-04).
        'type', 'value', 'number', 'invoice_date', 'branch_id', 'currency_id', 'exchange_rate', 'total', 'account_id', 'cost_center_id', 'description',
        'line_subtotal', 'tax_amount', 'sales_account_id', 'purchase_account_id', 'receivable_account_id', 'payable_account_id'];

    /**
     * V-23: in a calculator (`*Calculator.php`) or an entry builder (`*EntryBuilder.php`)
     * under $root, anything that can run a query: an import of Illuminate\Database or of a facade,
     * a method call on an object but `$this`, a static call but on Money, self, static or parent
     * (and InvalidAmount::of(), app(, resolve( or data_get(, an attribute read on an object but
     * `$this` other than PURE_ATTRIBUTES, and a name built at run time (->{…}, ->$name), any of
     * which could load a relation lazily. Array access on a model (`$invoice['items']`) cannot be
     * told from an array here; an entry builder's own test proves it makes no query.
     *
     * @return list<string>
     */
    public static function impure(string $root): array
    {
        return self::scan($root, function (array $t, int $i, string $path): ?string {
            if (! self::isPure($path)) {
                return null;
            }
            $token = $t[$i];
            $next = $t[$i + 1] ?? null;
            if ($token->is(T_USE) && $next?->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && preg_match('/^\\\\?Illuminate\\\\(Database|Support\\\\Facades)\\\\/', $next->text) === 1) {
                return "use {$next->text}";
            }
            if (self::isFunctionCall($t, $i, ['app', 'resolve', 'data_get'])) {
                return self::last($token->text).'(';
            }
            // Money, the class itself and InvalidAmount::of( by their plain names only: a qualified name could be any class.
            $class = ($t[$i - 1] ?? null)?->text;
            if ($token->is(T_DOUBLE_COLON) && ($next?->is(T_STRING) ?? false) && self::isCall($t, $i + 1)
                && ! in_array($class, ['Money', 'self', 'static', 'parent'], true) && ! ($class === 'InvalidAmount' && $next->text === 'of')) {
                return "{$class}::{$next->text}(";
            }
            // A name built at run time ($x->{'items'}, $x->$name) could be a relation.
            if ($token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && ($next?->is(T_VARIABLE) || $next?->text === '{')) {
                return "->{$next->text}";
            }
            if ($token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && ($next?->is(T_STRING) ?? false)
                && ($t[$i - 1] ?? null)?->text !== '$this') {
                if (self::isCall($t, $i + 1)) {
                    return "->{$next->text}(";
                }
                if (! in_array($next->text, self::PURE_ATTRIBUTES, true)) {
                    return "->{$next->text}";
                }
            }

            return null;
        });
    }

    /**
     * The files under $root that impure() scans, relative to backend/.
     *
     * @return list<string>
     */
    public static function pureFiles(string $root): array
    {
        $found = self::scan($root, fn (array $t, int $i, string $path): ?string => $i === 0 && self::isPure($path) ? 'pure' : null);

        return array_map(fn (string $line): string => explode(':', $line)[0], $found);
    }

    private static function isPure(string $path): bool
    {
        return str_ends_with($path, 'Calculator.php') || str_ends_with($path, 'EntryBuilder.php');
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
     * R-08: the UNSCOPED names, DB::table(, DB::query(, ->table( and the PIVOTS anywhere under
     * $root, and raw SQL (DB::select( and the rest of RAW_SQL), the RAW_METHODS, a join that does
     * not name the joined table's tenant_id, and a connection (CONNECTIONS, 'db', 'db.connection')
     * under its Modules folder.
     *
     * @return list<string>
     */
    public static function tenancy(string $root): array
    {
        return self::scan($root, function (array $t, int $i, string $path): ?string {
            if (self::isName($t[$i], self::UNSCOPED)) {
                return $t[$i]->text;
            }
            $modules = str_starts_with($path, 'Modules/');
            if (self::isStaticCall($t, $i, 'DB', $modules ? [...self::RAW_BUILDER, ...self::RAW_SQL] : self::RAW_BUILDER)) {
                return "DB::{$t[$i + 2]->text}(";
            }

            $methods = $modules ? ['table', ...self::PIVOTS, ...self::RAW_METHODS] : ['table', ...self::PIVOTS];
            if (self::isMethodCall($t, $i, $methods)) {
                return "->{$t[$i]->text}(";
            }
            if ($modules && self::isName($t[$i], ['resolveConnection']) && self::isCall($t, $i)
                && ($t[$i - 1] ?? null)?->is(T_DOUBLE_COLON)) {
                return '::resolveConnection(';
            }
            // The company scope filters only the model's own table: a join must match the joined
            // table's tenant_id (`partners.tenant_id`, or the alias's) in its own arguments.
            if ($modules && self::isCallOn($t, $i, self::JOINS)) {
                $joined = self::joinedName($t, $i);
                if (! self::argumentsName($t, $i + 1, "{$joined}.tenant_id")) {
                    return "{$t[$i - 1]->text}{$t[$i]->text}( without {$joined}.tenant_id";
                }
            }
            // A connection, by type or from the container ('db', 'db.connection'), runs raw SQL as DB:: does.
            if ($modules && self::isName($t[$i], self::CONNECTIONS) && ! self::isCall($t, $i)
                && ! ($t[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
                return self::last($t[$i]->text);
            }
            if ($modules && $t[$i]->is(T_CONSTANT_ENCAPSED_STRING) && in_array(trim($t[$i]->text, '\'"'), ['db', 'db.connection'], true)) {
                return $t[$i]->text;
            }

            return null;
        });
    }

    /**
     * R-09: no float type, float cast (by token or by name), floatval, round, number_format, bcmath,
     * array_sum, array_product, ->sum(, ->avg( or arithmetic on an amount-named operand under
     * $modules; no ->float( or ->double( under $migrations.
     *
     * @return list<string>
     */
    public static function money(string $modules, string $migrations): array
    {
        $code = self::scan($modules, function (array $t, int $i): ?string {
            $token = $t[$i];
            if ($token->is(T_DOUBLE_CAST)) {
                // (float), (double) and (real) are one token.
                return '(float)';
            }
            if (self::isName($token, ['float']) && ! self::isCall($t, $i)) {
                return 'float type';
            }
            // Money is the one place that calculates: bcmath cuts instead of rounding, and
            // array_sum adds as floats.
            if (self::isFunctionCall($t, $i, ['floatval', 'doubleval', 'round', 'number_format', 'array_sum', 'array_product', ...self::BCMATH])) {
                return self::last($token->text).'(';
            }
            // A cast by name ('total' => 'float'); sum and avg give back a float.
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && in_array(strtolower(trim($token->text, '\'"')), ['float', 'double', 'real'], true)) {
                return "float cast {$token->text}";
            }
            if (self::isCallOn($t, $i, ['sum', 'avg', 'average'])) {
                return "{$t[$i - 1]->text}{$token->text}(";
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
     * JournalLine (static, `new`, or through a relation named journal…), no alias of either model,
     * and no journal table name in table( or in an insert, update or delete string. A write on a
     * variable that holds a journal model (`$entry->save()`) cannot be seen here; the model's
     * own guard of R-10 (PK-05) refuses it at run time.
     *
     * @return list<string>
     */
    public static function postingGateway(string $root): array
    {
        return self::scan($root, function (array $t, int $i, string $path): ?string {
            if ($path === 'Modules/Accounting/Services/PostingService.php') {
                return null;
            }
            $token = $t[$i];
            if (self::isName($token, ['JournalEntry', 'JournalLine'])) {
                $model = self::last($token->text);
                if (($t[$i - 1] ?? null)?->is(T_NEW)) {
                    return "new {$model}";
                }
                if (($t[$i + 1] ?? null)?->is(T_AS)) {
                    return "alias of {$model}";
                }
                if (($t[$i + 1] ?? null)?->is(T_DOUBLE_COLON) && ($write = self::writeInStatement($t, $i + 1)) !== null) {
                    return "{$model}::…{$write}(";
                }
            }
            // A journal relation, called ($x->journalEntry()) or read as a property ($x->journalEntry).
            if ($token->is(T_STRING) && preg_match('/^journal/i', $token->text) === 1
                && ($t[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                && ($write = self::writeInStatement($t, $i + 1)) !== null) {
                $call = self::isCall($t, $i) ? '()' : '';

                return "->{$token->text}{$call}…{$write}(";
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
     * Every use of PostingService's $method under $root (R-10, section 5): a call by any route
     * ($posting->m(, PostingService::m(, a first-class callable m(...)) and the name as a whole string
     * (call_user_func, [$posting, 'm']). Its own declaration does not count.
     *
     * @return list<string>
     */
    public static function callers(string $root, string $method): array
    {
        return self::scan($root, function (array $t, int $i) use ($method): ?string {
            $token = $t[$i];
            $before = ($t[$i - 1] ?? null)?->text === '&' ? ($t[$i - 2] ?? null) : ($t[$i - 1] ?? null);
            if ($token->is(T_STRING) && $token->text === $method && ! $before?->is(T_FUNCTION)) {
                return $method;
            }
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[\'"](.*@)?'.$method.'[\'"]$/', $token->text) === 1) {
                return "'{$method}'";
            }

            return null;
        });
    }

    /**
     * R-10: JournalWriteGuard opened anywhere under $root but PostingService. Any use of the class
     * but its isOpen() counts (::run(, ::class in a callable); the factories, under database/, are not scanned.
     *
     * @return list<string>
     */
    public static function guardOpeners(string $root): array
    {
        return self::scan($root, function (array $t, int $i, string $path): ?string {
            if ($path === 'Modules/Accounting/Services/PostingService.php' || ! self::isName($t[$i], ['JournalWriteGuard'])
                || ! ($t[$i + 1] ?? null)?->is(T_DOUBLE_COLON) || self::isName($t[$i + 2] ?? null, ['isOpen'])) {
                return null;
            }

            return 'JournalWriteGuard::'.($t[$i + 2] ?? null)?->text;
        });
    }

    /**
     * Every concrete model under $root whose table is journal_entries or journal_lines (R-10): the
     * scans above find a journal write by the names JournalEntry and JournalLine only.
     *
     * @return array<class-string<Eloquent\Model>, string> class => table
     */
    public static function journalModels(string $root): array
    {
        $found = [];
        foreach (self::classesIn($root) as $class) {
            if (is_subclass_of($class, Eloquent\Model::class) && ! (new ReflectionClass($class))->isAbstract()
                && preg_match('/^journal_(entries|lines)$/', $table = (new ReflectionClass($class))->newInstanceWithoutConstructor()->getTable()) === 1) {
                $found[$class] = $table;
            }
        }
        ksort($found);

        return $found;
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
                if (self::isFunctionCall($t, $i, self::MATH)) {
                    return self::last($token->text).'(';
                }
                if ($token->is(T_STRING) && self::isCall($t, $i) && preg_match(self::QUERY, $token->text) === 1) {
                    $before = $t[$i - 1] ?? null;
                    if ($before?->is(T_DOUBLE_COLON)) {
                        return "::{$token->text}(";
                    }
                    if ($before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                        return "->{$token->text}(";
                    }
                }

                return $token->is(self::ARITHMETIC) ? "arithmetic {$token->text}" : null;
            })];
        }
        sort($found, SORT_NATURAL);

        return $found;
    }

    /**
     * SB-04: under $root, no `$guarded = []` (Pint turns array() into []), no unguard(, and no
     * read of the whole input (->all(), ->input(), ->post(), ->query(), ->collect(), ->json()
     * without a key, and ->except( at all) on $request, request() or the Request facade, and in a
     * controller on any receiver. In the controllers under $modules, no method takes a plain
     * request (Illuminate\Http\Request or the bare FormRequest, however imported, read by
     * reflection), and no file names a request class or the Request facade or calls request(,
     * so input arrives only through a Form Request.
     *
     * @return list<string>
     */
    public static function input(string $root, string $modules): array
    {
        $found = self::scan($root, function (array $t, int $i, string $path): ?string {
            $token = $t[$i];
            if ($token->is(T_VARIABLE) && $token->text === '$guarded' && ($t[$i + 1] ?? null)?->text === '='
                && ($t[$i + 2] ?? null)?->text === '[' && ($t[$i + 3] ?? null)?->text === ']') {
                return '$guarded = []';
            }
            if (self::isName($token, ['unguard', 'unguarded']) && self::isCall($t, $i)) {
                return "{$token->text}(";
            }
            if (! self::isName($token, ['all', 'input', 'post', 'query', 'collect', 'json', 'except']) || ! self::isCall($t, $i)
                || ! ($t[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
                return null;
            }
            $whole = $token->text === 'except' || ($t[$i + 2] ?? null)?->text === ')';
            $arrow = ! $t[$i - 1]->is(T_DOUBLE_COLON);
            $receiver = match (true) {
                $arrow && ($t[$i - 2] ?? null)?->text === '$request' => '$request->',
                $arrow && ($t[$i - 2] ?? null)?->text === ')' && ($t[$i - 3] ?? null)?->text === '('
                    && self::isName($t[$i - 4] ?? null, ['request']) => 'request()->',
                ! $arrow && self::isName($t[$i - 2] ?? null, ['Request']) => 'Request::',
                $arrow && str_contains("/{$path}", '/Http/Controllers/') => '->',
                default => null,
            };

            return $whole && $receiver !== null ? $receiver.$token->text.($token->text === 'except' ? '(' : '()') : null;
        });

        $request = ['illuminate\\http\\request', 'illuminate\\foundation\\http\\formrequest',
            'illuminate\\support\\facades\\request', 'symfony\\component\\httpfoundation\\request'];
        foreach (glob($modules.'/*/Http/Controllers', GLOB_ONLYDIR) ?: [] as $folder) {
            $found = [...$found, ...self::scan($folder, function (array $t, int $i) use ($request): ?string {
                $token = $t[$i];
                if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && in_array(strtolower(ltrim($token->text, '\\')), $request, true)) {
                    return ltrim($token->text, '\\');
                }
                if (self::isName($token, ['Request']) && ($t[$i + 1] ?? null)?->is(T_DOUBLE_COLON)) {
                    return 'Request::';
                }

                return self::isFunctionCall($t, $i, ['request']) ? 'request(' : null;
            })];
            foreach (self::actions($folder) as [$file, $method]) {
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    if ($type instanceof \ReflectionNamedType && in_array(strtolower($type->getName()), $request, true)) {
                        $found[] = "{$file}:{$method->getStartLine()}  {$method->name}({$type->getName()} \${$parameter->name})";
                    }
                }
            }
        }
        sort($found, SORT_NATURAL);

        return $found;
    }

    /**
     * SB-08: every public method of a controller under $modules declares an API Resource as its
     * return type (a JsonResource or a collection of one), or Illuminate\Http\Response for an
     * empty 204 or a file, or the StreamedResponse of an export's file (screens S1, point 2), or a
     * union of these; and no controller calls response( with a body or ->json(.
     *
     * @return list<string>
     */
    public static function responses(string $modules): array
    {
        $found = [];
        foreach (glob($modules.'/*/Http/Controllers', GLOB_ONLYDIR) ?: [] as $folder) {
            $found = [...$found, ...self::scan($folder, function (array $t, int $i): ?string {
                if (self::isFunctionCall($t, $i, ['response']) && ($t[$i + 2] ?? null)?->text !== ')') {
                    return 'response(…)';
                }

                return self::isMethodCall($t, $i, ['json']) ? '->json(' : null;
            })];
            foreach (self::actions($folder) as [$file, $method]) {
                $type = $method->getReturnType();
                $names = match (true) {
                    $type instanceof \ReflectionNamedType && ! $type->allowsNull() => [$type->getName()],
                    $type instanceof \ReflectionUnionType && ! $type->allowsNull() => array_map(fn ($member) => $member instanceof \ReflectionNamedType ? $member->getName() : '', $type->getTypes()),
                    default => [],
                };
                // An export answers a file (screens S1, point 2): Exporter's StreamedResponse, or a Response.
                $answers = fn (string $name): bool => is_a($name, JsonResource::class, true) || in_array($name, [Response::class, StreamedResponse::class], true);
                if ($names === [] || array_filter($names, $answers) !== $names) {
                    $found[] = "{$file}:{$method->getStartLine()}  {$method->name}(): ".($type === null ? 'no type' : (string) $type);
                }
            }
        }
        sort($found, SORT_NATURAL);

        return $found;
    }

    /**
     * SB-02: no policy under $modules names a role. A policy asks for an ability; it never reads
     * role or role_id, compares a key (key, $key), or holds a role key of config/abilities.php in a
     * string.
     *
     * @return list<string>
     */
    public static function policies(string $modules): array
    {
        /** @var array{roles: array<string, list<string>>} $matrix */
        $matrix = require self::backend().'/config/abilities.php';
        $roleKeys = array_keys($matrix['roles']);
        $comparisons = [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL];
        $isKey = fn (?PhpToken $token): bool => $token !== null && in_array($token->text, ['key', '$key'], true);

        $found = [];
        foreach (glob($modules.'/*/Policies', GLOB_ONLYDIR) ?: [] as $folder) {
            $found = [...$found, ...self::scan($folder, function (array $t, int $i) use ($roleKeys, $comparisons, $isKey): ?string {
                $token = $t[$i];
                if ($token->is(T_STRING) && in_array($token->text, ['role', 'role_id'], true)) {
                    return $token->text;
                }
                if ($token->is(T_CONSTANT_ENCAPSED_STRING) && in_array(strtolower(substr($token->text, 1, -1)), $roleKeys, true)) {
                    return $token->text;
                }
                if ($token->is($comparisons) && $isKey($t[$i - 1] ?? null)) {
                    return "key {$token->text}";
                }

                return $token->is($comparisons) && $isKey($t[$i + 1] ?? null) ? "{$token->text} key" : null;
            })];
        }
        sort($found, SORT_NATURAL);

        return $found;
    }

    /**
     * SB-02 and conventions C3: of $actions, each whose body does not start with
     * `$this->authorize(`, as "path:line  method".
     *
     * @param  list<\ReflectionMethod>  $actions
     * @return list<string>
     */
    public static function notAuthorizingFirst(array $actions): array
    {
        $found = [];
        foreach ($actions as $method) {
            $file = (string) $method->getFileName();
            $t = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($file)), fn (PhpToken $token): bool => ! $token->isIgnorable()));
            $first = null;
            foreach (array_keys($t) as $i) {
                if ($t[$i]->is(T_FUNCTION) && strcasecmp((string) ($t[$i + 1] ?? null)?->text, $method->name) === 0
                    && $t[$i]->line >= $method->getStartLine() && $t[$i]->line <= $method->getEndLine()) {
                    // The body opens at the first { after the parameter list and the return type.
                    for ($j = $i; isset($t[$j]) && $t[$j]->text !== '{'; $j++);
                    $first = array_map(fn (PhpToken $token) => $token->text, array_slice($t, $j + 1, 4));
                    break;
                }
            }
            if ($first !== ['$this', '->', 'authorize', '(']) {
                $found[] = self::relative($file, self::backend()).":{$method->getStartLine()}  {$method->name}";
            }
        }
        sort($found, SORT_NATURAL);

        return $found;
    }

    /**
     * The route actions of the controllers under $folder (see actions()).
     *
     * @return list<\ReflectionMethod>
     */
    public static function actionsIn(string $folder): array
    {
        return array_map(fn (array $action) => $action[1], self::actions($folder));
    }

    /**
     * The route actions of the controllers under $folder: every public, non-static method a
     * class declares itself, __invoke included, other magic methods not; with the file's path
     * from backend/.
     *
     * @return list<array{string, \ReflectionMethod}>
     */
    private static function actions(string $folder): array
    {
        $actions = [];
        foreach (self::classesIn($folder) as $class) {
            foreach ((new ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->class === $class && ! $method->isStatic()
                    && ($method->name === '__invoke' || ! str_starts_with($method->name, '__'))) {
                    $actions[] = [self::relative((string) $method->getFileName(), self::backend()), $method];
                }
            }
        }

        return $actions;
    }

    /**
     * The classes declared in the PHP files under $root, read from their tokens.
     *
     * @return list<class-string>
     */
    private static function classesIn(string $root): array
    {
        $classes = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (! str_ends_with((string) $file, '.php')) {
                continue;
            }
            $t = array_values(array_filter(PhpToken::tokenize((string) file_get_contents((string) $file)), fn (PhpToken $token): bool => ! $token->isIgnorable()));
            $namespace = '';
            foreach (array_keys($t) as $i) {
                if ($t[$i]->is(T_NAMESPACE) && isset($t[$i + 1])) {
                    $namespace = $t[$i + 1]->text.'\\';
                }
                if ($t[$i]->is(T_CLASS) && ($t[$i + 1] ?? null)?->is(T_STRING) && ! ($t[$i - 1] ?? null)?->is([T_DOUBLE_COLON, T_NEW])) {
                    /** @var class-string $class */
                    $class = $namespace.$t[$i + 1]->text;
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }

    /**
     * Runs $check on every significant token of every PHP file under $root; $check gets the
     * file's path relative to $root.
     *
     * @param  callable(list<PhpToken>, int, string): ?string  $check
     * @return list<string>
     */
    private static function scan(string $root, callable $check): array
    {
        if (! is_dir($root)) {
            return [];
        }
        /** @var array<string, array<string, list<string>>> $allowed */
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
            $inRoot = self::relative($path, $root);
            $inFile = [];
            foreach (array_keys($tokens) as $i) {
                $what = $check($tokens, $i, $inRoot);
                if ($what !== null) {
                    $inFile[$what][] = "{$relative}:{$tokens[$i]->line}  {$what}";
                }
            }
            $found = [...$found, ...self::unexcused($inFile, $allowed[$relative] ?? [])];
        }
        sort($found, SORT_NATURAL);

        return $found;
    }

    /**
     * The findings of one file that its allow-list reasons do not cover. Each reason excuses one
     * finding of its kind; one finding more and every finding of that kind is reported again.
     *
     * @param  array<string, list<string>>  $findings  kind => lines
     * @param  array<string, list<string>>  $reasons  kind => reasons
     * @return list<string>
     */
    public static function unexcused(array $findings, array $reasons): array
    {
        $left = [];
        foreach ($findings as $what => $lines) {
            if (count($lines) > count($reasons[$what] ?? [])) {
                $left = [...$left, ...$lines];
            }
        }

        return $left;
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
     * Names in the operand that ends just before $i: `$total`, `$line->amount`, `$row['debit']`,
     * `$this->balance()`, `($amount)`; everything inside brackets counts too (`intval($amount)`).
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
     * Names in the operand that starts just after $i, past any cast or unary sign: `(string) $amount`.
     *
     * @param  list<PhpToken>  $t
     * @return list<string>
     */
    private static function operandAfter(array $t, int $i): array
    {
        $names = [];
        $j = $i + 1;
        while (isset($t[$j]) && ($t[$j]->is(self::CASTS) || in_array($t[$j]->text, ['-', '+', '!', '@'], true))) {
            $j++;
        }
        for (; isset($t[$j]); $j++) {
            $token = $t[$j];
            if ($token->text === '(' || $token->text === '[') {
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
     * Walks from a bracket to its partner; returns the partner's index and the names inside:
     * variables, identifiers and string keys (`['amount']`).
     *
     * @param  list<PhpToken>  $t
     * @return array{int, list<string>}
     */
    private static function matching(array $t, int $j, int $step): array
    {
        $names = [];
        $depth = 0;
        for (; isset($t[$j]); $j += $step) {
            $text = $t[$j]->text;
            $depth += in_array($text, ['(', '['], true) ? $step : (in_array($text, [')', ']'], true) ? -$step : 0);
            if ($t[$j]->is([T_VARIABLE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $names[] = self::nameOf($t[$j]);
            } elseif ($t[$j]->is(T_CONSTANT_ENCAPSED_STRING)) {
                $names[] = trim($text, '\'"');
            }
            if ($depth === 0) {
                break;
            }
        }

        return [$j, $names];
    }

    /**
     * A method or static call of one of $names (`->join(`, `?->join(`, `Invoice::join(`).
     *
     * @param  list<PhpToken>  $t
     * @param  list<string>  $names
     */
    private static function isCallOn(array $t, int $i, array $names): bool
    {
        return self::isName($t[$i], $names) && self::isCall($t, $i)
            && ($t[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]);
    }

    /**
     * The name a join gives the joined table: its alias (`'partners as p'` gives p) or its name,
     * from the first argument, or the second of a *Sub or *Lateral join; '?' when it is not a
     * plain string, so the join is refused until reviewed.
     *
     * @param  list<PhpToken>  $t
     */
    private static function joinedName(array $t, int $i): string
    {
        $position = preg_match('/(Sub|Lateral)$/', $t[$i]->text) === 1 ? 2 : 1;
        for ($j = $i + 2, $depth = 0, $argument = 1; isset($t[$j]); $j++) {
            $depth += match ($t[$j]->text) {
                '(', '[' => 1, ')', ']' => -1, default => 0
            };
            if ($depth < 0) {
                break;
            }
            if ($depth === 0 && $t[$j]->text === ',') {
                $argument++;
            } elseif ($argument === $position && $depth === 0 && $t[$j]->is(T_CONSTANT_ENCAPSED_STRING)
                && in_array($t[$j + 1]->text ?? '', [',', ')'], true) && in_array($t[$j - 1]->text, [',', '('], true)) {
                // 'partners as p' and 'partners p' name the alias last.
                $words = explode(' ', (string) preg_replace('/\s+/', ' ', trim(trim($t[$j]->text, '\'"'))));

                return $words[count($words) - 1];
            }
        }

        return '?';
    }

    /**
     * Whether a string between the parenthesis at $open and its match names $needle whole.
     *
     * @param  list<PhpToken>  $t
     */
    private static function argumentsName(array $t, int $open, string $needle): bool
    {
        for ($j = $open, $depth = 0; isset($t[$j]); $j++) {
            $depth += match ($t[$j]->text) {
                '(' => 1, ')' => -1, default => 0
            };
            // Whole name only: 's.tenant_id' is not found inside 'invoices.tenant_id'.
            if ($t[$j]->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/(?<![\w.])'.preg_quote($needle, '/').'/', $t[$j]->text) === 1) {
                return true;
            }
            if ($depth === 0) {
                return false;
            }
        }

        return false;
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
     * Named like an amount: contains amount, total, debit, credit, balance, price or discount, or
     * has the word rate, cost, tax, net, fee or vat (`$rate`, `$exchangeRate`, `exchange_rates`,
     * `$netTotal`, `tax_amount`, but not `$generated`, `$network`, `$costCenterId` or `$taxCount`).
     */
    private static function isAmountName(string $name): bool
    {
        $snake = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name));

        return preg_match('/amount|total|debit|credit|balance|price|discount|(^|_)(rates?|costs?|tax(es)?|net|fees?|vat)(_|$)/', $snake) === 1
            && preg_match('/_(ids?|count)$/', $snake) === 0;
    }
}
