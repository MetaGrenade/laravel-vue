<?php

namespace Tests\Feature\Admin;

use App\Models\Badge;
use App\Models\BlogCategory;
use App\Models\BlogComment;
use App\Models\BlogCommentReport;
use App\Models\BlogTag;
use App\Models\DataExport;
use App\Models\Poll;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An admin page is told what its reader may do, and draws no control that would only answer "not allowed". A role can hold
 * the permission to look without the ones to change (the seeded moderator may look at polls, and nothing else about them),
 * and these pages drew Create, Edit and Delete for everybody who could open them.
 */
class AdminPagesSayWhatStaffMayDoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        // The admin area asks for a staff role as well as a permission. An emptied one leaves each test to give what it means to.
        Role::findByName('moderator')->syncPermissions([]);
    }

    private function staff(string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole('moderator');
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function admin(): User
    {
        return User::factory()->create()->assignRole('admin');
    }

    /**
     * Each page: the permission to look at it, and for each flag it is sent, the permission behind the flag and one request
     * that the control leads to.
     *
     * @return array<string, array{string, string, array<string, array{string, string, string}>}>
     */
    public static function pages(): array
    {
        return [
            'polls' => ['polls', 'polls.acp.view', [
                'create' => ['polls.acp.create', 'get', 'acp.polls.create'],
                'edit' => ['polls.acp.edit', 'get', 'acp.polls.edit'],
                'delete' => ['polls.acp.delete', 'delete', 'acp.polls.destroy'],
            ]],
            'badges' => ['badges', 'reputation.acp.view', [
                'create' => ['reputation.acp.create', 'get', 'acp.reputation.badges.create'],
                'edit' => ['reputation.acp.edit', 'get', 'acp.reputation.badges.edit'],
                'delete' => ['reputation.acp.delete', 'delete', 'acp.reputation.badges.destroy'],
            ]],
            'blog categories' => ['categories', 'blogs.acp.view', [
                'create' => ['blogs.acp.create', 'get', 'acp.blog-categories.create'],
                'edit' => ['blogs.acp.edit', 'get', 'acp.blog-categories.edit'],
                'delete' => ['blogs.acp.delete', 'delete', 'acp.blog-categories.destroy'],
            ]],
            'blog tags' => ['tags', 'blogs.acp.view', [
                'create' => ['blogs.acp.create', 'get', 'acp.blog-tags.create'],
                'edit' => ['blogs.acp.edit', 'get', 'acp.blog-tags.edit'],
                'delete' => ['blogs.acp.delete', 'delete', 'acp.blog-tags.destroy'],
            ]],
            'reported blog comments' => ['comments', 'blogs.acp.view', [
                'edit' => ['blogs.acp.edit', 'patch', 'acp.blog-comment-reports.bulk-status'],
            ]],
            'a support ticket' => ['ticket', 'support.acp.view', [
                'assign' => ['support.acp.assign', 'put', 'acp.support.tickets.assign'],
                'priority' => ['support.acp.priority', 'put', 'acp.support.tickets.priority'],
                'status' => ['support.acp.status', 'put', 'acp.support.tickets.status'],
            ]],
            'trust and safety' => ['trust', 'trust_safety.acp.view', [
                'edit' => ['trust_safety.acp.edit', 'patch', 'acp.trust-safety.exports.update'],
                'editMembers' => ['users.acp.edit', 'get', 'acp.users.edit'],
            ]],
            'moderating a member' => ['moderation', 'users.acp.view', [
                'edit' => ['users.acp.edit', 'get', 'acp.users.edit'],
            ]],
        ];
    }

    /**
     * The records a page and its actions need, as the address of the page and the parameters of each action.
     *
     * @return array{string, array<string, mixed>}
     */
    private function world(string $page): array
    {
        $member = User::factory()->create();

        return match ($page) {
            'polls' => [route('acp.polls.index'), ['poll' => Poll::factory()->create()]],
            'badges' => [route('acp.reputation.badges.index'), ['badge' => Badge::create([
                'name' => 'First Reply', 'slug' => 'first-reply', 'description' => 'A first reply.', 'points_required' => 5, 'is_active' => true,
            ])]],
            'categories' => [route('acp.blog-categories.index'), ['category' => BlogCategory::factory()->create()]],
            'tags' => [route('acp.blog-tags.index'), ['tag' => BlogTag::factory()->create()]],
            'comments' => [route('acp.blog-comments.index'), []],
            'ticket' => (function () use ($member) {
                $ticket = SupportTicket::factory()->for($member)->create(['status' => 'open']);

                return [route('acp.support.tickets.show', $ticket), ['ticket' => $ticket]];
            })(),
            'trust' => [route('acp.trust-safety.index'), ['export' => DataExport::factory()->for($member)->create(), 'user' => $member]],
            'moderation' => [route('acp.users.moderation.show', $member), ['user' => $member]],
        };
    }

    /** @param array<string, array{string, string, string}> $flags */
    #[DataProvider('pages')]
    public function test_staff_who_may_only_look_are_told_so(string $page, string $view, array $flags): void
    {
        [$address, $parameters] = $this->world($page);
        $looker = $this->staff($view);

        $this->actingAs($looker)->get($address)
            ->assertOk()
            ->assertInertia(function (Assert $inertia) use ($flags) {
                foreach (array_keys($flags) as $flag) {
                    $inertia->where('can.'.$flag, false);
                }
            });

        // And the flag is right: what the control would have led to is refused.
        foreach ($flags as [, $method, $action]) {
            $this->actingAs($looker)->{$method}(route($action, $parameters))->assertForbidden();
        }
    }

    /** @param array<string, array{string, string, string}> $flags */
    #[DataProvider('pages')]
    public function test_each_permission_turns_on_its_own_flag_and_no_other(string $page, string $view, array $flags): void
    {
        foreach ($flags as $flag => [$permission, $method, $action]) {
            [$address, $parameters] = $this->world($page);
            $holder = $this->staff($view, $permission);

            $this->actingAs($holder)->get($address)
                ->assertOk()
                ->assertInertia(function (Assert $inertia) use ($flags, $flag) {
                    foreach (array_keys($flags) as $other) {
                        $inertia->where('can.'.$other, $other === $flag);
                    }
                });

            $this->assertNotSame(403, $this->actingAs($holder)->{$method}(route($action, $parameters))->getStatusCode(), $flag);

            Badge::query()->delete();
        }
    }

    /** @param array<string, array{string, string, string}> $flags */
    #[DataProvider('pages')]
    public function test_an_administrator_may_do_all_of_it(string $page, string $view, array $flags): void
    {
        [$address] = $this->world($page);

        $this->actingAs($this->admin())->get($address)
            ->assertOk()
            ->assertInertia(function (Assert $inertia) use ($flags) {
                foreach (array_keys($flags) as $flag) {
                    $inertia->where('can.'.$flag, true);
                }
            });
    }

    /**
     * A staff member's own comment may be theirs to change on the blog; on this page the buttons go to the admin routes,
     * which ask for the staff permission whoever wrote it.
     */
    public function test_a_reported_comment_of_their_own_offers_staff_only_what_the_admin_routes_allow(): void
    {
        $looker = $this->staff('blogs.acp.view');
        $comment = BlogComment::factory()->create(['user_id' => $looker->id]);
        BlogCommentReport::create([
            'blog_comment_id' => $comment->id,
            'reporter_id' => User::factory()->create()->id,
            'reason_category' => 'spam',
            'status' => BlogCommentReport::STATUS_PENDING,
        ]);

        $this->actingAs($looker)->get(route('acp.blog-comments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('reports.data.0.comment.can.update', false)
                ->where('reports.data.0.comment.can.delete', false)
                ->where('reports.data.0.comment.can.review', false)
            );

        $this->actingAs($looker)->put(route('acp.blog-comments.update', $comment), ['body' => 'Changed'])->assertForbidden();
        $this->actingAs($looker)->delete(route('acp.blog-comments.destroy', $comment))->assertForbidden();
    }
}
