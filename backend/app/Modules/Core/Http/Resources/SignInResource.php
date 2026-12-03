<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Services\SignInResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The answer of POST /api/v1/login: whether the two-factor code is still asked for. */
final class SignInResource extends JsonResource
{
    public function __construct(SignInResult $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        assert($this->resource instanceof SignInResult);

        return ['two_factor' => $this->resource->twoFactor];
    }
}
