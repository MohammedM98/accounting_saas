<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Period;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Settings\SettingKeys;
use App\Support\DocumentSequences;
use App\Support\Exceptions\ApiException;
use App\Support\ReferenceGuard;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The fiscal years of the current company (S2-04, V-05). A year is created under a lock of the
 * company's tenants row, so two creations run one after the other and the overlap check sees a year
 * the other has just made (point for the owner 9); in the same transaction it gets one period per
 * month, named by its month and the calendar year of its start (decision 81), and the seven numbering
 * rows of its name (decision 68). A year is deleted only when no number was given in its series and
 * nothing points at it or its periods (R-12); there is no route that changes a year or a period's dates.
 */
final class FiscalYearService
{
    public function __construct(
        private readonly DocumentSequences $sequences,
        private readonly ReferenceGuard $references,
        private readonly TenantContext $context,
    ) {}

    /**
     * A page of the company's years, newest first unless asked, with the user who closed each.
     *
     * @param  array{page?: int, per_page?: int, sort?: string, filter?: array{status?: string}}  $query
     * @return LengthAwarePaginator<int, FiscalYear>
     */
    public function list(array $query): LengthAwarePaginator
    {
        return FiscalYear::query()->with('closer:id,name')
            ->when($query['filter']['status'] ?? null, fn ($years, string $status) => $years->where('status', $status))
            ->orderBy('start_date', ($query['sort'] ?? '-start_date') === 'start_date' ? 'asc' : 'desc')
            ->paginate(perPage: $query['per_page'] ?? 25, page: $query['page'] ?? 1);
    }

    /**
     * The new-year dialog's defaults (decision 82), over all the company's years: from the day after
     * the latest year's end, or with no year from the latest first day of fiscal_year_start_month on or
     * before today, to the day before the next first day of that month; named by the calendar year of
     * its start, or "start year/end year" when that name is taken. Only a proposal: POST checks again.
     *
     * @return array{name: string, start_date: string, end_date: string}
     */
    public function nextYear(): array
    {
        $month = (int) (TenantSetting::valueOf('fiscal_year_start_month') ?? SettingKeys::DEFAULTS['fiscal_year_start_month']);
        $latestEnd = FiscalYear::query()->max('end_date');
        if (is_string($latestEnd)) {
            $start = CarbonImmutable::parse($latestEnd)->addDay();
        } else {
            $today = CarbonImmutable::parse($this->today());
            $start = $today->setDate($today->year, $month, 1);
            if ($start->greaterThan($today)) {
                $start = $start->subYear();
            }
        }
        $next = $start->setDate($start->year, $month, 1);
        if ($next->lessThanOrEqualTo($start)) {
            $next = $next->addYear();
        }
        $end = $next->subDay();
        $name = (string) $start->year;
        if (FiscalYear::query()->where('name', $name)->exists()) {
            $name = "{$start->year}/{$end->year}";
        }

        return ['name' => $name, 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString()];
    }

    /** @param  array<string, mixed>  $data  name, start_date, end_date, already checked by StoreFiscalYearRequest */
    public function create(array $data): FiscalYear
    {
        try {
            return DB::transaction(function () use ($data): FiscalYear {
                Tenant::query()->lockForUpdate()->findOrFail($this->context->id());
                if (FiscalYear::query()->where('start_date', '<=', $data['end_date'])->where('end_date', '>=', $data['start_date'])->exists()) {
                    throw new ApiException('fiscal_year_overlap', 422, ['start_date' => [__('errors.fiscal_year_overlap', [], 'ar')]]);
                }
                $year = FiscalYear::create(Arr::only($data, ['name', 'start_date', 'end_date']));

                $last = CarbonImmutable::parse($year->end_date->toDateString());
                $month = CarbonImmutable::parse($year->start_date->toDateString());
                for ($number = 1; $month->lessThanOrEqualTo($last); $number++, $month = $month->addMonthNoOverflow()) {
                    Period::create(['fiscal_year_id' => $year->id, 'number' => $number, 'name' => self::monthName($month->month).' '.$month->year,
                        'start_date' => $month->toDateString(), 'end_date' => $month->endOfMonth()->toDateString()]);
                }
                $this->sequences->createForYear($year->name);

                return $year->load('periods');
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two saves of one name at once both pass the form's check; the unique key refuses the second as the form would.
            if (! str_contains($e->getMessage(), 'fiscal_years_tenant_id_name_unique')) {
                throw $e;
            }
            throw new ApiException('validation_failed', 422, ['name' => [__('validation.unique', ['attribute' => 'name'])]]);
        }
    }

    /**
     * Refused with has_history when a number was given in the year's series or a row points at one of
     * its periods; else its sequences and periods go, then the year once nothing else points at it.
     * The year, its periods and its sequences are locked first (the locks PostingService takes), so no
     * number or entry arrives between the checks and the deletes.
     */
    public function delete(FiscalYear $year): void
    {
        DB::transaction(function () use ($year): void {
            $year = FiscalYear::query()->lockForUpdate()->findOrFail($year->id);
            $periods = Period::query()->where('fiscal_year_id', $year->id)->orderBy('number')->lockForUpdate()->get();
            $sequences = DocumentSequence::query()->where('series', $year->name)->orderBy('id')->lockForUpdate()->get();
            if ($sequences->contains(fn (DocumentSequence $sequence) => $sequence->next_number > 1)) {
                throw new ApiException('has_history', 409);
            }
            $periods->each(fn (Period $period) => $this->references->assertUnused($period));

            $sequences->each(fn (DocumentSequence $sequence) => $sequence->delete());
            $periods->each(fn (Period $period) => $period->delete());
            // Its own periods pointed at it; with them gone, what the guard finds is history (PK-05's closing entry).
            $this->references->assertUnused($year);
            $year->delete();
        });
    }

    /** Today's date in the company's time zone, Y-m-d. */
    public function today(): string
    {
        return CarbonImmutable::now(Tenant::query()->findOrFail($this->context->id())->timezone)->toDateString();
    }

    private static function monthName(int $month): string
    {
        $names = trans('months', [], 'ar');

        return is_array($names) && is_string($names[$month] ?? null) ? $names[$month] : throw new \LogicException("No month {$month} in lang/ar/months.php.");
    }
}
