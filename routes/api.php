<?php

use App\Http\Controllers\Api\V1\AuthTokenController;
use App\Http\Controllers\Api\V1\BlogCommentController as ApiBlogCommentController;
use App\Http\Controllers\Api\V1\BlogCommentSubscriptionController as ApiBlogCommentSubscriptionController;
use App\Http\Controllers\Api\V1\BlogController;
use App\Http\Controllers\Api\V1\ForumPostCommandController;
use App\Http\Controllers\Api\V1\ForumThreadCommandController;
use App\Http\Controllers\Api\V1\ForumThreadController;
use App\Http\Controllers\Api\V1\ForumThreadModerationController as ApiForumThreadModerationController;
use App\Http\Controllers\Api\V1\ForumThreadSubscriptionController;
use App\Http\Controllers\Api\V1\PollController;
use App\Http\Controllers\Api\V1\PollVoteController;
use App\Http\Controllers\Api\V1\Support\SupportTicketController;
use App\Http\Controllers\Api\V1\Support\SupportTicketMessageController;
use App\Http\Controllers\Api\V1\Support\SupportTicketRatingController;
use App\Http\Controllers\Api\V1\Support\SupportTicketStatusController;
use App\Http\Controllers\Api\V1\UserProfileController;
use App\Http\Controllers\SupportAttachmentController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| All API routes are versioned. The first version (v1) exposes read-only
| endpoints for the public resources alongside authenticated routes that
| require a Sanctum token. Each authenticated endpoint still honours the
| custom token throttling and activity middleware already configured for
| the application.
|
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::post('/auth/token', [AuthTokenController::class, 'store'])
        ->middleware(['throttle:api-keys', 'throttle:api-sign-in'])
        ->name('auth.token.store');

    Route::middleware(['auth:sanctum', 'token.throttle', 'token.activity', 'usage:api-calls'])->group(function () {
        // Any key can remove itself, whatever it is limited to.
        Route::delete('/auth/token', [AuthTokenController::class, 'destroy'])
            ->name('auth.token.destroy');
        Route::get('/profile', UserProfileController::class)
            ->middleware('scope:profile:read')
            ->name('profile.show');
    });

    // Every limit below is a named limiter (app/Providers/AppServiceProvider.php, numbers in config/rate-limits.php), never bare
    // numbers: those would be one count for the whole account, however many routes had one.
    Route::middleware('section.enabled:blog')->group(function () {
        Route::get('/blogs', [BlogController::class, 'index'])->name('blogs.index');
        Route::get('/blogs/{blog:slug}', [BlogController::class, 'show'])->name('blogs.show');

        Route::prefix('/blogs/{blog:slug}/comments')->group(function () {
            Route::get('/', [ApiBlogCommentController::class, 'index'])->name('blogs.comments.index');

            Route::middleware(['auth:sanctum', 'token.throttle', 'token.activity', 'throttle:api-blog', 'usage:api-calls', 'scope:blog:write'])->group(function () {
                Route::post('/', [ApiBlogCommentController::class, 'store'])
                    ->middleware(['verified', 'throttle:blog-comments'])
                    ->name('blogs.comments.store');
                Route::patch('/{comment}', [ApiBlogCommentController::class, 'update'])
                    ->whereNumber('comment')
                    ->middleware('verified')
                    ->name('blogs.comments.update');
                Route::delete('/{comment}', [ApiBlogCommentController::class, 'destroy'])
                    ->whereNumber('comment')
                    ->name('blogs.comments.destroy');
                Route::post('/{comment}/report', [ApiBlogCommentController::class, 'report'])
                    ->whereNumber('comment')
                    ->middleware('verified')
                    ->name('blogs.comments.report');
                Route::post('/{comment}/react', [ApiBlogCommentController::class, 'react'])
                    ->whereNumber('comment')
                    ->middleware('verified')
                    ->name('blogs.comments.react');

                Route::post('/subscriptions', [ApiBlogCommentSubscriptionController::class, 'store'])
                    ->name('blogs.comments.subscriptions.store');
                Route::delete('/subscriptions', [ApiBlogCommentSubscriptionController::class, 'destroy'])
                    ->name('blogs.comments.subscriptions.destroy');
            });
        });
    });

    Route::get('/polls', [PollController::class, 'index'])->name('polls.index');
    Route::get('/polls/{poll:slug}', [PollController::class, 'show'])->name('polls.show');

    Route::middleware(['auth:sanctum', 'token.throttle', 'token.activity', 'throttle:api-polls', 'usage:api-calls', 'scope:polls:vote'])->group(function () {
        Route::post('/polls/{poll:slug}/vote', [PollVoteController::class, 'store'])->middleware('verified')->name('polls.vote');
    });

    Route::middleware('section.enabled:forum')->group(function () {
        Route::get('/forum/threads', [ForumThreadController::class, 'index'])
            ->name('forum.threads.index');
        Route::get('/forum/threads/{thread:slug}', [ForumThreadController::class, 'show'])
            ->name('forum.threads.show');

        Route::middleware(['auth:sanctum', 'token.throttle', 'token.activity', 'throttle:api-forum-write', 'usage:api-calls', 'scope:forum:write'])->group(function () {
            Route::post('/forum/boards/{board:slug}/threads', [ForumThreadCommandController::class, 'store'])
                ->middleware('verified')
                ->name('forum.threads.store');

            Route::post('/forum/boards/{board:slug}/threads/{thread:slug}/posts', [ForumPostCommandController::class, 'store'])
                ->middleware('verified')
                ->name('forum.posts.store');
            Route::patch('/forum/boards/{board:slug}/threads/{thread:slug}/posts/{post}', [ForumPostCommandController::class, 'update'])
                ->middleware('verified')
                ->name('forum.posts.update');

            Route::post('/forum/boards/{board:slug}/threads/{thread:slug}/subscriptions', [ForumThreadSubscriptionController::class, 'store'])
                ->name('forum.threads.subscribe');
            Route::delete('/forum/boards/{board:slug}/threads/{thread:slug}/subscriptions', [ForumThreadSubscriptionController::class, 'destroy'])
                ->name('forum.threads.unsubscribe');

            Route::patch('/forum/boards/{board:slug}/threads/{thread:slug}', [ForumThreadCommandController::class, 'update'])
                ->middleware('verified')
                ->name('forum.threads.update');
            Route::put('/forum/boards/{board:slug}/threads/{thread:slug}/solution', [ForumThreadCommandController::class, 'solution'])
                ->middleware('verified')
                ->name('forum.threads.solution');
        });

        Route::middleware(['auth:sanctum', 'token.throttle', 'token.activity', 'throttle:api-forum-moderate', 'role:admin|editor|moderator', 'usage:api-calls', 'scope:forum:moderate'])
            ->group(function () {
                Route::patch('/forum/boards/{board:slug}/threads/{thread:slug}/publish', [ApiForumThreadModerationController::class, 'publish'])
                    ->name('forum.threads.publish');
                Route::patch('/forum/boards/{board:slug}/threads/{thread:slug}/unpublish', [ApiForumThreadModerationController::class, 'unpublish'])
                    ->name('forum.threads.unpublish');
                Route::patch('/forum/boards/{board:slug}/threads/{thread:slug}/lock', [ApiForumThreadModerationController::class, 'lock'])
                    ->name('forum.threads.lock');
                Route::patch('/forum/boards/{board:slug}/threads/{thread:slug}/unlock', [ApiForumThreadModerationController::class, 'unlock'])
                    ->name('forum.threads.unlock');
                Route::patch('/forum/boards/{board:slug}/threads/{thread:slug}/pin', [ApiForumThreadModerationController::class, 'pin'])
                    ->name('forum.threads.pin');
                Route::patch('/forum/boards/{board:slug}/threads/{thread:slug}/unpin', [ApiForumThreadModerationController::class, 'unpin'])
                    ->name('forum.threads.unpin');
                Route::delete('/forum/boards/{board:slug}/threads/{thread:slug}', [ApiForumThreadModerationController::class, 'destroy'])
                    ->name('forum.threads.destroy');
            });
    });

    Route::middleware(['section.enabled:support', 'auth:sanctum', 'token.throttle', 'token.activity', 'throttle:api-support', 'usage:api-calls'])
        ->prefix('support')
        ->as('support.')
        ->group(function () {
            // Support center endpoints: customer ticket creation, threaded messages,
            // status transitions, and post-resolution CSAT ratings. All routes are
            // Sanctum-protected and share the 'api-support' limit, which each kind of
            // call narrows with a limit of its own, in addition to the custom token
            // throttle + activity middleware.
            Route::post('/tickets', [SupportTicketController::class, 'store'])
                ->middleware(['throttle:api-support-write', 'scope:support:write'])
                ->name('tickets.store');
            Route::get('/tickets/{ticket}', [SupportTicketController::class, 'show'])
                ->middleware(['throttle:api-support-read', 'scope:support:read'])
                ->name('tickets.show');
            Route::post('/tickets/{ticket}/messages', [SupportTicketMessageController::class, 'store'])
                ->middleware(['throttle:api-support-write', 'scope:support:write'])
                ->name('tickets.messages.store');
            Route::patch('/tickets/{ticket}/status', [SupportTicketStatusController::class, 'update'])
                ->middleware(['throttle:api-support-write', 'scope:support:write'])
                ->name('tickets.status.update');
            Route::patch('/tickets/{ticket}/reopen', [SupportTicketStatusController::class, 'reopen'])
                ->middleware(['throttle:api-support-write', 'scope:support:write'])
                ->name('tickets.reopen');
            Route::post('/tickets/{ticket}/rating', [SupportTicketRatingController::class, 'store'])
                ->middleware(['throttle:api-support-rating', 'scope:support:write'])
                ->name('tickets.rating.store');
            Route::get('/attachments/{attachment}', [SupportAttachmentController::class, 'download'])
                ->middleware(['throttle:api-support-read', 'scope:support:read'])
                ->name('attachments.download');
        });
});

Route::middleware(['auth:sanctum', 'token.throttle', 'token.activity', 'usage:api-calls', 'scope:profile:read'])
    ->get('/user', UserProfileController::class)
    ->name('api.user.show');
