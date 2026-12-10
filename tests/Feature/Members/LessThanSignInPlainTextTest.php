<?php

namespace Tests\Feature\Members;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\BlogCommentReport;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\BlogCommentPosted;
use App\Notifications\SupportTicketAgentReply;
use App\Notifications\TicketOpened;
use App\Notifications\TicketReplied;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Text typed in a plain box (a bio, a comment, a ticket) is kept, and shown, as it was typed: `strip_tags` took "I <3 you" for a tag and
 * cut the text there, so a bio showed "I " to everyone and a notice said "I " to the person it was for.
 * Tags are still taken out (`PlainText::withoutTags()`).
 */
class LessThanSignInPlainTextTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_bio_a_signature_and_a_link_label_show_a_less_than_sign_that_is_not_a_tag(): void
    {
        $member = User::factory()->create([
            'profile_bio' => "I <3 coding.\nAnd <b>bold</b> thoughts, if a < b.",
            'forum_signature' => '<3 Ada',
            'social_links' => [['label' => 'My <3 notes', 'url' => 'https://notes.example/ada']],
        ]);

        $this->get(route('members.show', $member))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('member.bio', "I <3 coding.\nAnd bold thoughts, if a < b.")
                ->where('member.signature', '<3 Ada')
                ->where('member.links.0.label', 'My <3 notes'));
    }

    #[Test]
    public function a_blog_comment_is_told_to_its_readers_as_it_was_typed(): void
    {
        $blog = Blog::factory()->published()->create();
        $author = User::factory()->create();
        $reader = User::factory()->create();
        $comment = BlogComment::factory()->for($blog)->for($author)->create(['body' => 'I <3 this post, a<b and <b>so</b> on']);

        $excerpt = (new BlogCommentPosted($blog, $comment))->toArray($reader)['excerpt'];

        $this->assertStringContainsString('I <3 this post, a<b and so on', $excerpt);
    }

    #[Test]
    public function the_admin_list_of_reported_comments_shows_a_comment_as_it_was_typed(): void
    {
        Role::findOrCreate('editor');
        Permission::findOrCreate('blogs.acp.view');

        $viewer = User::factory()->create()->assignRole('editor');
        $viewer->givePermissionTo('blogs.acp.view');

        $blog = Blog::factory()->published()->create();
        $comment = BlogComment::factory()->for($blog)->for(User::factory()->create())->create(['body' => 'I <3 this, <b>so</b> much']);
        BlogCommentReport::create(['blog_comment_id' => $comment->id, 'reporter_id' => User::factory()->create()->id, 'reason_category' => 'spam', 'reason' => 'Advert', 'status' => BlogCommentReport::STATUS_PENDING]);

        $this->actingAs($viewer)
            ->get(route('acp.blog-comments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('reports.data.0.comment.body_preview', 'I <3 this, so much'));
    }

    #[Test]
    public function a_ticket_is_told_to_its_staff_and_its_owner_as_it_was_typed(): void
    {
        $owner = User::factory()->create();
        $ticket = SupportTicket::factory()->create(['user_id' => $owner->id, 'body' => 'It says <3 on the screen, and <b>nothing</b> else']);

        $this->assertSame('It says <3 on the screen, and nothing else', (new TicketOpened($ticket))->toArray($owner)['excerpt']);

        $message = SupportTicketMessage::create(['support_ticket_id' => $ticket->id, 'user_id' => $owner->id, 'body' => 'Still <3 and 5 < 6']);

        $this->assertSame('Still <3 and 5 < 6', (new TicketReplied($ticket, $message))->toArray($owner)['excerpt']);
    }

    #[Test]
    public function a_ticket_of_the_most_that_is_allowed_with_a_long_tag_in_it_is_told_without_the_tag(): void
    {
        $owner = User::factory()->create();
        // A ticket takes 16,000 characters; a tag that long used to fill the notice with markup instead of the message.
        $ticket = SupportTicket::factory()->create(['user_id' => $owner->id, 'body' => '<b title='.str_repeat('é', 7900).'>Hi</b> there <3']);

        $this->assertSame('Hi there <3', (new TicketOpened($ticket))->toArray($owner)['excerpt']);
    }

    #[Test]
    public function an_agents_reply_sent_to_discord_keeps_its_less_than_signs(): void
    {
        $owner = User::factory()->create();
        $ticket = SupportTicket::factory()->create(['user_id' => $owner->id]);
        $message = SupportTicketMessage::create(['support_ticket_id' => $ticket->id, 'user_id' => $owner->id, 'body' => 'Try x <= y, then <b>reload</b>']);

        $payload = (new SupportTicketAgentReply($ticket, $message))->toDiscord($owner);

        $this->assertSame('Try x <= y, then reload', $payload['embeds'][0]['description'] ?? null);
    }
}
