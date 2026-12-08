<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use App\Support\Uploads\FileCheck;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The company logo of S1-12 (SB-09; screens S1, point 19): a PNG or JPEG on the private disk under
 * tenants/{id}/ with a random name, its path in the setting logo_path. It is served only by
 * GET /api/v1/settings/logo, never from a public or signed URL, and at most MAX_SIDE pixels on either side (decision 78). Each change locks the company's
 * row, as a save of the settings does, and goes through the model, so the audit log gets one row
 * for the key (R-11). A file is removed only after the change that drops it has committed.
 */
final class LogoService
{
    /** The private disk: no URL and no /storage route (config/filesystems.php). */
    private const DISK = 'local';

    /** The most pixels a logo may have on either side (decision 78): every preview and print decodes it. */
    public const MAX_SIDE = 4096;

    public function __construct(private readonly TenantContext $context) {}

    /** Stores $file as the company's logo in place of the old one, and answers its URL. */
    public function store(UploadedFile $file): string
    {
        $extension = FileCheck::extension($file, FileCheck::IMAGES) ?? throw FileCheck::invalid();
        FileCheck::fits($file, self::MAX_SIDE) || throw FileCheck::invalid();
        $path = $this->disk()->putFileAs("tenants/{$this->context->id()}", $file, Str::random(40).".{$extension}");
        if ($path === false) {
            throw new \RuntimeException('The logo could not be written to the private disk.');
        }

        try {
            $old = $this->replace($path);
        } catch (Throwable $e) {
            $this->disk()->delete($path);

            throw $e;
        }
        if ($old !== null) {
            $this->disk()->delete($old);
        }

        return SettingsService::LOGO_URL;
    }

    /** Removes the company's logo; nothing to do when it has none. */
    public function delete(): void
    {
        $old = $this->replace(null);
        if ($old !== null) {
            $this->disk()->delete($old);
        }
    }

    /**
     * The company's logo: its content type, its bytes and its stored path; null when it has none.
     * Read by stream() and by the print frame of Exporter, which embeds it.
     *
     * @return array{type: string, content: string, path: string}|null
     */
    public function file(): ?array
    {
        $path = TenantSetting::valueOf('logo_path');
        $type = is_string($path) ? array_search(pathinfo($path, PATHINFO_EXTENSION), FileCheck::IMAGES, true) : false;
        $content = $type === false ? null : $this->disk()->get((string) $path);

        return $content === null ? null : ['type' => (string) $type, 'content' => $content, 'path' => (string) $path];
    }

    /** The company's logo with its content type; 404 not_found when it has none. */
    public function stream(): Response
    {
        $logo = $this->file() ?? throw new ApiException('not_found', 404);

        // private: the logo is the company's, never kept by a shared cache; no-cache with an ETag (the file's random
        // name, new at each upload): the browser asks again each time and gets 304 while the logo is the same.
        $response = new Response($logo['content'], 200, ['Content-Type' => $logo['type'], 'Cache-Control' => 'private, no-cache',
            'Content-Disposition' => 'inline']);
        $response->setEtag(pathinfo($logo['path'], PATHINFO_FILENAME));
        $response->isNotModified(app('request'));

        return $response;
    }

    /** Sets logo_path to $path (null: none) under the company's lock, and answers the old path. */
    private function replace(?string $path): ?string
    {
        return DB::transaction(function () use ($path): ?string {
            Tenant::query()->lockForUpdate()->findOrFail($this->context->id());
            $row = TenantSetting::query()->where('key', 'logo_path')->first();
            $old = $row?->value;
            if ($row !== null) {
                $row->update(['value' => $path]);
            } elseif ($path !== null) {
                TenantSetting::create(['key' => 'logo_path', 'value' => $path]);
            }

            return is_string($old) ? $old : null;
        });
    }

    private function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }
}
