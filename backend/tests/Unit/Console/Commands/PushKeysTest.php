<?php

namespace Tests\Unit\Console\Commands;

use Tests\TestCase;

/**
 * `php artisan vetpal:push-keys`.
 *
 * The one thing worth insisting on is what it does **not** do: it prints a
 * key pair and writes it nowhere, because a secret written to a file is a
 * secret in a backup, in an editor's undo history and eventually in a repo
 * (SKILLS §5). And it warns before handing over a second pair, since
 * replacing the public half silently stops every device already subscribed.
 */
class PushKeysTest extends TestCase
{
    public function test_it_prints_the_three_lines_to_put_in_env(): void
    {
        $this->artisan('vetpal:push-keys')
            ->expectsOutputToContain('VAPID_PUBLIC_KEY=')
            ->expectsOutputToContain('VAPID_PRIVATE_KEY=')
            ->expectsOutputToContain('VAPID_SUBJECT=mailto:')
            ->assertSuccessful();
    }

    public function test_it_writes_the_pair_nowhere(): void
    {
        $env = base_path('.env.testing');
        $before = file_exists($env) ? file_get_contents($env) : null;

        $this->artisan('vetpal:push-keys')->assertSuccessful();

        $this->assertSame($before, file_exists($env) ? file_get_contents($env) : null);
        $this->assertSame('', (string) config('webpush.public_key'));
    }

    public function test_replacing_a_pair_that_is_already_there_says_what_it_would_cost(): void
    {
        config(['webpush.public_key' => 'already-configured']);

        $this->artisan('vetpal:push-keys')
            ->expectsOutputToContain('already a key pair')
            ->expectsOutputToContain('stops every device already subscribed')
            ->assertSuccessful();
    }

    public function test_a_fresh_install_is_not_warned_at(): void
    {
        $this->artisan('vetpal:push-keys')
            ->doesntExpectOutputToContain('already a key pair')
            ->assertSuccessful();
    }
}
