<?php

namespace Tests\Arch\fixtures\posting\Modules\Trade\Services;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\JournalLine as Line;
use Illuminate\Support\Facades\DB;

class InvoicePoster
{
    public function post(): void
    {
        JournalEntry::create(['number' => 1]);
        JournalEntry::query()->where('id', 1)->update(['state' => 'posted']);
        JournalEntry::query()->get()->each(fn (JournalEntry $entry) => $entry->delete());
        (new JournalLine)->save();
        DB::table('journal_lines')->insert(['debit' => '1.0000']);
        DB::statement('delete from journal_entries where id = 1');
        $this->invoice()->journalEntry()->update(['state' => 'reversed']);
        $this->invoice()->journalEntry->delete();
        Line::create([]);
        JournalLine::query()->whereKey(1)->incrementEach(['debit' => 1]);
        JournalEntry::query()->whereKey(1)->first()?->forceDeleteQuietly();
        JournalEntry::query()->firstOrFail()->pushQuietly();
        JournalLine::fillAndInsert([['debit' => '1.0000']]);
    }

    public function invoice(): mixed
    {
        return null;
    }

    /** Reading is allowed. */
    public function read(): void
    {
        JournalEntry::query()->where('state', 'posted')->get();
        DB::select('select * from journal_lines');
    }
}
