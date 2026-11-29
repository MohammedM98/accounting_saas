<?php

namespace Tests\Arch\fixtures\posting\Modules\Accounting\Services;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use Illuminate\Support\Facades\DB;

class PostingService
{
    public function post(): void
    {
        JournalEntry::create(['number' => 1]);
        JournalEntry::query()->where('id', 1)->update(['state' => 'posted']);
        JournalEntry::query()->get()->each(fn (JournalEntry $entry) => $entry->delete());
        (new JournalLine)->save();
        DB::table('journal_lines')->insert(['debit' => '1.0000']);
        DB::statement('delete from journal_entries where id = 1');
    }

    /** Reading is allowed. */
    public function read(): void
    {
        JournalEntry::query()->where('state', 'posted')->get();
        DB::select('select * from journal_lines');
    }
}
