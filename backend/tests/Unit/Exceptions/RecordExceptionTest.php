<?php

namespace Tests\Unit\Exceptions;

use App\Exceptions\RecordException;
use Tests\TestCase;

class RecordExceptionTest extends TestCase
{
    public function test_keeps_all_messages_and_defaults_to_422(): void
    {
        $e = new RecordException(['first problem', 'second problem']);
        $this->assertSame(['first problem', 'second problem'], $e->errors);
        $this->assertSame(422, $e->status);
        $this->assertSame('first problem', $e->getMessage());
    }

    public function test_not_found_is_a_translated_404(): void
    {
        app()->setLocale('en');
        $this->assertSame(404, RecordException::notFound()->status);
        $this->assertSame(['Record not found.'], RecordException::notFound()->errors);
        app()->setLocale('el');
        $this->assertSame(['Η εγγραφή δεν βρέθηκε.'], RecordException::notFound()->errors);
    }

    public function test_renders_as_json_with_message_and_errors(): void
    {
        $response = (new RecordException(['blocked'], 409))->render();
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(['message' => 'blocked', 'errors' => ['blocked']], $response->getData(true));
    }

    public function test_renders_even_without_messages(): void
    {
        $this->assertSame(['message' => '', 'errors' => []], (new RecordException([]))->render()->getData(true));
    }
}
