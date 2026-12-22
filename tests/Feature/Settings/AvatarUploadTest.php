<?php

namespace Tests\Feature\Settings;

use App\Models\Blog;
use App\Models\User;
use App\Support\Members\Avatars;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A member's picture is an upload in Settings -> Profile, drawn again as a square WebP and kept on the public disk under a name nobody
 * can guess; it can be replaced and removed, and the file goes with it, and with the account (docs/members.md#pictures).
 */
class AvatarUploadTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    #[Test]
    public function a_picture_is_kept_as_a_square_webp_under_a_name_nobody_can_guess(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)
            ->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('holiday.jpg', 900, 600)])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('status', 'avatar-updated');

        $path = (string) $member->refresh()->avatar_path;

        $this->assertMatchesRegularExpression('#^avatars/[A-Za-z0-9]{40}\.webp$#', $path);
        $this->assertStringNotContainsString('holiday', $path);
        Storage::disk('public')->assertExists($path);

        $size = getimagesizefromstring((string) Storage::disk('public')->get($path));
        $this->assertIsArray($size);
        $this->assertSame([256, 256, IMAGETYPE_WEBP], [$size[0], $size[1], $size[2]], 'the middle of a wide picture, cut square and made 256 pixels');

        $this->assertSame(Storage::disk('public')->url($path), $member->avatar_url);
    }

    #[Test]
    public function a_small_picture_is_not_enlarged(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('tiny.png', 40, 60)])->assertSessionHasNoErrors();

        $size = getimagesizefromstring((string) Storage::disk('public')->get((string) $member->refresh()->avatar_path));
        $this->assertIsArray($size);
        $this->assertSame([40, 40], [$size[0], $size[1]]);
    }

    #[Test]
    public function nothing_of_the_file_that_was_sent_is_served(): void
    {
        $member = User::factory()->create();

        // A real PNG with a script after its end: browsers and some tools read on past the picture.
        $png = self::png(300, 300);
        $file = $this->file($png.'<script>alert(document.cookie)</script>', 'a.png', 'image/png');

        $this->actingAs($member)->post(route('profile.avatar.update'), ['avatar' => $file])->assertSessionHasNoErrors();

        $stored = (string) Storage::disk('public')->get((string) $member->refresh()->avatar_path);

        $this->assertStringStartsWith('RIFF', $stored);
        $this->assertSame('WEBP', substr($stored, 8, 4));
        $this->assertStringNotContainsString('<script>', $stored);
        $this->assertNotSame($png, $stored);
    }

    #[Test]
    public function what_is_not_a_picture_is_refused_whatever_it_is_called_or_claims_to_be(): void
    {
        $member = User::factory()->create();

        $files = [
            'text named as a picture' => $this->file('just some words, not a picture', 'me.png', 'image/png'),
            'a page named as a picture' => $this->file('<html><body><img src=x onerror=alert(1)></body></html>', 'me.jpg', 'image/jpeg'),
            'a drawing that can carry script' => $this->file('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'me.svg', 'image/svg+xml'),
            'a damaged picture' => $this->file("\x89PNG\r\n\x1a\n".str_repeat("\0", 64), 'me.png', 'image/png'),
        ];

        foreach ($files as $what => $file) {
            $this->actingAs($member)
                ->from(route('profile.edit'))
                ->post(route('profile.avatar.update'), ['avatar' => $file])
                ->assertRedirect(route('profile.edit'))
                ->assertSessionHasErrors('avatar');

            $this->assertNull($member->refresh()->avatar_path, $what);
        }

        $this->assertSame([], Storage::disk('public')->allFiles(), 'nothing was kept');
    }

    #[Test]
    public function a_file_over_the_limit_is_refused_with_the_limit_in_the_words(): void
    {
        config(['avatars.max_kilobytes' => 1024]);
        $member = User::factory()->create();

        $this->actingAs($member)
            ->from(route('profile.edit'))
            ->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('big.png', 100, 100)->size(1025)])
            ->assertSessionHasErrors('avatar');

        $this->assertSame('That file is larger than 1 MB. Choose a smaller picture.', session('errors')->first('avatar'));
        $this->assertNull($member->refresh()->avatar_path);

        $this->actingAs($member)
            ->from(route('profile.edit'))
            ->post(route('profile.avatar.update'), [])
            ->assertSessionHasErrors(['avatar' => 'Choose a picture to upload.']);
    }

    #[Test]
    public function a_new_picture_replaces_the_old_file_and_a_refused_one_leaves_it(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('one.png', 100, 100)]);
        $first = (string) $member->refresh()->avatar_path;

        $this->actingAs($member)->post(route('profile.avatar.update'), ['avatar' => $this->file('not a picture', 'two.png', 'image/png')])->assertSessionHasErrors('avatar');
        $this->assertSame($first, $member->refresh()->avatar_path);
        Storage::disk('public')->assertExists($first);

        $this->actingAs($member)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('three.png', 100, 100)])->assertSessionHasNoErrors();
        $second = (string) $member->refresh()->avatar_path;

        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
        $this->assertSame([$second], Storage::disk('public')->allFiles());
    }

    #[Test]
    public function a_picture_can_be_removed_and_the_member_has_initials_again(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('one.png', 100, 100)]);
        $path = (string) $member->refresh()->avatar_path;

        $this->actingAs($member)
            ->delete(route('profile.avatar.destroy'))
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('status', 'avatar-removed');

        $this->assertNull($member->refresh()->avatar_path);
        $this->assertNull($member->avatar_url);
        Storage::disk('public')->assertMissing($path);

        // Removing what is not there is fine.
        $this->actingAs($member)->delete(route('profile.avatar.destroy'))->assertRedirect(route('profile.edit'));
    }

    #[Test]
    public function a_row_that_names_another_file_never_makes_it_deleted(): void
    {
        $member = User::factory()->create();
        Storage::disk('public')->put('blog-covers/somebody-elses-large.webp', 'a cover');
        $member->forceFill(['avatar_path' => 'blog-covers/somebody-elses-large.webp'])->save();

        $this->actingAs($member)->delete(route('profile.avatar.destroy'));

        Storage::disk('public')->assertExists('blog-covers/somebody-elses-large.webp');
        $this->assertNull($member->refresh()->avatar_url, 'and a path that is not a picture is not shown either');
    }

    #[Test]
    public function the_picture_goes_with_the_account(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('one.png', 100, 100)]);
        $path = (string) $member->refresh()->avatar_path;

        $this->actingAs($member)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect('/');

        $this->assertNull(User::query()->find($member->id));
        Storage::disk('public')->assertMissing($path);
    }

    #[Test]
    public function the_picture_goes_with_an_account_staff_delete_and_a_model_that_did_not_select_it(): void
    {
        $member = User::factory()->create();
        $path = app(Avatars::class)->store(self::png(50, 50));
        app(Avatars::class)->give($member, $path);
        Blog::factory()->for($member)->create();

        User::query()->select(['id', 'nickname', 'email'])->findOrFail($member->id)->delete();

        Storage::disk('public')->assertMissing($path);
    }

    #[Test]
    public function staff_can_take_a_picture_away_and_cannot_give_one(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole($this->role('admin'));
        $member = User::factory()->create();
        $path = app(Avatars::class)->store(self::png(50, 50));
        app(Avatars::class)->give($member, $path);

        $this->actingAs($admin)
            ->put(route('acp.users.update', $member), [
                'nickname' => $member->nickname,
                'email' => $member->email,
                'avatar_url' => 'https://tracker.example/pixel.png',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame($path, $member->refresh()->avatar_path, 'an address is not a picture, and is not taken');

        $this->actingAs($admin)
            ->put(route('acp.users.update', $member), [
                'nickname' => $member->nickname,
                'email' => $member->email,
                'remove_avatar' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($member->refresh()->avatar_path);
        Storage::disk('public')->assertMissing($path);
    }

    #[Test]
    public function a_typed_address_is_not_taken_by_the_profile_form(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)
            ->patch(route('profile.update'), [
                'nickname' => $member->nickname,
                'email' => $member->email,
                'avatar_url' => 'https://tracker.example/pixel.png',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($member->refresh()->avatar_path);
        $this->assertNull($member->avatar_url);
    }

    #[Test]
    public function the_profile_page_shows_the_picture_from_the_site(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('one.png', 100, 100)]);

        $this->actingAs($member)
            ->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.avatar_url', Storage::disk('public')->url((string) $member->refresh()->avatar_path))
                ->missing('auth.user.avatar_path')
                ->where('avatarMaxKilobytes', Avatars::maxKilobytes()));
    }

    #[Test]
    public function uploads_are_counted(): void
    {
        $member = User::factory()->create();

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($member)->delete(route('profile.avatar.destroy'))->assertRedirect();
        }

        $this->actingAs($member)->delete(route('profile.avatar.destroy'))->assertTooManyRequests();
        $this->actingAs($member)->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('one.png', 10, 10)])->assertTooManyRequests();
    }

    #[Test]
    public function a_guest_cannot_upload(): void
    {
        $this->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->image('one.png', 10, 10)])->assertRedirect(route('login'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /** A real PNG, drawn with GD. */
    public static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 80, 40));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * A file whose name and claimed type say whatever the test wants, and whose bytes are what it says: Laravel's fake uploads take their
     * type from the name.
     */
    private function file(string $bytes, string $name, string $type): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'avatar');
        file_put_contents($path, $bytes);
        $this->temporary[] = $path;

        return new UploadedFile($path, $name, $type, null, true);
    }

    private function role(string $name): Role
    {
        return Role::findOrCreate($name, 'web');
    }
}
