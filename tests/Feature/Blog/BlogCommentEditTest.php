<?php

namespace Tests\Feature\Blog;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Changing a comment from the blog page. The page sends the new words and nothing else (`updateComment` in BlogComments.vue); the captcha
 * token and the honeypot are asked of a new comment only, as over the API.
 */
class BlogCommentEditTest extends TestCase
{
    use RefreshDatabase;

    private Blog $blog;

    private User $author;

    private BlogComment $comment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->blog = Blog::factory()->published()->create(['comments_enabled' => true]);
        $this->author = User::factory()->create();
        $this->comment = BlogComment::factory()->for($this->blog)->create(['user_id' => $this->author->id, 'body' => 'As first written']);
    }

    #[Test]
    public function a_member_changes_their_comment_by_sending_only_its_words(): void
    {
        $this->actingAs($this->author)
            ->putJson(route('blogs.comments.update', [$this->blog, $this->comment]), ['body' => 'As changed'])
            ->assertOk()
            ->assertJsonPath('data.body', 'As changed')
            ->assertJsonPath('data.permissions.can_update', true);

        $this->assertSame('As changed', $this->comment->fresh()->body);
    }

    #[Test]
    public function a_comment_cannot_be_changed_to_nothing_or_by_somebody_else(): void
    {
        $this->actingAs($this->author)
            ->putJson(route('blogs.comments.update', [$this->blog, $this->comment]), ['body' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body')
            ->assertJsonMissingValidationErrors(['captcha_token', 'honeypot']);

        $this->actingAs(User::factory()->create())
            ->putJson(route('blogs.comments.update', [$this->blog, $this->comment]), ['body' => 'Theirs now'])
            ->assertForbidden();

        $this->assertSame('As first written', $this->comment->fresh()->body);
    }

    #[Test]
    public function a_new_comment_still_needs_the_token_of_the_page(): void
    {
        $this->actingAs($this->author)
            ->postJson(route('blogs.comments.store', $this->blog), ['body' => 'No token', 'honeypot' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('captcha_token');

        $this->assertDatabaseCount('blog_comments', 1);
    }
}
