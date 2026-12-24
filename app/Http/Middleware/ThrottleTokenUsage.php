<?php

namespace App\Http\Middleware;

use App\Models\PersonalAccessToken;
use App\Models\TokenLog;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class ThrottleTokenUsage
{
    private const QUOTA_WINDOWS = [
        'hourly_quota' => 3600,
        'daily_quota' => 86400,
    ];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->resolveToken($request);

        if (! $token) {
            return $next($request);
        }

        $breach = $this->detectQuotaBreach($token);

        if ($breach instanceof JsonResponse) {
            return $breach;
        }

        $response = $next($request);

        foreach (array_keys(self::QUOTA_WINDOWS) as $attribute) {
            $this->forgetUsage($token->id, $attribute);
        }

        return $response;
    }

    private function forgetUsage(int $tokenId, string $attribute): void
    {
        Cache::forget($this->usageCacheKey($tokenId, $attribute));
        Cache::forget($this->retryCacheKey($tokenId, $attribute));
    }

    private function resolveToken(Request $request): ?PersonalAccessToken
    {
        $user = $request->user();

        if (! $user || ! method_exists($user, 'currentAccessToken')) {
            return null;
        }

        $token = $user->currentAccessToken();

        // A person signed in with a session (the site's own pages) has a transient token: there is no key to limit.
        return $token instanceof PersonalAccessToken ? $token : null;
    }

    private function detectQuotaBreach(PersonalAccessToken $token): ?JsonResponse
    {
        foreach (self::QUOTA_WINDOWS as $attribute => $window) {
            $limit = $token->{$attribute};

            if (! $limit) {
                continue;
            }

            $usage = $this->usageCount($token->id, $attribute, $window);

            if ($usage < $limit) {
                continue;
            }

            if ($this->retryAt($token->id, $attribute, $window) <= now()->getTimestamp()) {
                // The oldest call has left the window since the count was cached, so count again.
                $this->forgetUsage($token->id, $attribute);

                $usage = $this->usageCount($token->id, $attribute, $window);

                if ($usage < $limit) {
                    continue;
                }
            }

            return $this->buildThrottleResponse($token->id, $attribute, $limit, $usage, $window);
        }

        return null;
    }

    private function usageCount(int $tokenId, string $attribute, int $windowSeconds): int
    {
        $cacheKey = $this->usageCacheKey($tokenId, $attribute);

        return Cache::remember(
            $cacheKey,
            now()->addSeconds(min($windowSeconds, 60)),
            function () use ($tokenId, $windowSeconds) {
                return TokenLog::query()
                    ->where('personal_access_token_id', $tokenId)
                    ->where('created_at', '>=', now()->subSeconds($windowSeconds))
                    ->count();
            }
        );
    }

    /**
     * The Unix time at which the oldest call counted leaves the window. The time is what is cached,
     * not the seconds left, which would be out of date by as long as they had been in the cache.
     */
    private function retryAt(int $tokenId, string $attribute, int $windowSeconds): int
    {
        $cacheKey = $this->retryCacheKey($tokenId, $attribute);

        return Cache::remember(
            $cacheKey,
            now()->addSeconds(min($windowSeconds, 60)),
            function () use ($tokenId, $windowSeconds) {
                $oldestLog = TokenLog::query()
                    ->where('personal_access_token_id', $tokenId)
                    ->where('created_at', '>=', now()->subSeconds($windowSeconds))
                    ->oldest()
                    ->first();

                if (! $oldestLog || ! $oldestLog->created_at) {
                    return now()->getTimestamp();
                }

                // A call that is exactly as old as the window still counts, hence the second more.
                return $oldestLog->created_at->getTimestamp() + $windowSeconds + 1;
            }
        );
    }

    private function buildThrottleResponse(
        int $tokenId,
        string $attribute,
        int $limit,
        int $usage,
        int $windowSeconds
    ): JsonResponse {
        $period = $attribute === 'hourly_quota' ? 'hour' : 'day';
        $retryAfter = max(1, $this->retryAt($tokenId, $attribute, $windowSeconds) - now()->getTimestamp());

        $response = response()->json([
            'message' => 'API quota exceeded for this token.',
            'limit' => $limit,
            'usage' => $usage,
            'period' => $period,
            'retry_after' => $retryAfter,
        ], Response::HTTP_TOO_MANY_REQUESTS);

        $response->headers->set('Retry-After', (string) $retryAfter);

        return $response;
    }

    private function usageCacheKey(int $tokenId, string $attribute): string
    {
        return sprintf('tokens:usage:%d:%s', $tokenId, $attribute);
    }

    private function retryCacheKey(int $tokenId, string $attribute): string
    {
        return sprintf('tokens:retry:%d:%s', $tokenId, $attribute);
    }
}
