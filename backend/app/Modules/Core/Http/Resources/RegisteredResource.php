<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * The answer of POST /api/v1/register: the new company and its owner, 201.
 *
 * @mixin User
 */
final class RegisteredResource extends JsonResource
{
    public function __construct(User $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $tenant = $this->tenant ?? throw new LogicException('A registered owner belongs to a company.');

        return [
            'tenant' => ['id' => $tenant->id, 'name' => $tenant->name],
            'user' => ['id' => $this->id, 'name' => $this->name, 'email' => $this->email],
        ];
    }

    public function withResponse(Request $request, JsonResponse $response): void
    {
        $response->setStatusCode(201);
    }
}
