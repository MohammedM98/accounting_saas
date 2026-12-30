<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\Attachment;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use App\Support\Uploads\FileCheck;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The files of a document (SB-09; docs/packages/PK-07.md section 1; decisions 104 and 161): PDF, JPEG or PNG by their
 * content, on the private disk under tenants/{id}/attachments/ with a random name that leaves the server nowhere, added to a
 * draft and to a booked document, deleted from a draft only. Each change locks the document's row first and reads its files
 * after it. A file is written before its row and removed after the row's delete has committed, so a process killed or a
 * connection lost between the two leaves at most a file with no row, which no route reaches.
 */
final class AttachmentService
{
    use DetectsLostConnections;

    public const MAX_FILES = 10;

    /** How many times a write runs when a deadlock rolls it back. */
    private const ATTEMPTS = 3;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * The documents that take files, by type (config/attachables.php).
     *
     * @return array<string, array{model: class-string<Model>, view: string, create: string, not_draft: string}>
     */
    public static function types(): array
    {
        /** @var array<string, array{model: class-string<Model>, view: string, create: string, not_draft: string}> $types */
        $types = config('attachables');

        return $types;
    }

    /** The document $id of $type in the company; another company's is not found, as one that does not exist (R-08). */
    public function document(string $type, int $id): Model
    {
        return self::types()[$type]['model']::query()->findOrFail($id);
    }

    /** @return Collection<int, Attachment> $document's files with who uploaded them, oldest first; at most MAX_FILES, so not paged */
    public function list(Model $document): Collection
    {
        return self::of($document)->with('uploadedBy:id,name')->orderBy('id')->get();
    }

    /** Stores $file on $document, a draft or a booked one: it adds evidence and changes no amount. */
    public function store(Model $document, UploadedFile $file): Attachment
    {
        $extension = FileCheck::extension($file, FileCheck::ATTACHMENTS) ?? throw FileCheck::invalid();
        [$folder, $name] = ["tenants/{$this->context->id()}/attachments", Str::random(40).".{$extension}"];
        $path = "{$folder}/{$name}";

        try {
            if (Storage::disk('private')->putFileAs($folder, $file, $name) === false) {
                throw new RuntimeException('The attachment could not be written to the private disk.');
            }

            return DB::transaction(function () use ($document, $file, $path, $extension): Attachment {
                $locked = self::lock($document->getMorphClass(), (int) $document->getKey());
                if (self::of($locked)->count() >= self::MAX_FILES) {
                    throw new ApiException('validation_failed', 422, ['file' => [__('errors.attachments_full', [], 'ar')]]);
                }
                $attachment = new Attachment(['attachable_type' => $locked->getMorphClass(), 'attachable_id' => $locked->getKey(), 'path' => $path,
                    'original_name' => self::cleanName($file->getClientOriginalName()) ?? self::unnamed().".{$extension}",
                    'mime_type' => array_search($extension, FileCheck::ATTACHMENTS, true), 'size' => $file->getSize()]);
                $attachment->uploaded_by = (int) Auth::id();
                $attachment->save();

                return $attachment;
            }, self::ATTEMPTS);
        } catch (Throwable $e) {
            // A connection lost at the commit may have saved the row, so its file stays: a row never points at nothing.
            // Asked of the driver's own error: a QueryException's message holds the row's values, the user's file name among them.
            if (! $this->causedByLostConnection($e instanceof QueryException ? $e->getPrevious() ?? $e : $e)) {
                Storage::disk('private')->delete($path);
            }

            // Nor does that message go to the log: the path is in it.
            throw $e instanceof QueryException ? new RuntimeException('The attachment row could not be saved: '.json_encode(array_slice($e->errorInfo ?? [], 0, 2))) : $e;
        }
    }

    /** $attachment as a download, never shown in the browser (decision 104); a file missing from the disk is not found. */
    public function stream(Attachment $attachment): StreamedResponse
    {
        $stream = Storage::disk($attachment->disk)->readStream($attachment->path);
        if ($stream === null) {
            Log::error('The file of an attachment could not be read from its disk.', ['attachment' => $attachment->id]);
            throw new ApiException('not_found', 404);
        }
        $extension = FileCheck::ATTACHMENTS[$attachment->mime_type];
        $stem = (string) preg_replace('/\.[^.\s]*\z/u', '', $attachment->original_name);
        // 600 bytes hold any 255 Arabic letters, and keep the header, percent-encoded, under the 4 KB nginx reads from PHP.
        $name = (self::cleanName(mb_strcut($stem, 0, 600)) ?? self::unnamed()).".{$extension}";

        return new StreamedResponse(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, ['Content-Type' => $attachment->mime_type, 'Content-Length' => (string) $attachment->size, 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, "attachment.{$extension}")]);
    }

    /** Deletes $attachment while its document is a draft: a booked document keeps its evidence (R-12). */
    public function delete(Attachment $attachment): void
    {
        DB::transaction(function () use ($attachment): void {
            $document = self::lock($attachment->attachable_type, $attachment->attachable_id);
            $locked = self::of($document)->findOrFail($attachment->id);
            if ($document->getRawOriginal('status') !== 'draft') {
                throw new ApiException(self::types()[$attachment->attachable_type]['not_draft'], 409);
            }
            self::remove($locked);
        }, self::ATTEMPTS);
    }

    /** Deletes the files of $draft, which its service has locked and deletes in the same transaction. */
    public function purge(Model $draft): void
    {
        self::of($draft)->get()->each(self::remove(...));
    }

    /** The row now, through its model (R-11); the file once the transaction has committed, so a rollback loses nothing. */
    private static function remove(Attachment $attachment): void
    {
        $attachment->delete();
        DB::afterCommit(function () use ($attachment): void {
            if (! Storage::disk($attachment->disk)->delete($attachment->path)) {
                Log::error('The file of a deleted attachment could not be removed from its disk.', ['attachment' => $attachment->id]);
            }
        });
    }

    /**
     * The document's row, read again under its lock and nothing else locked (decision 94, step 2). It is the first query of
     * its transaction, so the plain reads after it see what another upload or a posting has committed.
     */
    private static function lock(string $type, int $id): Model
    {
        return self::types()[$type]['model']::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /** @return Builder<Attachment> */
    private static function of(Model $document): Builder
    {
        return Attachment::query()->where('attachable_type', $document->getMorphClass())->where('attachable_id', $document->getKey());
    }

    /**
     * The name a user may see (decision 104): what follows the last / or \, without control, direction and line-separator
     * characters, at most 255 characters; null when nothing but spaces and dots is left.
     */
    private static function cleanName(string $name): ?string
    {
        $name = (string) preg_replace('~^.*[/\\\\]~su', '', mb_scrub($name, 'UTF-8'));
        $name = mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', $name)), 0, 255);

        return preg_match('/[^\s.]/u', $name) === 1 ? $name : null;
    }

    private static function unnamed(): string
    {
        return __('attachments.unnamed', [], 'ar');
    }
}
