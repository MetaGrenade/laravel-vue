<?php

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\Blog;
use App\Models\BlogRevision;
use App\Models\User;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * What staff do to a blog post is in the audit log as it was and as it became, not only that somebody edited a post (docs/audit-log.md).
 */
class BlogAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00:00'));
    }

    private function signInAdmin(): User
    {
        $admin = User::factory()->create(['nickname' => 'Ada Admin']);
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->actingAs($admin);

        return $admin;
    }

    /**
     * The one change to a blog post the entry holds.
     *
     * @return array<string, mixed>
     */
    private function blogChange(AuditLog $entry): array
    {
        $changes = collect($entry->changes)->where('model', 'Blog')->values();
        $this->assertCount(1, $changes, 'one post was changed, so one change is described');

        return $changes->first();
    }

    #[Test]
    public function publishing_a_draft_says_it_was_a_draft_and_is_now_published(): void
    {
        $this->signInAdmin();
        $blog = Blog::factory()->create(['title' => 'Launch notes', 'status' => 'draft', 'published_at' => null]);

        $this->put(route('acp.blogs.publish', $blog))->assertRedirect();

        $entry = AuditLog::query()->sole();
        $change = $this->blogChange($entry);

        $this->assertSame('blogs.publish', $entry->event);
        $this->assertSame('Published a blog post', config('audit.events')['blogs.publish']);
        $this->assertSame($blog->id, $change['id']);
        $this->assertSame('Launch notes', $change['label']);
        $this->assertSame('updated', $change['action']);
        $this->assertSame('draft', $change['old']['status']);
        $this->assertSame('published', $change['new']['status']);
        $this->assertNull($change['old']['published_at']);
        $this->assertNotNull($change['new']['published_at']);
        $this->assertArrayNotHasKey('updated_at', $change['new'], 'a timestamp is not what changed');
        $this->assertArrayNotHasKey('body_text', $change['new'], 'the words the search reads are the body again');
    }

    #[Test]
    public function editing_a_post_says_what_the_title_was_and_what_it_became(): void
    {
        $this->signInAdmin();
        $blog = Blog::factory()->create(['title' => 'Old title', 'body' => '<p>Same words</p>', 'status' => 'draft']);

        $this->put(route('acp.blogs.update', $blog), [
            'title' => 'New title',
            'body' => '<p>Same words</p>',
            'status' => 'draft',
        ])->assertSessionHasNoErrors();

        $entry = AuditLog::query()->sole();
        $change = $this->blogChange($entry);

        $this->assertSame('blogs.update', $entry->event);
        $this->assertSame('Old title', $change['old']['title']);
        $this->assertSame('New title', $change['new']['title']);
        $this->assertArrayNotHasKey('body', $change['new'], 'the body did not change');
    }

    #[Test]
    public function a_long_body_is_kept_cut_short_and_not_in_full(): void
    {
        $this->signInAdmin();
        $blog = Blog::factory()->create(['body' => '<p>'.str_repeat('a', 2000).'</p>', 'status' => 'draft']);

        $this->put(route('acp.blogs.update', $blog), [
            'title' => $blog->title,
            'body' => '<p>'.str_repeat('b', 2000).'</p>',
            'status' => 'draft',
        ])->assertSessionHasNoErrors();

        $change = $this->blogChange(AuditLog::query()->sole());

        $this->assertLessThanOrEqual(config('audit.max_value_length') + 1, mb_strlen($change['old']['body']));
        $this->assertLessThanOrEqual(config('audit.max_value_length') + 1, mb_strlen($change['new']['body']));
        $this->assertStringContainsString('aaa', $change['old']['body']);
        $this->assertStringContainsString('bbb', $change['new']['body']);
        $this->assertArrayNotHasKey('body_text', $change['new'], 'the words the search reads are the body again, and as long');
    }

    #[Test]
    public function deleting_a_post_records_it_as_it_was(): void
    {
        $this->signInAdmin();
        $blog = Blog::factory()->create(['title' => 'Gone soon', 'status' => 'draft']);

        $this->delete(route('acp.blogs.destroy', $blog))->assertRedirect();

        $entry = AuditLog::query()->sole();
        $change = $this->blogChange($entry);

        $this->assertSame('blogs.destroy', $entry->event);
        $this->assertSame('deleted', $change['action']);
        $this->assertSame('Gone soon', $change['label'], 'it is still named though it is gone');
        $this->assertSame('Gone soon', $change['old']['title']);
        $this->assertSame([], $change['new']);
    }

    #[Test]
    public function a_new_post_is_recorded_as_it_was_made(): void
    {
        $this->signInAdmin();

        $this->post(route('acp.blogs.store'), [
            'title' => 'Fresh post',
            'body' => '<p>Hello</p>',
            'status' => 'draft',
        ])->assertSessionHasNoErrors();

        $entry = AuditLog::query()->sole();
        $change = $this->blogChange($entry);

        $this->assertSame('blogs.store', $entry->event);
        $this->assertSame('created', $change['action']);
        $this->assertSame('Fresh post', $change['new']['title']);
        $this->assertSame('draft', $change['new']['status']);
    }

    #[Test]
    public function restoring_an_earlier_version_says_what_the_post_went_back_to(): void
    {
        $author = $this->signInAdmin();
        $blog = Blog::factory()->for($author)->create(['title' => 'Original title', 'slug' => 'original-title', 'body' => '<p>Original</p>', 'status' => 'draft']);
        $snapshot = BlogRevision::recordSnapshot($blog->fresh(['categories:id', 'tags:id']), $author);

        $blog->forceFill(['title' => 'Changed title', 'slug' => 'changed-title', 'body' => '<p>Changed</p>'])->save();

        $this->put(route('acp.blogs.revisions.restore', [$blog, $snapshot]))->assertRedirect();

        $entry = AuditLog::query()->sole();
        $change = $this->blogChange($entry);

        $this->assertSame('blogs.revisions.restore', $entry->event);
        $this->assertSame('Changed title', $change['old']['title']);
        $this->assertSame('Original title', $change['new']['title']);
    }

    #[Test]
    public function a_post_is_on_the_account_of_the_person_who_wrote_it(): void
    {
        $this->signInAdmin();
        $writer = User::factory()->create();
        $blog = Blog::factory()->for($writer)->create(['status' => 'draft']);

        $this->put(route('acp.blogs.publish', $blog))->assertRedirect();

        $accounts = AuditLog::query()->sole()->accounts()->get()
            ->map(fn ($account) => [(string) $account->getAttribute('owner_type'), (int) $account->getAttribute('owner_id')])
            ->all();

        $this->assertSame([[User::class, $writer->id]], $accounts);
    }

    #[Test]
    public function a_view_counted_while_an_entry_is_open_is_not_a_change(): void
    {
        $audit = app(Audit::class);
        $admin = $this->signInAdmin();
        $blog = Blog::factory()->published()->create();

        $audit->begin($admin);
        $blog->forceFill(['views' => 7, 'last_viewed_at' => now()->addMinute()])->save();
        $entry = $audit->finish(request(), 200);

        $this->assertNull($entry->changes, 'a count of views and the time of the last one say nothing about what staff did');
    }

    #[Test]
    public function a_preview_link_is_never_written_down(): void
    {
        $audit = app(Audit::class);
        $admin = $this->signInAdmin();
        $blog = Blog::factory()->create(['preview_token' => 'first-secret-token', 'status' => 'draft']);

        $audit->begin($admin);
        $blog->forceFill(['preview_token' => 'second-secret-token'])->save();
        $entry = $audit->finish(request(), 200);

        $change = $this->blogChange($entry);

        $this->assertSame('[hidden]', $change['old']['preview_token']);
        $this->assertSame('[hidden]', $change['new']['preview_token']);
        $this->assertStringNotContainsString('secret-token', json_encode($entry->toArray()));
    }
}
