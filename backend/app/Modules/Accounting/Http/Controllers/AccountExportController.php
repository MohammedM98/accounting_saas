<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ExportAccountsRequest;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Queries\AccountTree;
use App\Support\Export\Exporter;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /api/v1/accounts/export of S2-01: the whole chart in tree order with the screen's filters, as
 * an Excel file or a PDF (screens S1, point 2; screens S2, point 2), on accounts.view. S2-01's
 * columns; the balances join with PK-05.
 */
final class AccountExportController extends Controller
{
    public function export(ExportAccountsRequest $request, AccountTree $tree, Exporter $exporter): Response|StreamedResponse
    {
        $this->authorize('export', Account::class);

        $rows = array_map(self::row(...), $tree->export($request->validated()));
        $title = (string) __('export.accounts.title');
        /** @var list<string> $headers */
        $headers = __('export.accounts.headers');
        $name = $title.' '.now('Asia/Hebron')->format('Y-m-d');

        return $request->validated('format') === 'pdf'
            ? $exporter->pdf('print.accounts', ['title' => $title, 'headers' => $headers, 'rows' => $rows], $name)
            : $exporter->xlsx($name, $headers, array_column($rows, 'cells'));
    }

    /**
     * An account as S2-01 shows it: its cells, its level and whether it is a group.
     *
     * @return array{cells: list<string>, level: int, group: bool}
     */
    private static function row(Account $account): array
    {
        $text = fn (string $key) => (string) __("export.accounts.{$key}");

        return ['level' => $account->level, 'group' => $account->is_group, 'cells' => [
            $account->code,
            $account->name_ar,
            $text("types.{$account->type->value}"),
            $text($account->is_group ? 'group' : 'final'),
            $account->currency->code ?? $text('any_currency'),
            $account->system_key === null ? '' : $text("system_keys.{$account->system_key}"),
            $text($account->is_active ? 'active' : 'inactive'),
        ]];
    }
}
