<?php

namespace Tests\Feature\Seeders;

use App\Models\User;
use Database\Seeders\ForumWelcomeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The administrator's welcome in every forum [338]: one post in each
 * language's Welcome board, signed as VetPal's own, and never twice.
 */
class ForumWelcomeSeederTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $email = 'admin@example.com'): User
    {
        $admin = User::factory()->create(['email' => $email, 'name' => 'Διαχειριστής']);
        $admin->is_admin = true;
        $admin->save();

        return $admin;
    }

    public function test_every_language_gets_its_welcome_signed_by_the_administrator(): void
    {
        $admin = $this->admin();

        $this->seed(ForumWelcomeSeeder::class);

        $posts = DB::table('forum_posts')->orderBy('lang')->get();
        $this->assertSame(['el', 'en', 'es', 'it'], $posts->pluck('lang')->all());
        foreach ($posts as $post) {
            $this->assertSame('welcome', $post->board);
            $this->assertSame((int) $admin->id, (int) $post->author_id);
            // The role and not the account's name, so every forum can translate it [339].
            $this->assertSame('Administrator', $post->author_name);
            $this->assertSame('VetPal', $post->clinic_name);
            $this->assertSame(1, (int) $post->staff);
            $this->assertSame(ForumWelcomeSeeder::WELCOME[$post->lang][0], $post->title);
        }
    }

    /** A second run writes nothing; a welcome deleted from one forum comes back to that one only. */
    public function test_it_can_be_run_again(): void
    {
        $this->admin();
        $this->seed(ForumWelcomeSeeder::class);
        $this->seed(ForumWelcomeSeeder::class);
        $this->assertSame(4, DB::table('forum_posts')->count());

        DB::table('forum_posts')->where('lang', 'it')->delete();
        $this->seed(ForumWelcomeSeeder::class);
        $this->assertSame(4, DB::table('forum_posts')->count());
        $this->assertSame(1, DB::table('forum_posts')->where('lang', 'it')->count());
    }

    /** The account ADMIN_EMAIL names is the one who signs, where there are several. */
    public function test_the_configured_administrator_signs_it(): void
    {
        $this->admin('first@example.com');
        $named = $this->admin('named@example.com');
        config(['app.admin_email' => 'named@example.com']);

        $this->seed(ForumWelcomeSeeder::class);

        $this->assertSame([(int) $named->id], DB::table('forum_posts')->distinct()->pluck('author_id')->map(fn ($id) => (int) $id)->all());
    }

    /** With no administrator it stops, rather than signing with somebody else's name. */
    public function test_without_an_administrator_nothing_is_written(): void
    {
        User::factory()->create(['email' => 'vet@example.com']);

        try {
            $this->seed(ForumWelcomeSeeder::class);
            $this->fail('Wrote a welcome with nobody to sign it.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no administrator', $e->getMessage());
        }
        $this->assertSame(0, DB::table('forum_posts')->count());
    }
}
