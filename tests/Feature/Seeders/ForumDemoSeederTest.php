<?php

namespace Tests\Feature\Seeders;

use App\Models\ForumBoard;
use App\Models\ForumPost;
use App\Models\ForumThread;
use Carbon\Carbon;
use Database\Seeders\AccessibilityFlowSeeder;
use Database\Seeders\ForumDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The forum demo data has to look like a forum someone used. The v1.0 bug bash found posts dated hours in the future (each reply was
 * put up to four hours after the one before, counting forward from a start that could be today) and two boards called "Announcements"
 * when the accessibility fixtures were seeded after it.
 */
class ForumDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function nothing_is_dated_in_the_future(): void
    {
        Carbon::setTestNow('2026-12-21 12:00:00');

        // The replies' gaps are random: a few runs make a long thread start late in its window more than once.
        for ($run = 0; $run < 3; $run++) {
            $this->seed(ForumDemoSeeder::class);

            $now = Carbon::now();

            $this->assertSame(0, ForumPost::query()->where('created_at', '>', $now)->count(), 'a post is dated in the future');
            $this->assertSame(0, ForumThread::query()->where('created_at', '>', $now)->count(), 'a thread is dated in the future');
            $this->assertSame(0, ForumThread::query()->where('last_posted_at', '>', $now)->count(), 'a last reply is dated in the future');
        }

        // Still a spread of dates, not everything at once.
        $this->assertGreaterThan(1, ForumThread::query()->distinct()->count('created_at'));
    }

    #[Test]
    public function a_thread_starts_with_its_first_post_and_ends_with_its_last(): void
    {
        $this->seed(ForumDemoSeeder::class);

        foreach (ForumThread::query()->with('posts')->get() as $thread) {
            $posts = $thread->posts->sortBy('created_at');

            $this->assertTrue($thread->created_at->equalTo($posts->first()->created_at), "thread {$thread->id} starts with its first post");
            $this->assertTrue($thread->last_posted_at->equalTo($posts->last()->created_at), "thread {$thread->id} ends with its last post");
        }
    }

    #[Test]
    public function there_is_one_announcements_board_whichever_seeder_runs_last(): void
    {
        $this->seed(ForumDemoSeeder::class);
        $this->seed(AccessibilityFlowSeeder::class);

        $this->assertSame(1, ForumBoard::query()->where('title', 'Announcements')->count());

        // The fixture's thread is where the browser suites look for it.
        $board = ForumBoard::query()->where('slug', 'announcements')->sole();
        $this->assertTrue($board->threads()->where('slug', 'welcome')->exists());
    }

    #[Test]
    public function the_demo_board_addresses_have_no_random_ending(): void
    {
        $this->seed(ForumDemoSeeder::class);

        $this->assertEqualsCanonicalizing(
            ['announcements', 'general-discussion', 'help-desk', 'feature-requests'],
            ForumBoard::query()->pluck('slug')->all(),
        );
    }
}
