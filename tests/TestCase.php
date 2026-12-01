<?php

namespace Tests;

use App\Support\Ownership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    // The route files are read for the first application of a run, and every later one is given the same routes compiled, which is
    // what a deployed site runs with after `php artisan optimize`. Were they read afresh for every test, PHP would keep part of
    // each compile until the run ends, and the suite would run into its memory limit (docs/development.md, "Memory of a test run").
    // The framework puts the cache in place inside its own createApplication(), so this class must not have one of its own
    // (tests/Feature/SuiteRouteCacheTest).
    use WithCachedRoutes;

    /** @var list<string> The relations this test loaded one model at a time out of several, as "Model::relation". */
    protected array $lazyLoads = [];

    protected function setUp(): void
    {
        parent::setUp();

        // A request the test has not faked is an error and is not sent: phpunit.xml blanks the credentials a developer's .env holds, and
        // this covers a test that sets some itself and forgets Http::fake(). It reaches Laravel's HTTP client only; the clients of Pusher,
        // Stripe and Meilisearch are their own (docs/development.md, "Outside services in a test run").
        Http::preventStrayRequests();

        // The app only logs a lazy load, and only locally (AppServiceProvider), so a page that asks one query per row goes unnoticed.
        // In the suite it is a failure: it throws where it happens, and is noted so that a catch that swallows the exception still
        // fails the test. This is set after the app is built because building it sets the app's own handler.
        Model::preventLazyLoading();
        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation, \Throwable $violation): never {
            $this->lazyLoads[] = class_basename($model).'::'.$relation;

            throw $violation;
        });
    }

    protected function tearDown(): void
    {
        // Held in a static, so one test giving somebody a second owner must not carry over to the next.
        Ownership::flush();

        $lazyLoads = $this->lazyLoads;
        $this->lazyLoads = [];

        parent::tearDown();

        if ($lazyLoads !== []) {
            $this->fail('Loaded a relation one model at a time instead of for the whole list: '.implode(', ', array_unique($lazyLoads)).'. Eager load it (with(), load()) where the list is fetched; see docs/query-budgets.md.');
        }
    }
}
