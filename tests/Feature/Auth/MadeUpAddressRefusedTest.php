<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An address ending in `@oauth.local` tells the site that its member was never shown a password (SignInMethods), so only the site may
 * create one. Every form took a typed one, which made an account that no email reaches, that cannot be verified, and that the site
 * asked for less before doing things that need a password. An account that has such an address can still be saved with it.
 *
 * The install command's refusal is in Install\InstallCommandTest.
 */
class MadeUpAddressRefusedTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'Addresses ending in @oauth.local cannot receive mail. Use an address you can receive mail at.';

    #[Test]
    public function registration_refuses_one(): void
    {
        $this->register('me@oauth.local')->assertSessionHasErrors(['email' => self::MESSAGE]);

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function addressesThatOnlyLookLikeOne(): array
    {
        return [
            'the domain further to the left' => ['me@oauth.local.example.com'],
            'the domain as the name' => ['oauth.local@example.com'],
            'a longer domain that ends the same way' => ['me@myoauth.local'],
        ];
    }

    #[Test]
    #[DataProvider('addressesThatOnlyLookLikeOne')]
    public function an_address_that_only_looks_like_one_is_taken(string $email): void
    {
        $this->register($email)->assertSessionHasNoErrors();

        $this->assertSame($email, User::sole()->email);
    }

    #[Test]
    public function a_member_cannot_change_their_address_to_one(): void
    {
        $member = User::factory()->create(['email' => 'ada@example.test']);

        $this->saveProfile($member, ['email' => 'me@oauth.local', 'current_password' => 'password'])
            ->assertSessionHasErrors(['email' => self::MESSAGE]);

        $this->assertSame('ada@example.test', $member->fresh()->email);
    }

    #[Test]
    public function a_member_who_has_one_saves_their_profile_with_it(): void
    {
        $member = User::factory()->create(['email' => 'steam_1@oauth.local']);

        $this->saveProfile($member, ['nickname' => 'Renamed'])->assertSessionHasNoErrors();

        $this->assertSame(['Renamed', 'steam_1@oauth.local'], [$member->fresh()->nickname, $member->fresh()->email]);
    }

    #[Test]
    public function a_member_who_has_one_cannot_type_another(): void
    {
        $member = User::factory()->create(['email' => 'steam_1@oauth.local']);

        $this->saveProfile($member, ['email' => 'steam_2@oauth.local'])->assertSessionHasErrors(['email' => self::MESSAGE]);

        $this->assertSame('steam_1@oauth.local', $member->fresh()->email);
    }

    #[Test]
    public function staff_cannot_give_a_member_one(): void
    {
        $member = User::factory()->create(['email' => 'ada@example.test']);

        // In any case of letters: this form does not ask for small ones.
        $this->edit($member, 'me@OAuth.Local')->assertSessionHasErrors(['email' => self::MESSAGE]);

        $this->assertSame('ada@example.test', $member->fresh()->email);
    }

    #[Test]
    public function staff_edit_a_member_who_has_one(): void
    {
        $member = User::factory()->create(['email' => 'steam_1@oauth.local']);

        $this->edit($member, 'steam_1@oauth.local')->assertSessionHasNoErrors()->assertRedirect(route('acp.users.index'));

        $this->assertSame('Renamed', $member->fresh()->nickname);
    }

    /**
     * Subscribing as a guest makes an account from the address alone.
     */
    #[Test]
    public function a_guest_who_subscribes_cannot_use_one(): void
    {
        $this->postJson(route('pricing.intent'), ['plan_id' => 1, 'email' => 'me@oauth.local'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email' => self::MESSAGE]);

        $this->assertSame(0, User::count());
    }

    private function register(string $email): TestResponse
    {
        return $this->post(route('register'), [
            'nickname' => 'ada',
            'email' => $email,
            'password' => 'a-long-enough-password',
            'password_confirmation' => 'a-long-enough-password',
        ]);
    }

    /**
     * @param  array<string, string>  $changes
     */
    private function saveProfile(User $member, array $changes): TestResponse
    {
        return $this->actingAs($member)->patch(route('profile.update'), [
            'nickname' => $member->nickname,
            'email' => $member->email,
            ...$changes,
        ]);
    }

    private function edit(User $member, string $email): TestResponse
    {
        Role::findOrCreate('editor', 'web');
        Permission::findOrCreate('users.acp.edit', 'web');
        $staff = User::factory()->create();
        $staff->assignRole('editor');
        $staff->givePermissionTo('users.acp.edit');

        return $this->actingAs($staff)->put(route('acp.users.update', $member), [
            'nickname' => 'Renamed',
            'email' => $email,
            'roles' => [],
        ]);
    }
}
