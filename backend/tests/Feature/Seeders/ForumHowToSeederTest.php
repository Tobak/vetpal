<?php

namespace Tests\Feature\Seeders;

use App\Models\User;
use App\Services\ForumService;
use Database\Seeders\ForumHowToSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * How the most important things are done, in every forum: five posts in each
 * language's «Using VetPal» board, signed as VetPal's own, in reading order,
 * and never twice.
 */
class ForumHowToSeederTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $email = 'admin@example.com'): User
    {
        $admin = User::factory()->create(['email' => $email, 'name' => 'Διαχειριστής']);
        $admin->is_admin = true;
        $admin->save();

        return $admin;
    }

    public function test_every_language_gets_its_five_how_tos_signed_by_the_administrator(): void
    {
        $admin = $this->admin();

        $this->seed(ForumHowToSeeder::class);

        $posts = DB::table('forum_posts')->get();
        $this->assertCount(4 * 5, $posts);
        foreach (['el', 'en', 'es', 'it'] as $lang) {
            $this->assertSame(5, DB::table('forum_posts')->where('lang', $lang)->count(), "five in $lang");
        }
        foreach ($posts as $post) {
            $this->assertSame('usage', $post->board);
            $this->assertSame((int) $admin->id, (int) $post->author_id);
            // The role and not the account's name, so every forum can translate it [339].
            $this->assertSame('Administrator', $post->author_name);
            $this->assertSame('VetPal', $post->clinic_name);
            $this->assertSame(1, (int) $post->staff);
        }
    }

    /** Every one of them is a title and a body of the lengths the forum's own form allows. */
    public function test_the_guides_are_within_what_a_post_may_be(): void
    {
        $this->assertSame(['el', 'en', 'es', 'it'], array_keys(ForumHowToSeeder::GUIDES));
        foreach (ForumHowToSeeder::GUIDES as $lang => $guides) {
            $this->assertCount(5, $guides, "$lang has not got five");
            foreach ($guides as [$title, $body]) {
                $this->assertNotSame('', trim($title));
                $this->assertLessThanOrEqual(ForumService::TITLE_LENGTH, mb_strlen($title), $title);
                $this->assertStringNotContainsString("\n", $title);
                $this->assertLessThanOrEqual(ForumService::BODY_LENGTH, mb_strlen($body), $title);
                $this->assertStringContainsString("\n", $body); // steps, one to a line
            }
        }
    }

    /**
     * The board lists them in the order they are written here: they are
     * written last-first for exactly that (`Concerns\WritesStaffPosts`), so
     * the clinic reads them as the day runs.
     */
    public function test_a_board_lists_them_in_reading_order(): void
    {
        $admin = $this->admin();
        $this->seed(ForumHowToSeeder::class);

        foreach (ForumHowToSeeder::GUIDES as $lang => $guides) {
            $listed = array_column($this->app->make(ForumService::class)->board($admin, 'usage', $lang)['posts'], 'title');
            $this->assertSame(array_column($guides, 0), $listed, "out of order in $lang");
        }
    }

    /** A second run writes nothing; one deleted from a forum comes back to that one only. */
    public function test_it_can_be_run_again(): void
    {
        $this->admin();
        $this->seed(ForumHowToSeeder::class);
        $this->seed(ForumHowToSeeder::class);
        $this->assertSame(20, DB::table('forum_posts')->count());

        [$title] = ForumHowToSeeder::GUIDES['it'][2];
        DB::table('forum_posts')->where('lang', 'it')->where('title', $title)->delete();
        $this->seed(ForumHowToSeeder::class);
        $this->assertSame(20, DB::table('forum_posts')->count());
        $this->assertSame(5, DB::table('forum_posts')->where('lang', 'it')->count());
        $this->assertSame(1, DB::table('forum_posts')->where('title', $title)->count());
    }

    /** The account ADMIN_EMAIL names is the one who signs, where there are several. */
    public function test_the_configured_administrator_signs_them(): void
    {
        $this->admin('first@example.com');
        $named = $this->admin('named@example.com');
        config(['app.admin_email' => 'named@example.com']);

        $this->seed(ForumHowToSeeder::class);

        $this->assertSame([(int) $named->id], DB::table('forum_posts')->distinct()->pluck('author_id')->map(fn ($id) => (int) $id)->all());
    }

    /** With no administrator it stops, rather than signing with somebody else's name. */
    public function test_without_an_administrator_nothing_is_written(): void
    {
        User::factory()->create(['email' => 'vet@example.com']);

        try {
            $this->seed(ForumHowToSeeder::class);
            $this->fail('Wrote a how-to with nobody to sign it.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no administrator', $e->getMessage());
        }
        $this->assertSame(0, DB::table('forum_posts')->count());
    }
}
