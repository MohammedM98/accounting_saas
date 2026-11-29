<?php

namespace App\Support\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;

/**
 * An error the API answers on purpose: a 4xx status, a code of docs/rules.md section 6 and its
 * Arabic message from lang/ar/errors.php, in the shape of conventions C4. Unexpected errors are
 * not ApiExceptions; bootstrap/app.php answers them with the generic 500.
 */
final class ApiException extends RuntimeException
{
    /** The rule's code; Exception::$code is an integer, so it lives here. */
    public readonly string $errorCode;

    /** @param array<string, list<string>> $errors Arabic messages by field */
    public function __construct(string $code, public readonly int $status, public readonly array $errors = [])
    {
        if (! Lang::has('errors.'.$code, 'ar') || $code === 'unexpected' || $status < 400 || $status > 499) {
            throw new LogicException("No API error {$status} {$code} in lang/ar/errors.php.");
        }
        parent::__construct($code);
        $this->errorCode = $code;
    }

    /**
     * A failed validation: validation_failed, or the rule's own code (Amount::CODE) when every
     * failed rule carries the same one.
     */
    public static function fromValidation(ValidationException $e): self
    {
        $codes = [];
        foreach ($e->validator->failed() as $rules) {
            foreach (array_keys($rules) as $rule) {
                $codes[defined($rule.'::CODE') ? constant($rule.'::CODE') : 'validation_failed'] = true;
            }
        }
        $codes = array_keys($codes);

        return new self(count($codes) === 1 ? (string) $codes[0] : 'validation_failed', $e->status, $e->errors());
    }

    /** Laravel calls this to render the exception. A 422 always carries its errors, even none. */
    public function render(): JsonResponse
    {
        $body = ['message' => __('errors.'.$this->errorCode, [], 'ar'), 'code' => $this->errorCode];
        if ($this->errors !== [] || $this->status === 422) {
            $body['errors'] = (object) $this->errors;
        }

        return new JsonResponse($body, $this->status);
    }
}
