<?php

namespace Database\Seeders;

use App\Models\Blog;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * The few public records the accessibility audit opens (docs/accessibility.md).
 * Nothing here is demo content for a person using the site.
 */
class AccessibilityFlowSeeder extends Seeder
{
    /**
     * The picture every seeded member has: a file of the site's own. The factory gives a member a picture at pravatar.cc, which a test
     * browser asks for from a third party (and now may not: tests/e2e/server.ts), and a page that waits for it fails when that site is down.
     * A picture is kept, not left out, so that the page still has the `<img>` that the audit reads.
     */
    public const AVATAR = '/apple-touch-icon.png';

    /**
     * Every seeder the browser suites start from ends with this, whoever made the members (the factories of comments, tickets and orders
     * make members of their own).
     */
    public static function keepPicturesLocal(): void
    {
        User::query()->where('avatar_url', 'like', 'http%')->update(['avatar_url' => self::AVATAR]);
    }

    public function run(): void
    {
        $member = User::factory()->create([
            'nickname' => 'Avery Cole',
            'email' => 'avery@example.com',
            'profile_bio' => 'A member whose profile the accessibility audit opens.',
        ]);

        Product::factory()->priced('10.00')->stocked(5)->create([
            'name' => 'Hoodie',
            'slug' => 'hoodie',
            'description' => 'A warm hoodie.',
        ]);

        // ForumDemoSeeder makes an `announcements` board too: when it ran first, the fixture's thread goes in that one, so the site does not
        // list two boards called "Announcements".
        $board = ForumBoard::query()->where('slug', 'announcements')->first() ?? ForumBoard::create([
            'forum_category_id' => ForumCategory::create([
                'title' => 'General',
                'slug' => 'general',
                'description' => 'General discussions',
                'position' => 1,
            ])->id,
            'title' => 'Announcements',
            'slug' => 'announcements',
            'description' => 'Forum announcements',
            'position' => 1,
        ]);

        $thread = ForumThread::create([
            'forum_board_id' => $board->id,
            'user_id' => $member->id,
            'title' => 'Welcome',
            'slug' => 'welcome',
            'excerpt' => null,
            'is_locked' => false,
            'is_pinned' => false,
            'is_published' => true,
            'views' => 0,
            'last_posted_at' => now(),
            'last_post_user_id' => $member->id,
        ]);

        ForumPost::create([
            'forum_thread_id' => $thread->id,
            'user_id' => $member->id,
            'body' => 'Hello from the forum.',
        ]);

        Blog::factory()->published()->for($member)->create([
            'title' => 'A first post',
            'slug' => 'a-first-post',
            'excerpt' => 'What the post is about.',
            'body' => '<p>The post itself.</p><h2>A first section</h2><p>Some words under it.</p><h3>A smaller heading</h3>'
                .'<blockquote><p>A quotation.</p></blockquote><ul><li>A first point</li><li>A second point</li></ul>',
        ]);

        self::keepPicturesLocal();
    }
}
