<?php

namespace Tests\Feature\Members;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Members\Avatars;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Settings\AvatarUploadTest;
use Tests\TestCase;

/**
 * No page shows a member's picture from somewhere else: every `avatar_url` a page is sent is a file of the site's own, or null for
 * initials, and a provider's address that is kept with a linked account (social_accounts.avatar) is never on a public page.
 */
class PicturesComeFromTheSiteTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_PICTURE = 'https://cdn.discordapp.com/avatars/42/kept-with-the-account.png';

    #[Test]
    public function there_is_nowhere_left_to_type_an_address(): void
    {
        $this->assertFalse(Schema::hasColumn('users', 'avatar_url'));
        $this->assertNotContains('avatar_url', (new User)->getFillable());
        $this->assertNotContains('avatar_path', (new User)->getFillable(), 'a path is only ever set by App\Support\Members\Avatars');
    }

    #[Test]
    public function every_page_that_shows_members_sends_pictures_of_the_site_or_none(): void
    {
        Storage::fake('public');

        $pictured = User::factory()->create(['nickname' => 'Pictured', 'reputation_points' => 50]);
        app(Avatars::class)->give($pictured, app(Avatars::class)->store(AvatarUploadTest::png(80, 80)));
        $plain = User::factory()->create(['nickname' => 'Plain', 'reputation_points' => 40]);

        SocialAccount::query()->create(['user_id' => $pictured->id, 'provider' => 'discord', 'provider_id' => '42', 'avatar' => self::PROVIDER_PICTURE]);

        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'description' => 'Chat', 'position' => 1]);
        $board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'Lounge', 'slug' => 'lounge', 'description' => 'Chat', 'position' => 1]);
        $thread = ForumThread::create([
            'forum_board_id' => $board->id, 'user_id' => $pictured->id, 'title' => 'Hello', 'slug' => 'hello', 'excerpt' => 'Hello',
            'is_locked' => false, 'is_pinned' => false, 'is_published' => true, 'views' => 0, 'last_posted_at' => now(), 'last_post_user_id' => $plain->id,
        ]);
        ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $pictured->id, 'body' => '<p>First</p>']);
        ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $plain->id, 'body' => '<p>Second</p>']);

        $blog = Blog::factory()->published()->create(['user_id' => $pictured->id, 'status' => 'published']);
        BlogComment::create(['blog_id' => $blog->id, 'user_id' => $plain->id, 'body' => 'A comment']);
        BlogComment::create(['blog_id' => $blog->id, 'user_id' => $pictured->id, 'body' => 'Another']);

        $own = Storage::disk('public')->url((string) $pictured->refresh()->avatar_path);

        $pages = [
            'the directory' => $this->get(route('members.index')),
            'a profile' => $this->get(route('members.show', $pictured)),
            'the leaderboard' => $this->get(route('leaderboard')),
            'a thread' => $this->get(route('forum.threads.show', [$board, $thread])),
            'a blog post' => $this->get(route('blogs.view', $blog->slug)),
            'the comments of a post' => $this->getJson(route('blogs.comments.index', ['blog' => $blog->slug])),
            'any page, signed in (the header)' => $this->actingAs($pictured)->get(route('members.index')),
        ];

        foreach ($pages as $what => $response) {
            $response->assertOk();

            $addresses = $this->avatarAddresses($response);
            $this->assertNotSame([], $addresses, "$what sends pictures");
            $this->assertContains($own, $addresses, "$what sends the pictured member's own picture");

            foreach ($addresses as $address) {
                $this->assertTrue($address === null || $address === $own, "$what sent the picture $address");
            }

            $this->assertStringNotContainsString(self::PROVIDER_PICTURE, (string) $response->getContent(), "$what shows the provider's address");
            $this->assertStringNotContainsString('avatar_path', (string) $response->getContent(), "$what sends where the file is kept");
        }
    }

    /**
     * Every value under a key `avatar_url` in what the page was sent.
     *
     * @return list<string|null>
     */
    private function avatarAddresses(TestResponse $response): array
    {
        $data = $response->headers->get('Content-Type') === 'application/json'
            ? $response->json()
            : $response->viewData('page')['props'];

        $found = [];

        array_walk_recursive($data, function (mixed $value, string|int $key) use (&$found): void {
            if ($key === 'avatar_url') {
                $found[] = is_string($value) ? $value : null;
            }
        });

        return $found;
    }
}
