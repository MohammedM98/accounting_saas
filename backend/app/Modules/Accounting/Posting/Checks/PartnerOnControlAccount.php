<?php

namespace App\Modules\Accounting\Posting\Checks;

use App\Modules\Accounting\Enums\JournalEntryType;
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
 * It takes no lock: decision 94's order has no place for accounts or partners, and a line insert takes
 * both shared through its foreign keys. The control accounts are ControlAccounts' (one query a request).
 */
final class PartnerOnControlAccount
{
    public function __construct(private readonly ControlAccounts $control) {}

    /**
     * @param  array<string, mixed>  $head
     * @param  array<int, array{account_id: int, partner_id: ?int}>  $lines  partner_id null when none was sent, 0 when not an id
     * @return array<string, string> lines.n.partner_id => code
     */
    public function __invoke(array $head, array $lines, JournalEntryType $type): array
    {
        if ($type === JournalEntryType::Reversal || $lines === []) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map(fn (array $line) => $line['partner_id'], $lines))));
        $partners = $ids === [] ? collect() : Partner::query()->whereKey($ids)->get(['id', 'is_active', 'receivable_account_id', 'payable_account_id'])->keyBy('id');

        $errors = [];
        foreach ($lines as $n => $line) {
            $accountId = $line['account_id'];
            $control = $this->control->isControl($accountId);
            $field = "lines.{$n}.partner_id";
            if ($line['partner_id'] === null) {
                if ($control) {
                    $errors[$field] = 'partner_required';
                }

                continue;
            }
            $partner = $partners->get($line['partner_id']);
            if ($partner === null || ($type === JournalEntryType::Manual && ! $partner->is_active)) {
                $errors[$field] = 'validation_failed';
            } elseif (! $control || ! in_array($accountId, [$partner->receivable_account_id, $partner->payable_account_id], true)) {
                $errors[$field] = 'partner_account_mismatch';
            }
        }

        return $errors;
    }
}
