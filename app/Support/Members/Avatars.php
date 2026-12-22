<?php

namespace App\Support\Members;

use App\Models\User;
use App\Support\Commerce\Catalogue\ImageProcessor;
use App\Support\Commerce\Catalogue\ImageRejected;
use finfo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Members' pictures. Every one is a file of the site's own, on the public disk (docs/members.md#pictures).
 *
 * A member used to give the address of a picture anywhere on the web, and every page that showed it made each visitor's browser ask
 * that host for it, which told the host (that the member chose) the visitor's IP address and the page they were on. Now a picture is
 * an upload, or the provider's picture copied once by the server when an account is made through Google, Discord or Steam or linked
 * to one. Either way it is decoded and drawn again as a square WebP ({@see ImageProcessor::square()}), so nothing of the file that was
 * sent is served, and kept under a name nobody can guess (`avatars/{40 random letters and digits}.webp`).
 *
 * The row keeps the path (`users.avatar_path`); `User::$avatar_url` is the address of that file, or null for initials.
 */
class Avatars
{
    /** Where pictures are kept, on the public disk. */
    public const DIRECTORY = 'avatars';

    /** The shape of every name this class makes. Only such a path is ever deleted because a row names it. */
    private const PATH = '#^avatars/[A-Za-z0-9]{40}\.webp$#D';

    /** What a file has to be, read from its bytes (not its name, nor the type the browser claimed). */
    private const TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function __construct(private readonly ImageProcessor $images) {}

    /** The largest upload, in kilobytes. */
    public static function maxKilobytes(): int
    {
        return max(1, (int) config('avatars.max_kilobytes', 2048));
    }

    public function isAvatarPath(?string $path): bool
    {
        return self::isPath($path);
    }

    /** The address of a stored picture, or null when there is none (the page then shows initials). */
    public function url(?string $path): ?string
    {
        return self::addressOf($path);
    }

    /** {@see self::url()}, for the model, which asks for every member it serialises. */
    public static function addressOf(?string $path): ?string
    {
        return self::isPath($path) ? Storage::disk('public')->url((string) $path) : null;
    }

    private static function isPath(?string $path): bool
    {
        return is_string($path) && preg_match(self::PATH, $path) === 1;
    }

    /**
     * Draw a picture again and keep it. Nothing points at it yet: {@see self::give()} does that.
     *
     * @return string The path of the new file.
     *
     * @throws ImageRejected When it is not a picture the site takes.
     */
    public function store(string $bytes): string
    {
        $type = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes));

        if (! in_array($type, self::TYPES, true)) {
            throw new ImageRejected(__('forms.images.type'));
        }

        $webp = $this->images->square($bytes, max(1, (int) config('avatars.size', 256)));
        $path = self::DIRECTORY.'/'.Str::random(40).'.webp';

        // The public disk does not throw: a file it could not write is `false`.
        if (! Storage::disk('public')->put($path, $webp)) {
            throw new RuntimeException("The picture could not be written to $path on the public disk.");
        }

        return $path;
    }

    /**
     * Make a stored picture the member's (or take theirs away, with null) and delete the one they had.
     *
     * The member's row is locked while it changes, so that two uploads at once leave one picture and delete the other's file, rather
     * than both deleting the first one and leaving a file nothing names.
     */
    public function give(User $user, ?string $path): void
    {
        $previous = DB::transaction(function () use ($user, $path): ?string {
            $current = User::query()->whereKey($user->getKey())->lockForUpdate()->value('avatar_path');

            $this->write($user, $path);

            return is_string($current) ? $current : null;
        });

        if ($previous !== $path) {
            $this->delete($previous);
        }
    }

    /**
     * Write the path on the row whatever the model in hand believed it was (it may have been read before another request changed it),
     * and bring the model up to date.
     */
    private function write(User $user, ?string $path): void
    {
        User::query()->whereKey($user->getKey())->update(['avatar_path' => $path, 'updated_at' => now()]);

        $user->setAttribute('avatar_path', $path);
        $user->syncOriginalAttribute('avatar_path');
    }

    /** Take the member's picture away: they are shown with their initials. */
    public function remove(User $user): void
    {
        $this->give($user, null);
    }

    /**
     * Delete a picture's file. Nothing happens for no picture, or for a path that is not one this class made.
     */
    public function delete(?string $path): void
    {
        if (! $this->isAvatarPath($path)) {
            return;
        }

        try {
            if (! Storage::disk('public')->delete((string) $path)) {
                report(new RuntimeException("The picture $path could not be deleted from the public disk."));
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Copy the picture a provider gave at sign-in, for a member who has none. Only from that provider's own hosts
     * ({@see self::isProviderPicture()}), with a time limit and a size limit, and drawn again like an upload. Anything that goes wrong
     * leaves the member with their initials and the sign-in goes on.
     *
     * @return bool Whether the member now has the provider's picture.
     */
    public function copyFromProvider(User $user, string $provider, ?string $url): bool
    {
        if ($url === null || $url === '' || User::query()->whereKey($user->getKey())->value('avatar_path') !== null) {
            return false;
        }

        if (! $this->isProviderPicture($provider, $url)) {
            Log::info('A provider picture was not copied: its address is not one of the provider\'s own hosts (config/avatars.php).', [
                'provider' => $provider,
                'host' => parse_url($url, PHP_URL_HOST),
            ]);

            return false;
        }

        $limit = self::maxKilobytes() * 1024;

        try {
            $response = Http::timeout(max(1, (int) config('avatars.provider_timeout', 5)))
                ->connectTimeout(3)
                ->accept('image/*')
                ->withOptions([
                    // A redirect could lead anywhere: the address that was checked is the only one asked.
                    'allow_redirects' => false,
                    // Stop as soon as the file says, or turns out, to be too large, rather than read it all first.
                    'on_headers' => function (ResponseInterface $response) use ($limit): void {
                        if ((int) $response->getHeaderLine('Content-Length') > $limit) {
                            throw new RuntimeException('The provider picture is larger than the limit.');
                        }
                    },
                    'progress' => function (int|float $expected, int|float $received) use ($limit): void {
                        if ($received > $limit) {
                            throw new RuntimeException('The provider picture is larger than the limit.');
                        }
                    },
                ])
                ->get($url);

            $bytes = $response->body();

            if (! $response->successful() || $bytes === '' || strlen($bytes) > $limit) {
                Log::info('A provider picture was not copied: the provider answered '.$response->status().' with '.strlen($bytes).' bytes.', ['provider' => $provider]);

                return false;
            }

            $path = $this->store($bytes);
        } catch (Throwable $exception) {
            Log::info('A provider picture was not copied: '.$exception->getMessage(), ['provider' => $provider]);

            return false;
        }

        // The member may have uploaded one of their own while the copy was made: theirs stays.
        $given = DB::transaction(function () use ($user, $path): bool {
            if (User::query()->whereKey($user->getKey())->lockForUpdate()->value('avatar_path') !== null) {
                return false;
            }

            $this->write($user, $path);

            return true;
        });

        if (! $given) {
            $this->delete($path);
        }

        return $given;
    }

    /**
     * Whether an address is a picture on one of the provider's own hosts: https, the standard port, no name or password in it, and a
     * host that is exactly one of the names in config/avatars.php. Nothing else is ever fetched.
     */
    public function isProviderPicture(string $provider, string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        $hosts = config('avatars.provider_hosts.'.$provider);

        return is_array($hosts) && in_array(strtolower((string) ($parts['host'] ?? '')), array_map('strtolower', $hosts), true);
    }
}
