<?php

namespace Database\Factories;

use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Invoice;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A PDF row of the current company on a new sales draft unless given a document (for($doc, 'attachable')),
 * pointing at a random name in the company's folder of the private disk. No file is written: the tests
 * that need one put it there.
 *
 * @extends Factory<Attachment>
 */
class AttachmentFactory extends Factory
{
    protected $model = Attachment::class;

    public function definition(): array
    {
        return ['attachable_type' => 'invoices', 'attachable_id' => Invoice::factory(),
            'path' => fn () => 'tenants/'.app(TenantContext::class)->id().'/attachments/'.Str::random(40).'.pdf',
            'original_name' => 'مرفق.pdf', 'mime_type' => 'application/pdf', 'size' => 1024, 'uploaded_by' => User::factory()];
    }
}
