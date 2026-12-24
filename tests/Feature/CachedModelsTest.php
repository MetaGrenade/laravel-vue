<?php

namespace Tests\Feature;

use __PHP_Incomplete_Class;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumPrefix;
use App\Models\ForumThread;
use App\Models\SupportAssignmentRule;
use App\Models\SupportTeam;
use App\Models\User;
use App\Support\Forum\ForumIndexCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the site keeps in the cache comes back as what it was. The cache turns text back into objects only for the classes listed under
 * `serializable_classes` in config/cache.php; one that is missing comes back as __PHP_Incomplete_Class, and only on the request after the
 * one that filled the cache. The tests keep the cache in memory, where nothing is turned into text, so these use the store a new install
 * starts with (.env.example).
 */
class CachedModelsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'database']);
        $this->app->forgetInstance('cache.store');
    }

    #[Test]
    public function the_forum_opens_again_when_a_thread_on_it_has_a_prefix(): void
    {
        $this->forumWithAPrefixedThread();

        foreach (['the request that fills the cache', 'the request that reads it'] as $request) {
            $response = $this->get(route('forum.index'));

            $this->assertSame(200, $response->getStatusCode(), $request);
            $response->assertInertia(fn (Assert $page) => $page
                ->where('trendingThreads.0.prefix.slug', 'help')
                ->where('latestPosts.0.prefix.slug', 'help')
                ->where('categories.0.boards.0.latest_thread.prefix.slug', 'help'));
        }
    }

    #[Test]
    public function every_model_in_the_forum_lists_can_be_read_back(): void
    {
        $this->forumWithAPrefixedThread();

        $cache = app(ForumIndexCache::class);

        foreach (['categories', 'trendingThreads', 'latestPosts'] as $list) {
            $this->assertReadBackWhole(fn () => $cache->{$list}(), $list);
        }
    }

    #[Test]
    public function every_model_in_the_support_rules_can_be_read_back(): void
    {
        $team = SupportTeam::create(['name' => 'Billing']);

        SupportAssignmentRule::create([
            'assignee_type' => 'team',
            'assigned_to' => User::factory()->create()->id,
            'support_team_id' => $team->id,
            'position' => 1,
            'active' => true,
        ]);

        $this->assertReadBackWhole(fn () => SupportAssignmentRule::cachedForAssignment(), 'support rules');
    }

    /**
     * The second read comes from the store and holds the same models, relations included, as the first, which came from the database.
     *
     * @param  callable(): iterable<int, mixed>  $read
     */
    private function assertReadBackWhole(callable $read, string $name): void
    {
        $built = $this->classesIn($read(), $name);
        $this->assertNotSame([], $built, "{$name} is empty, so this checks nothing");

        $this->assertSame($built, $this->classesIn($read(), $name));
    }

    /**
     * The class of every model in a list and of everything loaded with it, by the path that leads there.
     *
     * @return array<string, string>
     */
    private function classesIn(mixed $value, string $path): array
    {
        if ($value instanceof __PHP_Incomplete_Class) {
            $class = ((array) $value)['__PHP_Incomplete_Class_Name'];

            $this->fail("{$path} came back from the cache as an incomplete {$class}: add it to serializable_classes in config/cache.php.");
        }

        if (is_iterable($value)) {
            $classes = [];

            foreach ($value as $key => $item) {
                $classes += $this->classesIn($item, "{$path}.{$key}");
            }

            return $classes;
        }

        if (! $value instanceof Model) {
            return [];
        }

        $classes = [$path => $value::class];

        foreach ($value->getRelations() as $relation => $related) {
            $classes += $this->classesIn($related, "{$path}.{$relation}");
        }

        return $classes;
    }

    private function forumWithAPrefixedThread(): void
    {
        $author = User::factory()->create();
        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'position' => 1]);
        $board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'Help', 'slug' => 'help-board', 'position' => 1]);
        $prefix = ForumPrefix::create(['name' => 'Help', 'slug' => 'help', 'color' => 'sky', 'position' => 1]);
        $prefix->boards()->sync([$board->id]);

        $thread = ForumThread::create([
            'forum_board_id' => $board->id,
            'forum_prefix_id' => $prefix->id,
            'user_id' => $author->id,
            'title' => 'It does not start',
            'slug' => 'it-does-not-start',
            'is_published' => true,
            'last_posted_at' => now(),
            'last_post_user_id' => $author->id,
        ]);

        ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $author->id, 'body' => '<p>Help</p>']);
    }
}
