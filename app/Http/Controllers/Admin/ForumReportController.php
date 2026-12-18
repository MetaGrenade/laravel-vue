<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\InteractsWithInertiaPagination;
use App\Http\Controllers\Controller;
use App\Models\ForumBoard;
use App\Models\ForumPostReport;
use App\Models\ForumThreadReport;
use App\Support\Localization\DateFormatter;
use App\Support\Search\LikePattern;
use App\Support\Text\PlainText;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ForumReportController extends Controller
{
    use InteractsWithInertiaPagination;

    public function index(Request $request): Response
    {
        $reasons = config('forum.report_reasons', []);

        $validated = $request->validate([
            'type' => ['nullable', 'string', Rule::in(['all', 'thread', 'post'])],
            'status' => ['nullable', 'string', Rule::in(array_merge(['all'], ForumThreadReport::STATUSES))],
            'reason_category' => ['nullable', 'string', Rule::in(array_keys($reasons))],
            'board_id' => ['nullable', 'integer', 'exists:forum_boards,id'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $type = $validated['type'] ?? 'all';
        $status = $validated['status'] ?? ForumThreadReport::STATUS_PENDING;
        $reasonCategory = $validated['reason_category'] ?? null;
        $boardId = $validated['board_id'] ?? null;
        $search = isset($validated['search']) ? trim((string) $validated['search']) : null;
        $search = $search === '' ? null : $search;
        $perPage = isset($validated['per_page']) ? (int) $validated['per_page'] : 25;
        $perPage = max(5, min(100, $perPage));
        $page = max(1, (int) $request->query('page', 1));

        $formatter = DateFormatter::for($request->user());

        // Where a moderator goes to warn or ban the author of what was reported (docs/moderation.md); none for somebody who may do neither,
        // or may not open that page.
        $moderate = fn (?int $authorId, string $subject) => $authorId !== null
            && $authorId !== $request->user()?->id
            && $request->user()?->can('users.acp.view')
            && ($request->user()->can('users.acp.warn') || $request->user()->can('users.acp.ban'))
            ? route('acp.users.moderation.show', ['user' => $authorId, 'subject' => $subject])
            : null;

        // The database picks the page (threads' reports and posts' reports together, newest first) and only that page's reports are read in full.
        // Every report that matched used to be read, with its thread, board, post and people, only to throw all but one page away.
        $paginator = $this->reportKeys($type, $status, $reasonCategory, $boardId, $search)
            ->paginate($perPage, ['*'], 'page', $page)
            ->withQueryString();

        $keys = $paginator->getCollection();
        $threadReports = $this->threadReports($keys->where('kind', 'thread')->pluck('id')->all());
        $postReports = $this->postReports($keys->where('kind', 'post')->pluck('id')->all());

        // A report deleted between the two reads leaves a short page rather than a broken one.
        $sliced = $keys
            ->map(function (object $key) use ($threadReports, $postReports, $formatter, $moderate) {
                if ($key->kind === 'thread') {
                    $report = $threadReports->get($key->id);

                    return $report === null ? null : $this->threadRow($report, $formatter, $moderate);
                }

                $report = $postReports->get($key->id);

                return $report === null ? null : $this->postRow($report, $formatter, $moderate);
            })
            ->filter()
            ->values();
        $threadCounts = ForumThreadReport::query()
            ->select('status', DB::raw('count(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $postCounts = ForumPostReport::query()
            ->select('status', DB::raw('count(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $statusSummary = [];

        foreach (ForumThreadReport::STATUSES as $statusKey) {
            $threadCount = (int) ($threadCounts[$statusKey] ?? 0);
            $postCount = (int) ($postCounts[$statusKey] ?? 0);

            $statusSummary[$statusKey] = [
                'threads' => $threadCount,
                'posts' => $postCount,
                'total' => $threadCount + $postCount,
            ];
        }

        $boards = ForumBoard::query()
            ->orderBy('title')
            ->get(['id', 'title', 'slug']);

        return Inertia::render('acp/ForumReports', [
            'reports' => array_merge([
                'data' => $sliced->all(),
            ], $this->inertiaPagination($paginator)),
            'filters' => [
                'type' => $type,
                'status' => $status,
                'reason_category' => $reasonCategory,
                'board_id' => $boardId,
                'search' => $search,
                'per_page' => $perPage,
            ],
            'reportReasons' => collect($reasons)
                ->map(fn (array $reason, string $key) => [
                    'value' => $key,
                    'label' => $reason['label'] ?? Str::title(str_replace('_', ' ', $key)),
                ])
                ->values()
                ->all(),
            'boards' => $boards->map(fn (ForumBoard $board) => [
                'id' => $board->id,
                'title' => $board->title,
                'slug' => $board->slug,
            ])->all(),
            'statusSummary' => $statusSummary,
        ]);
    }

    public function bulkUpdateStatus(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->can('forums.acp.view'), 403);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(ForumThreadReport::STATUSES)],
            'reports' => ['required', 'array', 'min:1'],
            'reports.*.id' => ['required', 'integer'],
            'reports.*.type' => ['required', 'string', Rule::in(['thread', 'post'])],
        ]);

        $normalized = collect($validated['reports'])
            ->map(function (array $report) {
                return [
                    'id' => (int) $report['id'],
                    'type' => $report['type'],
                ];
            })
            ->unique(fn (array $report) => $report['type'].'-'.$report['id'])
            ->values();

        if ($normalized->isEmpty()) {
            return back()->with('success', 'No forum reports required updates.');
        }

        $timestamp = now();
        $userId = optional($request->user())->id;
        $updatedCount = 0;

        $threadIds = $normalized
            ->where('type', 'thread')
            ->pluck('id')
            ->all();

        if (! empty($threadIds)) {
            ForumThreadReport::query()
                ->whereIn('id', $threadIds)
                ->get()
                ->each(function (ForumThreadReport $report) use ($validated, $timestamp, $userId, &$updatedCount) {
                    $report->forceFill([
                        'status' => $validated['status'],
                        'reviewed_at' => $validated['status'] === ForumThreadReport::STATUS_PENDING ? null : $timestamp,
                        'reviewed_by' => $validated['status'] === ForumThreadReport::STATUS_PENDING ? null : $userId,
                    ])->save();

                    if ($report->wasChanged(['status', 'reviewed_at', 'reviewed_by'])) {
                        $updatedCount++;
                    }
                });
        }

        $postIds = $normalized
            ->where('type', 'post')
            ->pluck('id')
            ->all();

        if (! empty($postIds)) {
            ForumPostReport::query()
                ->whereIn('id', $postIds)
                ->get()
                ->each(function (ForumPostReport $report) use ($validated, $timestamp, $userId, &$updatedCount) {
                    $report->forceFill([
                        'status' => $validated['status'],
                        'reviewed_at' => $validated['status'] === ForumPostReport::STATUS_PENDING ? null : $timestamp,
                        'reviewed_by' => $validated['status'] === ForumPostReport::STATUS_PENDING ? null : $userId,
                    ])->save();

                    if ($report->wasChanged(['status', 'reviewed_at', 'reviewed_by'])) {
                        $updatedCount++;
                    }
                });
        }

        $message = match ($updatedCount) {
            0 => 'No forum reports required updates.',
            1 => 'Updated 1 forum report.',
            default => "Updated {$updatedCount} forum reports.",
        };

        return back()->with('success', $message);
    }

    public function updateThread(Request $request, ForumThreadReport $report): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(ForumThreadReport::STATUSES)],
            'moderation_action' => ['nullable', 'string', Rule::in(['none', 'lock_thread', 'unlock_thread', 'unpublish_thread', 'republish_thread'])],
        ]);

        $status = $validated['status'];
        $moderationAction = $validated['moderation_action'] ?? 'none';
        $moderationAction = $moderationAction === 'none' ? null : $moderationAction;

        $this->guardReportContentAction($moderationAction);

        $report->forceFill([
            'status' => $status,
            'reviewed_at' => $status === ForumThreadReport::STATUS_PENDING ? null : now(),
            'reviewed_by' => $status === ForumThreadReport::STATUS_PENDING ? null : optional($request->user())->id,
        ])->save();

        $thread = $report->thread;

        if ($thread) {
            match ($moderationAction) {
                'lock_thread' => $thread->forceFill(['is_locked' => true])->save(),
                'unlock_thread' => $thread->forceFill(['is_locked' => false])->save(),
                'unpublish_thread' => $thread->forceFill(['is_published' => false])->save(),
                'republish_thread' => $thread->forceFill(['is_published' => true])->save(),
                default => null,
            };
        }

        return back()->with('success', 'Thread report updated.');
    }

    public function updatePost(Request $request, ForumPostReport $report): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(ForumPostReport::STATUSES)],
            'moderation_action' => ['nullable', 'string', Rule::in(['none', 'delete_post'])],
        ]);

        $status = $validated['status'];
        $moderationAction = $validated['moderation_action'] ?? 'none';
        $moderationAction = $moderationAction === 'none' ? null : $moderationAction;

        $this->guardReportContentAction($moderationAction);

        $report->forceFill([
            'status' => $status,
            'reviewed_at' => $status === ForumPostReport::STATUS_PENDING ? null : now(),
            'reviewed_by' => $status === ForumPostReport::STATUS_PENDING ? null : optional($request->user())->id,
        ])->save();

        if ($moderationAction === 'delete_post') {
            $report->post?->delete();
        }

        return back()->with('success', 'Post report updated.');
    }

    /**
     * The reports that match the filters, as the least that can be counted and ordered: which kind each is, its id and when it was made.
     * Reports of threads and of posts are two tables, read here as one list so that the database counts it and cuts a page out of it.
     * Newest first; reports made in the same second list a thread's before a post's, and the later id first.
     */
    private function reportKeys(string $type, string $status, ?string $reasonCategory, ?int $boardId, ?string $search): QueryBuilder
    {
        $sources = [];

        if ($type === 'all' || $type === 'thread') {
            $threads = ForumThreadReport::query()->whereHas('thread');

            if ($status !== 'all') {
                $threads->where('status', $status);
            }

            if ($reasonCategory !== null) {
                $threads->where('reason_category', $reasonCategory);
            }

            if ($boardId !== null) {
                $threads->whereHas('thread', fn ($query) => $query->where('forum_board_id', $boardId));
            }

            if ($search !== null) {
                $threads->whereHas('thread', fn ($query) => $query->whereRaw(LikePattern::clause('title'), [LikePattern::contains($search)]));
            }

            $sources[] = $threads->toBase()->select('id', 'created_at')->selectRaw("'thread' as kind");
        }

        if ($type === 'all' || $type === 'post') {
            $posts = ForumPostReport::query()->whereHas('post');

            if ($status !== 'all') {
                $posts->where('status', $status);
            }

            if ($reasonCategory !== null) {
                $posts->where('reason_category', $reasonCategory);
            }

            if ($boardId !== null) {
                $posts->whereHas('post.thread', fn ($query) => $query->where('forum_board_id', $boardId));
            }

            if ($search !== null) {
                $posts->whereHas('post.thread', fn ($query) => $query->whereRaw(LikePattern::clause('title'), [LikePattern::contains($search)]));
            }

            $sources[] = $posts->toBase()->select('id', 'created_at')->selectRaw("'post' as kind");
        }

        $union = array_shift($sources);

        foreach ($sources as $source) {
            $union->unionAll($source);
        }

        return DB::query()
            ->fromSub($union, 'reports')
            ->orderByDesc('created_at')
            ->orderByDesc('kind')
            ->orderByDesc('id');
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, ForumThreadReport>
     */
    private function threadReports(array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        return ForumThreadReport::query()
            ->with([
                'thread:id,forum_board_id,user_id,title,slug,is_locked,is_published',
                'thread.board:id,title,slug,forum_category_id',
                'reporter:id,nickname,email',
                'reviewer:id,nickname,email',
            ])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, ForumPostReport>
     */
    private function postReports(array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        return ForumPostReport::query()
            ->with([
                'post:id,forum_thread_id,user_id,body',
                'post.thread:id,forum_board_id,title,slug,is_locked,is_published',
                'post.thread.board:id,title,slug,forum_category_id',
                'post.author:id,nickname,email',
                'reporter:id,nickname,email',
                'reviewer:id,nickname,email',
            ])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  Closure(?int, string): ?string  $moderate
     * @return array<string, mixed>
     */
    private function threadRow(ForumThreadReport $report, DateFormatter $formatter, Closure $moderate): array
    {
        $thread = $report->thread;

        return [
            'id' => $report->id,
            'type' => 'thread',
            'moderate_url' => $thread ? $moderate($thread->getAttribute('user_id'), 'forum_thread:'.$thread->getKey()) : null,
            'status' => $report->status,
            'reason_category' => $report->reason_category,
            'reason' => $report->reason,
            'evidence_url' => $report->evidence_url,
            'created_at' => $formatter->iso($report->created_at),
            'reviewed_at' => $formatter->iso($report->reviewed_at),
            'reporter' => $report->reporter ? [
                'id' => $report->reporter->id,
                'nickname' => $report->reporter->nickname,
                'email' => $report->reporter->email,
            ] : null,
            'reviewer' => $report->reviewer ? [
                'id' => $report->reviewer->id,
                'nickname' => $report->reviewer->nickname,
                'email' => $report->reviewer->email,
            ] : null,
            'thread' => $thread ? [
                'id' => $thread->id,
                'title' => $thread->title,
                'slug' => $thread->slug,
                'is_locked' => (bool) $thread->is_locked,
                'is_published' => (bool) $thread->is_published,
                'board' => $thread->board ? [
                    'id' => $thread->board->id,
                    'title' => $thread->board->title,
                    'slug' => $thread->board->slug,
                ] : null,
            ] : null,
        ];
    }

    /**
     * @param  Closure(?int, string): ?string  $moderate
     * @return array<string, mixed>
     */
    private function postRow(ForumPostReport $report, DateFormatter $formatter, Closure $moderate): array
    {
        $post = $report->post;
        $thread = $post?->thread;

        return [
            'id' => $report->id,
            'type' => 'post',
            'moderate_url' => $post ? $moderate($post->getAttribute('user_id'), 'forum_post:'.$post->getKey()) : null,
            'status' => $report->status,
            'reason_category' => $report->reason_category,
            'reason' => $report->reason,
            'evidence_url' => $report->evidence_url,
            'created_at' => $formatter->iso($report->created_at),
            'reviewed_at' => $formatter->iso($report->reviewed_at),
            'reporter' => $report->reporter ? [
                'id' => $report->reporter->id,
                'nickname' => $report->reporter->nickname,
                'email' => $report->reporter->email,
            ] : null,
            'reviewer' => $report->reviewer ? [
                'id' => $report->reviewer->id,
                'nickname' => $report->reviewer->nickname,
                'email' => $report->reviewer->email,
            ] : null,
            'post' => $post ? [
                'id' => $post->id,
                'body_preview' => PlainText::excerpt($post->body, 160),
                'author' => $post->author ? [
                    'id' => $post->author->id,
                    'nickname' => $post->author->nickname,
                    'email' => $post->author->email,
                ] : null,
            ] : null,
            'thread' => $thread ? [
                'id' => $thread->id,
                'title' => $thread->title,
                'slug' => $thread->slug,
                'is_locked' => (bool) $thread->is_locked,
                'is_published' => (bool) $thread->is_published,
                'board' => $thread->board ? [
                    'id' => $thread->board->id,
                    'title' => $thread->board->title,
                    'slug' => $thread->board->slug,
                ] : null,
            ] : null,
        ];
    }

    private function guardReportContentAction(?string $action): void
    {
        $permission = match ($action) {
            'lock_thread', 'unlock_thread' => 'forums.acp.lock',
            'unpublish_thread', 'republish_thread' => 'forums.acp.publish',
            'delete_post' => 'forums.acp.delete',
            default => null,
        };

        if ($permission === null) {
            return;
        }

        abort_unless(request()->user()?->can($permission), 403);
    }
}
