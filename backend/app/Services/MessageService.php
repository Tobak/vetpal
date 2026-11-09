<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Repositories\MessageRepository;

/**
 * Messages to whoever runs VetPal. From the app: an account's suggestions,
 * problems and questions, with the page and browser they were sent from;
 * the account sees its own and the answers. From the landing page: anyone's
 * contact form. Nothing is emailed — the administration pages list them,
 * unread, read or answered.
 */
class MessageService
{
    public const CATEGORIES = ['suggestion', 'problem', 'question', 'account', 'other'];

    public const SOURCES = ['app', 'landing'];

    private const MAX_MESSAGE = 5000;

    public function __construct(private MessageRepository $messages) {}

    /** From inside the app; a name and a phone to call back on, if given. */
    public function fromApp(int $userId, string $category, string $message, ?string $page, ?string $userAgent, ?string $version,
        ?string $name = null, ?string $phone = null): array
    {
        if (! in_array($category, self::CATEGORIES, true)) {
            throw new RecordException([__('Choose what the message is about.')]);
        }
        $id = $this->messages->insert([
            'source' => 'app', 'user_id' => $userId, 'category' => $category, 'message' => $this->text($message),
            'name' => self::cut($name, 100), 'phone' => self::cut($phone, 30),
            'page' => self::cut($page, 255), 'user_agent' => self::cut($userAgent, 255), 'app_version' => self::cut($version, 20),
        ]);

        return (array) $this->messages->find($id);
    }

    /** From the landing page's contact form (no account). */
    public function fromLanding(string $name, string $email, ?string $phone, string $message): void
    {
        $this->messages->insert([
            'source' => 'landing', 'name' => self::cut($name, 100), 'email' => self::cut($email, 255),
            'phone' => self::cut($phone, 30), 'message' => $this->text($message),
        ]);
    }

    /** An account's own messages and the answers. */
    public function ownedBy(int $userId): array
    {
        return $this->messages->ownedBy($userId);
    }

    /**
     * How many are unread, per source: what the panel's Messages link is badged
     * with, read by its shell along with everything else it needs once.
     *
     * @return array<string, int>
     */
    public function unreadBySource(): array
    {
        return $this->messages->unreadBySource();
    }

    /**
     * For the administration pages: a page of messages, narrowed by source (null
     * for both of them, which is how the panel reads them in one list), status
     * and a word typed into its search box.
     *
     * @param  array<string, mixed>  $filters
     */
    public function list(?string $source, ?string $status, array $filters = []): array
    {
        if (($source !== null && ! in_array($source, self::SOURCES, true))
            || ($status !== null && ! in_array($status, MessageRepository::STATUSES, true))) {
            throw new RecordException([__(':field: invalid value', ['field' => 'source/status'])]);
        }
        $q = is_string($filters['q'] ?? null) ? $filters['q'] : null;

        return $this->messages->list($source, $status, $q, (int) ($filters['offset'] ?? 0), (int) ($filters['limit'] ?? 50))
            + ['unread' => $this->messages->unreadBySource()];
    }

    /**
     * Mark a message unread, read or answered; an answer (shown to the account in the app)
     * marks it answered.
     */
    public function update(int $id, ?string $status, ?string $reply): array
    {
        $message = $this->messages->find($id) ?? throw RecordException::notFound();
        $values = [];
        if ($reply !== null && trim($reply) !== '') {
            $values = ['reply' => $this->text($reply), 'replied_at' => now(), 'status' => 'answered'];
        }
        if ($status !== null) {
            if (! in_array($status, MessageRepository::STATUSES, true)) {
                throw new RecordException([__(':field: invalid value', ['field' => 'status'])]);
            }
            $values['status'] = $status;
        }
        if ($values) {
            $this->messages->update($message->id, $values);
        }

        return (array) $this->messages->find($message->id);
    }

    private function text(string $message): string
    {
        $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message) ?? '');
        if ($text === '') {
            throw new RecordException([__('Write a message.')]);
        }
        if (mb_strlen($text) > self::MAX_MESSAGE) {
            throw new RecordException([__('The message is longer than :max characters.', ['max' => self::MAX_MESSAGE])]);
        }

        return $text;
    }

    private static function cut(?string $value, int $max): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === null || $value === '' ? null : mb_substr($value, 0, $max);
    }
}
