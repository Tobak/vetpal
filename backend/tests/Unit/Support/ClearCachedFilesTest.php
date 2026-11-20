<?php

namespace Tests\Unit\Support;

use App\Support\ClearCachedFiles;
use Illuminate\Http\JsonResponse;
use PHPUnit\Framework\TestCase;

/** Signing in or out drops what the browser kept of the last reader's files. */
class ClearCachedFilesTest extends TestCase
{
    public function test_the_cache_and_nothing_else_is_cleared_and_the_response_is_kept(): void
    {
        $response = new JsonResponse(['user' => 1], 201);

        $this->assertSame($response, ClearCachedFiles::on($response));
        $this->assertSame('"cache"', $response->headers->get('Clear-Site-Data'));
        $this->assertSame(201, $response->getStatusCode());
    }
}
