<?php

namespace Tests\Feature\Admin;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\BlogCommentReport;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Reports of blog comments (Admin -> Blog -> Comment reports) lead to the page where a moderator warns or bans the author, as the forum's
 * reports do (docs/moderation.md). The page used to have a "Block user" button that was never shown, and that would have been refused for
 * want of a reason if it had been.
 */
class BlogReportModerationLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private Blog $blog;

    private BlogComment $comment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Permission::findOrCreate('blogs.acp.view');

        $this->author = User::factory()->create();
        $this->blog = Blog::factory()->published()->create(['title' => 'A post']);
        $this->comment = $this->reportedComment($this->author);
    }

    #[Test]
    public function a_moderator_is_offered_the_authors_moderation_page_with_the_comment_attached(): void
    {
        $this->actingAs($this->moderator())->get(route('acp.blog-comments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('reports.data.0.moderate_url', route('acp.users.moderation.show', ['user' => $this->author->id, 'subject' => 'blog_comment:'.$this->comment->id])));
    }

    #[Test]
    public function the_link_opens_the_page_saying_which_comment_it_was_about(): void
    {
        $moderator = $this->moderator();

        $link = null;
        $this->actingAs($moderator)->get(route('acp.blog-comments.index'))
            ->assertInertia(function (Assert $page) use (&$link) {
                $link = $page->toArray()['props']['reports']['data'][0]['moderate_url'];
            });

        $this->actingAs($moderator)->get($link)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('acp/UserModeration')
                ->where('subject.reference', 'blog_comment:'.$this->comment->id)
                ->where('subject.label', 'Comment on "A post"')
                ->where('subject.url', route('blogs.view', $this->blog->slug)));
    }

    #[Test]
    public function somebody_who_may_not_open_that_page_or_may_neither_warn_nor_ban_is_not_offered_it(): void
    {
        // May read the reports, nothing more.
        $reader = User::factory()->create()->assignRole('editor');
        $reader->givePermissionTo('blogs.acp.view');

        // May warn, but not open a member's page, so the link would lead to a refusal.
        $warnerWithoutThePage = User::factory()->create()->assignRole('editor');
        $warnerWithoutThePage->givePermissionTo(['blogs.acp.view', 'users.acp.warn']);

        foreach ([$reader, $warnerWithoutThePage] as $user) {
            $this->actingAs($user)->get(route('acp.blog-comments.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('reports.data.0.moderate_url', null));
        }
    }

    #[Test]
    public function being_allowed_to_warn_or_being_allowed_to_ban_is_enough(): void
    {
        foreach (['users.acp.warn', 'users.acp.ban'] as $permission) {
            $staff = User::factory()->create()->assignRole('editor');
            $staff->givePermissionTo(['blogs.acp.view', 'users.acp.view', $permission]);

            $this->actingAs($staff)->get(route('acp.blog-comments.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('reports.data.0.moderate_url', route('acp.users.moderation.show', ['user' => $this->author->id, 'subject' => 'blog_comment:'.$this->comment->id])));
        }
    }

    #[Test]
    public function nobody_is_offered_it_for_their_own_comment(): void
    {
        $moderator = $this->moderator();
        $own = $this->reportedComment($moderator);

        $this->actingAs($moderator)->get(route('acp.blog-comments.index'))
            ->assertInertia(fn (Assert $page) => $page->where('reports.data', function ($rows) use ($own) {
                $rows = collect($rows);

                return $rows->firstWhere('id', $own->id)['moderate_url'] === null
                    && $rows->firstWhere('id', $this->comment->id)['moderate_url'] !== null;
            }));
    }

    private function moderator(): User
    {
        $moderator = User::factory()->create()->assignRole('moderator');
        $moderator->givePermissionTo('blogs.acp.view');

        return $moderator;
    }

    private function reportedComment(User $author): BlogComment
    {
        $comment = BlogComment::factory()->for($this->blog)->for($author)->create();

        BlogCommentReport::create([
            'blog_comment_id' => $comment->id,
            'reporter_id' => User::factory()->create()->id,
            'reason_category' => 'spam',
            'reason' => 'Advert',
            'status' => BlogCommentReport::STATUS_PENDING,
        ]);

        return $comment;
    }
}
