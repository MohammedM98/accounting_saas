<?php

namespace App\Support\Uploads;

use App\Support\Exceptions\ApiException;
use Closure;
use finfo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * SB-09: an upload is a file whose type is detected from its content, never from its name or the
 * type the browser sends, and at most 5 MB (rules section 7, point 17). Refused with 422
 * file_invalid on the field. The logo takes PNG and JPEG; PK-07 adds PDF for attachments.
 */
final class FileCheck implements ValidationRule
{
    public const CODE = 'file_invalid';

    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Detected type => the extension the file is stored with. */
    public const IMAGES = ['image/png' => 'png', 'image/jpeg' => 'jpg'];

    /** Runs on a missing field too, so no file is file_invalid, not another code. */
    public bool $implicit = true;

    /** @param  array<string, string>  $types  detected type => extension */
    public function __construct(private readonly array $types = self::IMAGES) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || self::extension($value, $this->types) === null) {
            $fail('errors.'.self::CODE)->translate();
        }
    }

    /** The refusal of SB-09: 422 file_invalid on the field file. */
    public static function invalid(): ApiException
    {
        return new ApiException(self::CODE, 422, ['file' => [__('errors.'.self::CODE, [], 'ar')]]);
    }

    /**
     * The extension of $file's type detected from its content, or null when it is not one of
     * $types, is over 5 MB or did not arrive whole.
     *
     * @param  array<string, string>  $types  detected type => extension
     */
    public static function extension(UploadedFile $file, array $types): ?string
    {
        $path = $file->getRealPath();
        if (! $file->isValid() || $path === false || filesize($path) > self::MAX_BYTES) {
            return null;
        }

        return $types[(string) (new finfo(FILEINFO_MIME_TYPE))->file($path)] ?? null;
    }
}
