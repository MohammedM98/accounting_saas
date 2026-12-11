<?php

namespace App\Modules\Accounting\Posting;

use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Posting\Checks\PartnerOnControlAccount;
use App\Modules\Accounting\Queries\AccountTree;
use App\Modules\Core\Models\Branch;
use App\Support\Exceptions\ApiException;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The line checks a draft save and a post share (docs/packages/PK-05.md section 1): the branch, then
 * each line's account (V-13 final, V-04 active, of this company, not a cheque account on a manual or
 * opening entry), cost center (final, active), currency (active, the account's, V-14), sides (V-10,
 * decision 95: no more decimals than the currency) and rate (a foreign line's, above zero, at most
 * eight decimals; a base-currency line's is never read), then the partner of V-15 on the lines whose
 * account passed (PartnerOnControlAccount, decision 131). Every refused field is named; the code is
 * the one they share, else validation_failed, as ApiException::fromValidation answers (decision 111).
 * The companies' rows are read through their models, so another company's id is no row at all.
 */
final class LineRules
{
    public const MAX_LINES = 500;

    public function __construct(private readonly PartnerOnControlAccount $partners) {}

    /**
     * Throws ApiException (422) naming every refused field; V-15 on every save and post; at posting, when
     * nothing else was refused, also runs config/posting_checks.php (none listed today).
     *
     * @param  array<string, mixed>  $head  branch_id
     * @param  array<int, array<string, mixed>>  $lines  account_id, partner_id, cost_center_id, currency_id, exchange_rate, debit, credit
     */
    public function check(array $head, array $lines, JournalEntryType $type, bool $atPosting = false): void
    {
        $errors = [];
        $lines = array_values($lines); // errors name lines by position, here and in posting_checks
        if (($head['branch_id'] ?? null) !== null && ! Branch::query()->whereKey(self::id($head['branch_id']))->where('is_active', true)->exists()) {
            $errors['branch_id'] = 'validation_failed';
        }
        if (count($lines) > self::MAX_LINES) {
            $errors['lines'] = 'validation_failed';
            $lines = [];
        }

        $accounts = self::byId(Account::query(), $lines, 'account_id');
        // FOR SHARE: a center made a group or deleted at that moment waits for this save, or this save reads it changed (CostCenterService).
        $centers = self::byId(CostCenter::query()->sharedLock(), $lines, 'cost_center_id');
        $currencies = self::byId(Currency::query(), $lines, 'currency_id');
        $reserved = in_array($type, [JournalEntryType::Manual, JournalEntryType::Opening], true);
        $postable = []; // the lines whose account passed, for V-15

        foreach ($lines as $n => $line) {
            $field = fn (string $name) => "lines.{$n}.{$name}";
            $account = $accounts->get(self::id($line['account_id'] ?? null));
            $currency = $currencies->get(self::id($line['currency_id'] ?? null));

            if ($account === null || $account->is_group) {
                $errors[$field('account_id')] = 'account_not_postable';
            } elseif (! $account->is_active) {
                $errors[$field('account_id')] = 'account_inactive';
            } elseif ($reserved && in_array($account->system_key, AccountTree::RESERVED, true)) {
                $errors[$field('account_id')] = 'account_reserved';
            } else {
                $partner = $line['partner_id'] ?? null;
                $postable[$n] = ['account_id' => $account->id, 'partner_id' => $partner === null || $partner === '' ? null : self::id($partner)];
            }

            if (($line['cost_center_id'] ?? null) !== null) {
                $center = $centers->get(self::id($line['cost_center_id']));
                if ($center === null || $center->is_group || ! $center->is_active) {
                    $errors[$field('cost_center_id')] = 'cost_center_not_postable';
                }
            }

            if ($currency === null || ! $currency->is_active) {
                $errors[$field('currency_id')] = 'validation_failed';
            } elseif ($account?->currency_id !== null && $account->currency_id !== $currency->id) {
                $errors[$field('currency_id')] = 'line_currency_mismatch';
            }

            $errors += self::sides($line, $currency, $field);

            if ($currency !== null && ! $currency->is_base && ($code = self::rate($line['exchange_rate'] ?? null)) !== null) {
                $errors[$field('exchange_rate')] = $code;
            }
        }

        $errors += ($this->partners)($head, $postable, $type);

        if ($errors === [] && $atPosting) {
            foreach ((array) config('posting_checks', []) as $class) {
                $check = app($class);
                assert(is_callable($check));
                $errors += $check($head, $lines, $type);
            }
        }

        if ($errors !== []) {
            $codes = array_unique(array_values($errors));
            throw new ApiException(count($codes) === 1 ? $codes[0] : 'validation_failed', 422,
                array_map(fn (string $code) => [__('errors.'.$code, [], 'ar')], $errors));
        }
    }

    /**
     * V-10 and decision 95: each side a string amount (or empty, zero) of no more decimals than the
     * line's currency; exactly one above zero, none below.
     *
     * @param  array<string, mixed>  $line
     * @param  callable(string): string  $field
     * @return array<string, string>
     */
    private static function sides(array $line, ?Currency $currency, callable $field): array
    {
        $errors = [];
        $sides = ['debit' => 0, 'credit' => 0];
        foreach (['debit', 'credit'] as $side) {
            $value = $line[$side] ?? null;
            $value = $value === null || $value === '' ? '0' : $value;
            if (! is_string($value) || preg_match(Money::AMOUNT, $value) !== 1
                || ($currency !== null && strlen(rtrim(strstr($value, '.') ?: '.', '0')) - 1 > $currency->decimal_places)) {
                $errors[$field($side)] = 'invalid_amount';
            } else {
                $sides[$side] = Money::compare($value, '0');
            }
        }
        if ($errors === [] && (in_array(-1, $sides, true) || ($sides['debit'] === 1) === ($sides['credit'] === 1))) {
            $errors[$field('debit')] = 'line_amount_invalid';
        }

        return $errors;
    }

    /** V-14 and V-08: a foreign line's rate, sent as a string of at most ten digits and eight decimals, above zero. */
    public static function rate(mixed $rate): ?string
    {
        if ($rate === null || $rate === '') {
            return 'rate_required';
        }
        if (! is_string($rate) || preg_match('/^-?\d{1,10}(\.\d{1,8})?\z/', $rate) !== 1) {
            return 'validation_failed';
        }

        return str_starts_with($rate, '-') || preg_match('/[1-9]/', $rate) !== 1 ? 'rate_invalid' : null;
    }

    /**
     * The company's rows the lines name, by id, in one query.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @param  array<int, array<string, mixed>>  $lines
     * @return Collection<int, T>
     */
    private static function byId($query, array $lines, string $key): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (array $line) => self::id($line[$key] ?? null), $lines))));

        return $ids === [] ? new Collection : $query->whereKey($ids)->get()->keyBy('id');
    }

    /** A positive integer id as sent (int or digits), else 0, which names no row. */
    private static function id(mixed $id): int
    {
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
    }
}
