<?php

namespace App\Modules\Trade\Invoices;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Posting\LineRules;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\Exceptions\ApiException;
use App\Support\InvalidAmount;
use App\Support\Money;

/**
 * The checks of an invoice's partner, currency and lines that a draft save and an
 * approval share (docs/packages/PK-07.md section 1): V-21 (an active customer for sales, an active
 * supplier for purchases), the currency active and V-14's rate, V-20's item rules (a description,
 * quantity above zero, price zero or more; the discount is InvoiceCalculator's), each line's account
 * (R-05, V-04, V-13; no system_key; revenue for sales; expense or asset, no cash ledger and no control
 * account, for purchases, section 7 points 2 and 13), its cost center, its tax (active; its account for
 * the invoice's kind no control account and no cash ledger, decision 146), and V-14 on every account
 * the entry will use (decision 104). Every refused field is named; the code is the one they share, else
 * validation_failed, as LineRules answers. A return's fields are its original's, checked at approval
 * only, and it may go back to a partner and a tax switched off since (PK-07 section 7 point 12).
 */
final class ItemRules
{
    /**
     * The items of one invoice: its entry has a line per item, at most one per tax account, the control line and
     * a rounding line, so 249 items always fit the 500 lines LineRules lets an entry have (decision 152 (2)).
     */
    public const MAX_LINES = (LineRules::MAX_LINES - 2) / 2;

    public function __construct(private readonly ControlAccounts $control) {}

    /**
     * Throws ApiException (422) naming every refused field; returns each line's tax rate, copied from its tax.
     *
     * @param  array<string, mixed>  $head  partner_id, currency_id, exchange_rate
     * @param  array<int, array<string, mixed>>  $items  description, account_id, cost_center_id, quantity, unit_price, tax_id
     * @return list<string>
     */
    public function check(InvoiceType $type, array $head, array $items): array
    {
        $errors = []; // field => [code, message key]
        $items = array_values($items);
        [$sales, $return] = [$type->isSales(), $type->isReturn()];

        $currency = Currency::query()->find(LineRules::id($head['currency_id'] ?? null));
        if ($currency === null || ! $currency->is_active) {
            $errors['currency_id'] = ['validation_failed', 'validation_failed'];
            $currency = null;
        } elseif (! $currency->is_base && ($code = LineRules::rate($head['exchange_rate'] ?? null)) !== null) {
            $errors['exchange_rate'] = [$code, $code];
        }

        // V-14 and R-05 on an account the entry will use: final, active, open to the invoice's currency.
        $usable = function (?Account $account, string $field) use (&$errors, $currency): bool {
            $code = match (true) {
                $account === null, $account->is_group => 'account_not_postable',
                ! $account->is_active => 'account_inactive',
                $currency !== null && $account->currency_id !== null && $account->currency_id !== $currency->id => 'line_currency_mismatch',
                default => null,
            };
            if ($code !== null) {
                $errors[$field] = [$code, $code];
            }

            return $code === null;
        };

        $partner = Partner::query()->find(LineRules::id($head['partner_id'] ?? null));
        if ($partner === null) {
            $errors['partner_id'] = ['validation_failed', 'validation_failed']; // as the form answers: deleted since it looked, or never the company's
        } elseif (! $return && (! $partner->is_active || ! ($sales ? $partner->is_customer : $partner->is_supplier))) {
            $errors['partner_id'] = ['partner_kind_mismatch', 'partner_kind_mismatch'];
        } else {
            $usable(Account::query()->find($sales ? $partner->receivable_account_id : $partner->payable_account_id), 'partner_id');
        }

        if ($items === [] || count($items) > self::MAX_LINES) {
            $errors['items'] = ['invoice_lines_invalid', 'invoice_lines_invalid'];
            $items = [];
        }

        $accounts = LineRules::byId(Account::query(), $items, 'account_id');
        // FOR SHARE, as LineRules: a center made a group at that moment waits for this save, or this save reads it changed.
        $centers = LineRules::byId(CostCenter::query()->sharedLock(), $items, 'cost_center_id');
        $taxes = LineRules::byId(Tax::query(), $items, 'tax_id');
        $taxAccounts = Account::query()->whereKey($taxes->pluck($sales ? 'sales_account_id' : 'purchase_account_id')->all())->get()->keyBy('id');
        $ledgers = array_fill_keys(CashAccount::query()->pluck('account_id')->map(fn ($id) => (int) $id)->all(), true);
        $rates = [];

        foreach ($items as $n => $item) {
            $field = "items.{$n}.";
            $description = $item['description'] ?? null;
            if (! is_string($description) || trim($description) === '' || mb_strlen($description) > 255) {
                $errors[$field.'description'] = ['validation_failed', 'validation_failed'];
            }
            foreach (['quantity' => 1, 'unit_price' => 0, 'discount_amount' => 0] as $key => $least) {
                $value = $item[$key] ?? null;
                if ($key === 'discount_amount' && ($value === null || $value === '')) {
                    continue; // no discount; its limit and places are InvoiceCalculator's
                }
                if (! is_string($value) || preg_match(Money::AMOUNT, $value) !== 1) {
                    $errors[$field.$key] = ['invalid_amount', 'invalid_amount'];
                } elseif (Money::compare($value, '0') < $least) {
                    $errors[$field.$key] = ['invoice_lines_invalid', 'invoice_lines_invalid'];
                }
            }
            if (! isset($errors[$field.'quantity']) && ! isset($errors[$field.'unit_price'])) {
                try {
                    Money::mul($item['unit_price'], $item['quantity']); // the line's amount fits decimal(18,4)
                } catch (InvalidAmount) {
                    $errors[$field.'quantity'] = ['invalid_amount', 'invalid_amount'];
                }
            }

            $account = $accounts->get(LineRules::id($item['account_id'] ?? null));
            if ($usable($account, $field.'account_id') && $account !== null) {
                $kind = $sales ? $account->type === AccountType::Revenue : in_array($account->type, [AccountType::Expense, AccountType::Asset], true);
                if (! $kind || $account->system_key !== null || isset($ledgers[$account->id]) || $this->control->isControl($account->id)) {
                    $errors[$field.'account_id'] = ['validation_failed', 'invoice_account_invalid'];
                }
            }

            if (($item['cost_center_id'] ?? null) !== null) {
                $center = $centers->get(LineRules::id($item['cost_center_id']));
                if ($center === null || $center->is_group || ! $center->is_active) {
                    $errors[$field.'cost_center_id'] = ['cost_center_not_postable', 'cost_center_not_postable'];
                }
            }

            $rates[$n] = '0.0000';
            if (($item['tax_id'] ?? null) !== null) {
                $tax = $taxes->get(LineRules::id($item['tax_id']));
                $taxAccount = $tax === null ? null : $taxAccounts->get($sales ? $tax->sales_account_id : $tax->purchase_account_id);
                if ($tax === null || (! $return && ! $tax->is_active) || ($taxAccount !== null && (isset($ledgers[$taxAccount->id]) || $this->control->isControl($taxAccount->id)))) {
                    $errors[$field.'tax_id'] = ['validation_failed', 'invoice_tax_invalid'];
                } else {
                    $usable($taxAccount, $field.'tax_id');
                    $rates[$n] = $tax->rate;
                }
            }
        }

        if ($errors !== []) {
            throw self::refusal($errors);
        }

        return array_values($rates);
    }

    /** @param  non-empty-array<string, array{string, string}>  $errors  field => [code, message key]; the answer's code is the one they share */
    public static function refusal(array $errors): ApiException
    {
        $codes = array_unique(array_column($errors, 0));

        return new ApiException(count($codes) === 1 ? $codes[0] : 'validation_failed', 422,
            array_map(fn (array $error) => [__('errors.'.$error[1], [], 'ar')], $errors));
    }
}
