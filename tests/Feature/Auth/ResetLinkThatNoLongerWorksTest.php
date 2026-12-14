<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the reset password page says when the link it was opened from no longer works (docs/error-pages.md): it was used already, it ran
 * out (an hour), it was changed, or it names nobody. All of them were "This password reset token is invalid." under the email box, which
 * cannot be edited, and an address that nobody has was "We can't find a user with that email address.": which told anybody who posted to
 * the address whether an account exists.
 */
class ResetLinkThatNoLongerWorksTest extends TestCase
{
    use RefreshDatabase;

    private const WORDS = 'This reset link has expired or has already been used. Ask for a new one.';

    private const NEW_PASSWORD = 'a-Better-pass-9';

    /** The token in the email that a request for a reset link sends. */
    private function tokenFor(User $user): string
    {
        Notification::fake();

        $this->post('/forgot-password', ['email' => $user->email]);

        $token = null;

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });

        return $token;
    }

    private function reset(string $token, string $email): TestResponse
    {
        return $this->post('/reset-password', [
            'token' => $token,
            'email' => $email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);
    }

    #[Test]
    public function a_link_that_is_still_good_resets_the_password_as_it_did(): void
    {
        $user = User::factory()->create();

        $this->reset($this->tokenFor($user), $user->email)->assertSessionHasNoErrors()->assertRedirect(route('login'));

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    #[Test]
    public function a_link_that_was_used_already_says_so_and_asks_for_a_new_one(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $this->reset($token, $user->email)->assertRedirect(route('login'));

        $user->forceFill(['password' => Hash::make('the-password-since')])->save();

        $this->reset($token, $user->email)
            ->assertSessionHasErrors(['token' => self::WORDS])
            ->assertSessionDoesntHaveErrors('email');

        $this->assertTrue(Hash::check('the-password-since', $user->fresh()->password), 'a link that was used already does not change it again');
    }

    #[Test]
    public function a_link_that_ran_out_says_so(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $this->travel(61)->minutes();

        $this->reset($token, $user->email)->assertSessionHasErrors(['token' => self::WORDS])->assertSessionDoesntHaveErrors('email');

        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    #[Test]
    public function a_link_that_was_changed_says_the_same(): void
    {
        $user = User::factory()->create();

        $this->reset($this->tokenFor($user).'x', $user->email)->assertSessionHasErrors(['token' => self::WORDS])->assertSessionDoesntHaveErrors('email');
    }

    #[Test]
    public function an_address_that_nobody_has_gets_the_same_answer_as_a_token_that_is_wrong(): void
    {
        $user = User::factory()->create();

        $this->reset('not-a-token', $user->email)->assertSessionHasErrors(['token' => self::WORDS]);
        $known = json_encode(session('errors'));

        $this->reset('not-a-token', 'nobody-has-this@example.com')->assertSessionHasErrors(['token' => self::WORDS])->assertSessionDoesntHaveErrors('email');

        // Nothing in the answer tells whether the address has an account.
        $this->assertSame($known, json_encode(session('errors')));
    }

    #[Test]
    public function a_password_that_is_refused_is_a_problem_with_the_password_and_the_link_is_kept(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password')
            ->assertSessionDoesntHaveErrors(['token', 'email']);

        // The link has not been spent by the attempt that was refused.
        $this->reset($token, $user->email)->assertRedirect(route('login'));
    }
}
