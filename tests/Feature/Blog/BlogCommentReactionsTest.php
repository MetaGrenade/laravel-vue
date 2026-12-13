<?php

namespace Tests\Feature\Blog;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\BlogCommentReaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Liking and disliking a blog comment, on the site and in the API (`POST .../comments/{comment}/react`).
 *
 * Neither was tested. Both read the counts off the comment loaded before anything was locked and wrote the sum back, so two members reacting
 * at once lost one of them for good; a tap twice in a row met the unique index; and a comment staff had rejected could be reacted to by its
 * number, the answer being the comment itself, words and all. And every reaction (like a report, or staff approving a comment) moved the
 * comment's `updated_at`, which is what makes the page say "(edited)".
 */
class BlogCommentReactionsTest extends TestCase
{
    use RefreshDatabase;

    private Blog $blog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00:00'));
        $this->blog = Blog::factory()->published()->create();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ways(): array
    {
        return ['on the site' => ['site'], 'in the API' => ['api']];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function comment(array $attributes = []): BlogComment
    {
        return BlogComment::factory()->for($this->blog)->create($attributes + ['status' => BlogComment::STATUS_APPROVED]);
    }

    private function react(string $way, User $member, BlogComment $comment, string $reaction, ?Blog $blog = null): TestResponse
    {
        $blog ??= $this->blog;

        // Whoever the guards found last would otherwise be found again, whatever key this request carries.
        Auth::forgetGuards();

        if ($way === 'api') {
            $headers = ['Authorization' => 'Bearer '.$member->createToken('API Client')->plainTextToken, 'Accept' => 'application/json'];

            return $this->withHeaders($headers)->postJson(route('api.v1.blogs.comments.react', [$blog, $comment]), ['reaction' => $reaction]);
        }

        return $this->actingAs($member)->postJson(route('blogs.comments.react', [$blog, $comment]), ['reaction' => $reaction]);
    }

    /**
     * What the answer says about the comment's reactions: the likes, the dislikes and the asker's own.
     *
     * @return array{int, int, string|null}
     */
    private function said(string $way, TestResponse $response): array
    {
        $response->assertOk();
        $comment = $way === 'api' ? $response->json() : $response->json('data');

        return [$comment['reactions']['likes'], $comment['reactions']['dislikes'], $comment['reactions']['user_reaction']];
    }

    /**
     * @return array{int, int}
     */
    private function stored(BlogComment $comment): array
    {
        $comment->refresh();

        return [$comment->like_count, $comment->dislike_count];
    }

    #[Test]
    #[DataProvider('ways')]
    public function liking_disliking_changing_one_s_mind_and_taking_it_back_each_leave_the_counts_the_reactions_make(string $way): void
    {
        $comment = $this->comment();
        [$ann, $bob, $cat] = User::factory()->count(3)->create()->all();

        $this->assertSame([1, 0, 'like'], $this->said($way, $this->react($way, $ann, $comment, 'like')));
        $this->assertSame([2, 0, 'like'], $this->said($way, $this->react($way, $bob, $comment, 'like')));
        $this->assertSame([2, 1, 'dislike'], $this->said($way, $this->react($way, $cat, $comment, 'dislike')));

        // Ann changes her mind: one fewer like and one more dislike, not a second reaction of hers.
        $this->assertSame([1, 2, 'dislike'], $this->said($way, $this->react($way, $ann, $comment, 'dislike')));
        $this->assertSame([1, 2], $this->stored($comment));
        $this->assertSame(3, BlogCommentReaction::query()->count());

        // The same again changes nothing, and taking a reaction back leaves the others as they were.
        $this->assertSame([1, 2, 'dislike'], $this->said($way, $this->react($way, $ann, $comment, 'dislike')));
        $this->assertSame([1, 1, null], $this->said($way, $this->react($way, $ann, $comment, 'none')));
        $this->assertSame([1, 1, null], $this->said($way, $this->react($way, $ann, $comment, 'none')));
        $this->assertSame([1, 1], $this->stored($comment));
        $this->assertSame(2, BlogCommentReaction::query()->count());
    }

    #[Test]
    #[DataProvider('ways')]
    public function the_counts_are_the_reactions_there_are_whatever_the_comment_said_before(string $way): void
    {
        // Counts that a lost update left behind: seven likes and three dislikes, and nobody's reaction is there to be them.
        $comment = $this->comment(['like_count' => 7, 'dislike_count' => 3]);
        $other = User::factory()->create();
        BlogCommentReaction::query()->create(['blog_comment_id' => $comment->id, 'user_id' => $other->id, 'reaction' => 'dislike']);

        $this->assertSame([1, 1, 'like'], $this->said($way, $this->react($way, User::factory()->create(), $comment, 'like')));
        $this->assertSame([1, 1], $this->stored($comment));
    }

    #[Test]
    #[DataProvider('ways')]
    public function reacting_to_one_comment_leaves_every_other_comment_alone(string $way): void
    {
        $comment = $this->comment();
        $other = $this->comment(['like_count' => 2, 'dislike_count' => 1]);

        foreach (['like', 'like', 'dislike'] as $reaction) {
            BlogCommentReaction::query()->create(['blog_comment_id' => $other->id, 'user_id' => User::factory()->create()->id, 'reaction' => $reaction]);
        }

        // The other comment's reactions are not this one's, and what is counted for this one is not written to that one.
        $this->assertSame([1, 0, 'like'], $this->said($way, $this->react($way, User::factory()->create(), $comment, 'like')));

        $this->assertSame([1, 0], $this->stored($comment));
        $this->assertSame([2, 1], $this->stored($other));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function waysAndStatuses(): array
    {
        $cases = [];

        foreach (['site', 'api'] as $way) {
            foreach ([BlogComment::STATUS_PENDING, BlogComment::STATUS_REJECTED] as $status) {
                $cases["$status, $way"] = [$way, $status];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('waysAndStatuses')]
    public function a_comment_staff_have_not_approved_is_not_there_to_react_to_and_its_words_are_not_given_away(string $way, string $status): void
    {
        $comment = $this->comment(['status' => $status, 'body' => 'Words the readers of the post must never see.']);

        $response = $this->react($way, User::factory()->create(), $comment, 'like')->assertNotFound();

        $this->assertStringNotContainsString('Words the readers', (string) $response->getContent());
        $this->assertSame(0, BlogCommentReaction::query()->count());
        $this->assertSame([0, 0], $this->stored($comment));
    }

    #[Test]
    #[DataProvider('ways')]
    public function a_comment_is_only_reached_through_its_own_post_and_a_post_that_is_out(string $way): void
    {
        $comment = $this->comment();
        $elsewhere = Blog::factory()->published()->create();
        $draft = Blog::factory()->create(['status' => 'draft']);
        $onDraft = BlogComment::factory()->for($draft)->create(['status' => BlogComment::STATUS_APPROVED]);
        $member = User::factory()->create();

        $this->react($way, $member, $comment, 'like', $elsewhere)->assertNotFound();
        $this->react($way, $member, $onDraft, 'like', $draft)->assertNotFound();

        $this->assertSame(0, BlogCommentReaction::query()->count());
    }

    #[Test]
    public function nobody_without_an_account_or_a_key_can_react_and_nothing_but_like_dislike_or_none_is_a_reaction(): void
    {
        $comment = $this->comment();
        $member = User::factory()->create();

        $this->postJson(route('blogs.comments.react', [$this->blog, $comment]), ['reaction' => 'like'])->assertUnauthorized();
        $this->postJson(route('api.v1.blogs.comments.react', [$this->blog, $comment]), ['reaction' => 'like'])->assertUnauthorized();

        foreach (['site', 'api'] as $way) {
            foreach (['love', '', 'LIKE'] as $reaction) {
                $this->react($way, $member, $comment, $reaction)->assertUnprocessable();
            }
        }

        $this->assertSame(0, BlogCommentReaction::query()->count());
        $this->assertSame([0, 0], $this->stored($comment));
    }

    #[Test]
    #[DataProvider('ways')]
    public function a_reaction_does_not_make_the_comment_look_edited(string $way): void
    {
        $comment = $this->comment();
        $this->travel(5)->minutes();

        $this->react($way, User::factory()->create(), $comment, 'like')->assertOk();

        $comment->refresh();
        $this->assertSame(1, $comment->like_count);
        $this->assertTrue($comment->updated_at->equalTo($comment->created_at), 'a like is not an edit; the page says (edited) when the two differ');
    }

    #[Test]
    public function a_report_and_staff_approving_a_comment_do_not_make_it_look_edited_but_changing_its_words_does(): void
    {
        $comment = $this->comment(['status' => BlogComment::STATUS_PENDING]);
        $created = $comment->created_at;
        $this->travel(5)->minutes();

        // Staff approve it, the form sending the words as they were.
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->actingAs($admin)
            ->put(route('acp.blog-comments.update', $comment), ['body' => $comment->body, 'status' => BlogComment::STATUS_APPROVED])
            ->assertRedirect();

        $comment->refresh();
        $this->assertSame(BlogComment::STATUS_APPROVED, $comment->status);
        $this->assertTrue($comment->updated_at->equalTo($created), 'approving is not an edit');

        // A member reports it, which flags it.
        $this->actingAs(User::factory()->create())
            ->postJson(route('blogs.comments.report', [$this->blog, $comment]), ['reason_category' => array_key_first(config('forum.report_reasons'))])
            ->assertCreated();

        $comment->refresh();
        $this->assertTrue($comment->is_flagged);
        $this->assertTrue($comment->updated_at->equalTo($created), 'a report is not an edit');

        // Changing the words is one, by whoever does it.
        $comment->update(['body' => 'Now it says something else.']);
        $this->assertTrue($comment->refresh()->updated_at->equalTo($created->addMinutes(5)));
    }

    #[Test]
    public function one_comment_object_saved_for_other_things_and_then_for_its_words_is_edited_by_the_second(): void
    {
        $comment = $this->comment(['status' => BlogComment::STATUS_PENDING]);
        $created = $comment->created_at->toImmutable();

        $this->travel(5)->minutes();
        $comment->update(['status' => BlogComment::STATUS_APPROVED]);
        $this->assertTrue($comment->refresh()->updated_at->equalTo($created), 'approving is not an edit');

        // The same object, a quarter of an hour later, with its words and something else changed together.
        $this->travel(10)->minutes();
        $comment->update(['body' => 'Said otherwise.', 'is_flagged' => true]);

        $this->assertTrue($comment->refresh()->updated_at->equalTo($created->addMinutes(15)), 'the words changed, so it is edited, and when');
        $this->assertTrue($comment->created_at->equalTo($created), 'and when it was made is as it was');
    }
}
