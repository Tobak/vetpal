<?php

namespace Database\Seeders\Concerns;

use App\Models\User;
use App\Repositories\ForumRepository;
use App\Services\ForumService;
use RuntimeException;

/**
 * What VetPal itself writes in the forum [338]: who signs it, and the write
 * that can be run again. Shared by `ForumWelcomeSeeder` and `ForumHowToSeeder`,
 * which differ only in the board and in the words.
 *
 * Everything goes through `ForumService::write`, so the lengths, the signing
 * («Administrator · VetPal») and the language are exactly what the forum's own
 * form would have given it, and nothing here knows how a post is stored.
 */
trait WritesStaffPosts
{
    /**
     * A board's posts, in every language that has not got them yet.
     *
     * Each language's posts are given in **reading order** and written from
     * the last to the first: a board is listed by what was last touched and
     * then by the newest id (`ForumRepository::posts`), and all of these are
     * written in the same second, so the one written last is the one read
     * first.
     *
     * Idempotent by `ForumRepository::hasStaffPost` — same title, board,
     * language, by one of ours — so a second run writes nothing, and a post
     * deleted from one forum comes back to that one only.
     *
     * @param  array<string, array<int, array{0: string, 1: string}>>  $byLang  [lang => [[title, body], …]]
     * @return array{0: int, 1: int} how many were written, how many were there already
     */
    protected function writeStaffPosts(ForumService $forum, ForumRepository $posts, User $admin, string $board, array $byLang): array
    {
        $written = 0;
        $already = 0;
        foreach ($byLang as $lang => $language) {
            foreach (array_reverse($language) as [$title, $body]) {
                if ($posts->hasStaffPost($board, $lang, $title)) {
                    $already++;

                    continue;
                }
                $forum->write($admin, $board, $lang, $title, $body);
                $written++;
            }
        }

        return [$written, $already];
    }

    /**
     * The account `ADMIN_EMAIL` names, or else the first one marked as an
     * administrator; with neither it stops rather than signing with somebody
     * else's name.
     */
    protected function administrator(): User
    {
        $named = User::where('email', config('app.admin_email'))->where('is_admin', true)->first();

        return $named
            ?? User::where('is_admin', true)->orderBy('id')->first()
            ?? throw new RuntimeException(static::class.': there is no administrator to sign what VetPal posts.');
    }
}
