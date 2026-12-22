<?php

namespace App\Support\Security;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;

class TwoFactorAuthenticator
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const DEFAULT_DIGITS = 6;

    private const DEFAULT_PERIOD = 30;

    /** How many periods either side of now a code is accepted for, for a phone whose clock is a little out. */
    private const DEFAULT_WINDOW = 1;

    /**
     * Wrong codes, of either kind, that one account may send in an hour, at sign-in and wherever else a code is asked for. A limit
     * of five a minute would by itself let somebody try 7,200 six-digit codes a day, with three in a million right at any moment.
     */
    public const WRONG_CODES_AN_HOUR = 20;

    /** How many recovery codes a new set contains. Fewer than this means some have been used. */
    public const RECOVERY_SET_SIZE = 8;

    /**
     * The session flash that lets the Security page carry the codes themselves, for the one request after it is set. It is set when a
     * set has just been made (turning two-factor on, a new set) and by `security.recovery-codes.show`, which asks for the password. Any
     * other load of the page sends how many are left and nothing else.
     */
    public const SHOW_RECOVERY_CODES = 'show_recovery_codes';

    /**
     * Generate a new base32-encoded secret for TOTP.
     */
    public static function generateSecret(int $length = 32): string
    {
        $randomBytes = random_bytes($length);

        return self::base32Encode($randomBytes);
    }

    /**
     * Generate recovery codes for the authenticated user.
     *
     * @return list<string>
     */
    public static function generateRecoveryCodes(int $count = self::RECOVERY_SET_SIZE): array
    {
        return collect(range(1, $count))
            ->map(fn () => Str::upper(Str::random(4)).'-'.Str::upper(Str::random(4)).'-'.Str::upper(Str::random(4)))
            ->all();
    }

    /**
     * Create an otpauth URI that can be converted into a QR code.
     */
    public static function makeQrCodeUrl(User $user, string $secret): string
    {
        $issuer = rawurlencode(config('app.name'));
        $accountName = rawurlencode($user->email ?? $user->nickname);

        return sprintf('otpauth://totp/%s:%s?secret=%s&issuer=%s', $issuer, $accountName, $secret, $issuer);
    }

    /**
     * The setup link as a QR code for an authenticator app to scan: an SVG drawn here, as a `data:` address for an `<img>`. The link holds
     * the secret, so the code is never made by a QR website or a script from elsewhere, which would be handed the secret. Dark modules on
     * white with a quiet zone, which every app reads on a light or a dark page.
     */
    public static function makeQrCodeSvg(string $otpauthUrl, int $size = 192): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($size, 2), new SvgImageBackEnd)))->writeString($otpauthUrl);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /**
     * Generate a TOTP code for the provided timestamp.
     */
    public static function code(string $secret, ?int $timestamp = null, int $digits = self::DEFAULT_DIGITS): string
    {
        $timestamp ??= Carbon::now()->getTimestamp();
        $timeSlice = (int) floor($timestamp / self::DEFAULT_PERIOD);

        return self::generateCodeForSlice($secret, $timeSlice, $digits);
    }

    /**
     * Verify a provided code against the secret. This says only that the code is right: whatever lets somebody in on the strength of
     * it must also claimStep() what matchingStep() found, or the same code does it again.
     */
    public static function verify(string $secret, string $code, int $window = self::DEFAULT_WINDOW, ?int $timestamp = null): bool
    {
        return self::matchingStep($secret, $code, $window, $timestamp) !== null;
    }

    /**
     * The 30-second step the code belongs to, or null when it is not a code of this secret from around now.
     */
    public static function matchingStep(string $secret, string $code, int $window = self::DEFAULT_WINDOW, ?int $timestamp = null): ?int
    {
        $normalizedCode = preg_replace('/\s+/', '', $code);

        if (! preg_match('/^\d{6}$/', $normalizedCode)) {
            return null;
        }

        $timestamp ??= Carbon::now()->getTimestamp();
        $timeSlice = (int) floor($timestamp / self::DEFAULT_PERIOD);

        for ($i = -$window; $i <= $window; $i++) {
            $calculated = self::generateCodeForSlice($secret, $timeSlice + $i);

            if (hash_equals($calculated, $normalizedCode)) {
                return $timeSlice + $i;
            }
        }

        return null;
    }

    /** The name wrong codes are counted under, by account, so that a new session or another address brings no new tries. */
    public static function wrongCodesKey(User $user): string
    {
        return 'two-factor-wrong:'.$user->getKey();
    }

    /**
     * Uses up the code of one step for this member: false when it has been accepted before (RFC 6238, section 5.2). It is remembered
     * in the cache for as long as the code could still be accepted. Cache::add writes only what is not there yet, in one step, so two
     * requests with one code cannot both be told it is new.
     */
    public static function claimStep(User $user, int $step): bool
    {
        // Setting two-factor up again makes a new secret, whose codes are not the old ones: it is part of the name.
        $name = 'two-factor:used:'.$user->getKey().':'.hash('sha256', (string) $user->two_factor_secret).':'.$step;

        return Cache::add($name, true, (2 * self::DEFAULT_WINDOW + 1) * self::DEFAULT_PERIOD);
    }

    /**
     * Uses a recovery code up: false when the member has no such code, which includes one that another request has just used.
     *
     * The codes are one column, so the row is changed only if it still holds what was read. Two requests with one code cannot both
     * be let in, and two with different codes cannot bring either code back.
     */
    public static function useRecoveryCode(User $user, string $code): bool
    {
        // A write that changes nothing means another request changed the codes, and there are only so many to use up.
        for ($attempt = 0; $attempt <= self::RECOVERY_SET_SIZE; $attempt++) {
            $stored = User::query()->whereKey($user->getKey())->value('two_factor_recovery_codes');
            $codes = self::decryptRecoveryCodes($stored);

            if (! in_array($code, $codes, true)) {
                return false;
            }

            $written = User::query()
                ->whereKey($user->getKey())
                ->where('two_factor_recovery_codes', $stored)
                ->update(['two_factor_recovery_codes' => self::encryptRecoveryCodes(array_values(array_diff($codes, [$code])))]);

            if ($written === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Decrypt a stored secret.
     */
    public static function decryptSecret(?string $encryptedSecret): ?string
    {
        if (empty($encryptedSecret)) {
            return null;
        }

        return Crypt::decryptString($encryptedSecret);
    }

    /**
     * A confirmed account should be asked for a new set when this is true: none are stored, they cannot be read, or some have been used.
     */
    public static function needsNewRecoveryCodes(?string $encryptedRecoveryCodes): bool
    {
        return count(self::readRecoveryCodes($encryptedRecoveryCodes)) < self::RECOVERY_SET_SIZE;
    }

    /**
     * The codes that are stored, or none when there are none or they cannot be read (a key that was changed, a value that is not a list).
     * Nothing that sends the codes anywhere should call this without a reason: counting them does not need them handed over.
     *
     * @return list<string>
     */
    public static function readRecoveryCodes(?string $encryptedRecoveryCodes): array
    {
        try {
            $codes = self::decryptRecoveryCodes($encryptedRecoveryCodes);
        } catch (DecryptException|JsonException) {
            return [];
        }

        return array_values(array_filter($codes, is_string(...)));
    }

    /**
     * Decrypt stored recovery codes.
     *
     * @return list<string>
     */
    public static function decryptRecoveryCodes(?string $encryptedRecoveryCodes): array
    {
        if (empty($encryptedRecoveryCodes)) {
            return [];
        }

        $decoded = Crypt::decryptString($encryptedRecoveryCodes);

        return json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Encrypt recovery codes for storage.
     */
    public static function encryptRecoveryCodes(array $recoveryCodes): string
    {
        return Crypt::encryptString(json_encode($recoveryCodes, JSON_THROW_ON_ERROR));
    }

    /**
     * Encrypt a secret for storage.
     */
    public static function encryptSecret(string $secret): string
    {
        return Crypt::encryptString($secret);
    }

    private static function generateCodeForSlice(string $secret, int $timeSlice, int $digits = self::DEFAULT_DIGITS): string
    {
        $binarySecret = self::base32Decode($secret);
        $time = pack('N*', 0).pack('N*', $timeSlice);
        $hash = hash_hmac('sha1', $time, $binarySecret, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;
        $mod = $value % (10 ** $digits);

        return str_pad((string) $mod, $digits, '0', STR_PAD_LEFT);
    }

    private static function base32Encode(string $binary): string
    {
        $binaryLength = strlen($binary);
        $bits = '';

        for ($i = 0; $i < $binaryLength; $i++) {
            $bits .= str_pad(decbin(ord($binary[$i])), 8, '0', STR_PAD_LEFT);
        }

        $chunks = str_split($bits, 5);
        $encoded = '';

        foreach ($chunks as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }

            $index = bindec($chunk);
            $encoded .= self::BASE32_ALPHABET[$index];
        }

        return $encoded;
    }

    private static function base32Decode(string $base32): string
    {
        $base32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $base32));
        $bits = '';

        foreach (str_split($base32) as $char) {
            $position = strpos(self::BASE32_ALPHABET, $char);

            if ($position === false) {
                continue;
            }

            $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
        }

        $chunks = str_split($bits, 8);
        $binary = '';

        foreach ($chunks as $chunk) {
            if (strlen($chunk) === 8) {
                $binary .= chr(bindec($chunk));
            }
        }

        return $binary;
    }
}
