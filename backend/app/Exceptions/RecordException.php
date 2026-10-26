<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A record operation that can't be done, with user-facing messages:
 * invalid data (422), unknown record (404) or blocked by related records (409).
 * Rendered as JSON {message, errors}, so controllers don't need to catch it.
 */
class RecordException extends RuntimeException
{
    /** @param string[] $errors */
    public function __construct(public readonly array $errors, public readonly int $status = 422)
    {
        parent::__construct($errors[0] ?? '');
    }

    public static function notFound(): self
    {
        return new self([__('Record not found.')], 404);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->errors[0] ?? '', 'errors' => $this->errors], $this->status);
    }
}
