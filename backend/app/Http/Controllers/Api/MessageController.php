<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MessageService;
use App\Support\HumanCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Messages to whoever runs VetPal (App\Services\MessageService):
 *   GET  /contact/check                                        a small "are you human?" question for it (App\Support\HumanCheck)
 *   POST /contact   {name, email, phone?, message, check_token, check_answer, website}
 *                                                              the landing page's form, no account ("website": a trap for bots)
 *   GET  /support                                              the signed-in account's messages and the answers
 *   POST /support   {category, message, name?, phone?, page?, app_version?}   from inside the app
 */
class MessageController extends Controller
{
    public function __construct(private MessageService $messages) {}

    public function check(): JsonResponse
    {
        return response()->json(HumanCheck::make());
    }

    public function contact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9]*$/'],
            'message' => ['required', 'string', 'max:5000'],
        ]);
        // After the fields: a typo in the email doesn't use up a question already answered.
        if (! HumanCheck::passes((string) $request->input('check_token'), (string) $request->input('check_answer'))) {
            return response()->json(['message' => __('The answer to the check is not right: try the new question.'),
                'errors' => ['check_answer' => [__('The answer to the check is not right: try the new question.')]]], 422);
        }
        // A field people don't see: filled in, it was a bot. It is told all went well, and nothing is kept.
        if (trim((string) $request->input('website')) === '') {
            $this->messages->fromLanding($data['name'], $data['email'], $data['phone'] ?? null, $data['message']);
        }

        return response()->json(['message' => __('Thank you! We\'ll get back to you soon.')], 201);
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->messages->ownedBy($request->user()->clinicId()), 'categories' => MessageService::CATEGORIES]);
    }

    public function store(Request $request): JsonResponse
    {
        $text = fn (string $key) => is_string($v = $request->input($key)) ? $v : '';
        $request->validate(['name' => ['nullable', 'string', 'max:100'], 'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9]*$/']]);
        $message = $this->messages->fromApp($request->user()->clinicId(), $text('category'), $text('message'),
            $text('page'), $request->userAgent(), $text('app_version'), $text('name'), $text('phone'));

        return response()->json(['message' => __('Thank you! Your message was sent.'), 'data' => $message], 201);
    }
}
