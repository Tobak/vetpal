<?php

namespace Tests\Unit\Http\Middleware;

use App\Exceptions\RecordException;
use App\Http\Middleware\EnsureClinicOwner;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Tests\TestCase;

/**
 * What belongs to the account holder: the money and the clinic's people.
 * A colleague invited into the clinic is turned away from both.
 */
class EnsureClinicOwnerTest extends TestCase
{
    private function pass(?User $user): BaseResponse
    {
        $request = Request::create('/api/user/people');
        $request->setUserResolver(fn () => $user);

        return (new EnsureClinicOwner)->handle($request, fn () => new Response('through'));
    }

    private function user(?int $clinicId): User
    {
        $user = new User;
        $user->id = 9;
        $user->clinic_id = $clinicId;

        return $user;
    }

    public function test_the_account_holder_goes_through(): void
    {
        $this->assertSame('through', $this->pass($this->user(null))->getContent());
    }

    public function test_a_colleague_is_turned_away(): void
    {
        try {
            $this->pass($this->user(7));
            $this->fail('a colleague got through');
        } catch (RecordException $e) {
            $this->assertSame(403, $e->status);
        }
    }

    /** Nobody signed in is nobody's owner either. */
    public function test_a_request_with_no_user_is_turned_away(): void
    {
        $this->expectException(RecordException::class);
        $this->pass(null);
    }
}
