<?php

namespace App\Modules\Accounting\Posting\Checks;

use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Trade\Models\Partner;

/**
 * V-15 (docs/packages/PK-06.md section 1, decision 131): a line on a control account names a partner
 * (partner_required), and its account is that partner's receivable or payable account; a partner on a
 * line that is not on a control account is refused too (partner_account_mismatch, section 7 point 2).
 * A switched-off partner is refused on a manual line only (validation_failed, no code of its own), and
 * a partner the company does not have is validation_failed. A reversal is never checked: its lines
 * copy a booked entry (R-02, section 7 point 11). LineRules calls it on every draft save and post with
 * the lines whose account passed its own checks, keyed by their position, and merges what it refuses.
 *
 * The lines' accounts, then their partners, are read FOR SHARE in that order, the order a line insert
 * takes them through its foreign keys and PartnerService locks them, so a partner's control account
 * cannot change between this check and the commit.
 */
final class PartnerOnControlAccount
{
    public function __construct(private readonly ControlAccounts $control) {}

    /**
     * @param  array<string, mixed>  $head
     * @param  array<int, array<string, mixed>>  $lines  account_id, partner_id
     * @return array<string, string> lines.n.partner_id => code
     */
    public function __invoke(array $head, array $lines, JournalEntryType $type): array
    {
        if ($type === JournalEntryType::Reversal || $lines === []) {
            return [];
        }
        $accountIds = array_values(array_unique(array_map(fn (array $line) => (int) $line['account_id'], $lines)));
        Account::query()->whereKey($accountIds)->orderBy('id')->sharedLock()->pluck('id');
        $partnerIds = array_values(array_unique(array_filter(array_map(fn (array $line) => self::id($line['partner_id'] ?? null), $lines))));
        // The named partners, and every partner naming one of the lines' accounts, read as they stand now.
        $partners = Partner::query()->where(fn ($q) => $q->whereKey($partnerIds)
            ->orWhereIn('receivable_account_id', $accountIds)->orWhereIn('payable_account_id', $accountIds))
            ->orderBy('id')->sharedLock()->get(['id', 'is_active', 'receivable_account_id', 'payable_account_id'])->keyBy('id');
        $named = []; // the accounts a partner names now: control accounts (ControlAccounts may predate this lock)
        foreach ($partners as $partner) {
            $named += array_fill_keys(array_filter([$partner->receivable_account_id, $partner->payable_account_id]), true);
        }

        $errors = [];
        foreach ($lines as $n => $line) {
            $accountId = (int) $line['account_id'];
            $control = $this->control->isControl($accountId) || isset($named[$accountId]);
            $sent = $line['partner_id'] ?? null;
            $field = "lines.{$n}.partner_id";
            if ($sent === null || $sent === '') {
                if ($control) {
                    $errors[$field] = 'partner_required';
                }

                continue;
            }
            $partner = $partners->get(self::id($sent));
            if ($partner === null || ($type === JournalEntryType::Manual && ! $partner->is_active)) {
                $errors[$field] = 'validation_failed';
            } elseif (! $control || ! in_array($accountId, [$partner->receivable_account_id, $partner->payable_account_id], true)) {
                $errors[$field] = 'partner_account_mismatch';
            }
        }

        return $errors;
    }

    /** A positive integer id as sent (int or digits), else 0, which names no row. */
    private static function id(mixed $id): int
    {
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
    }
}
