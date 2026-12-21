<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The sign-in form counted wrong passwords per address and place (five, then a wait), but nothing counted the place alone: one
 * machine could try a password against every address on the site, five each. The API's sign-in already stops that at 20 a minute
 * (`api-sign-in`); the form now does the same with `sign-in`.
 */
class SignInFromOnePlaceIsLimitedTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function one_place_trying_address_after_address_is_stopped_after_twenty_a_minute(): void
    {
        $member = User::factory()->create(['email' => 'member@example.com']);

        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->post('/login', ['email' => "someone{$attempt}@example.com", 'password' => 'wrong-password'])
                ->assertStatus(302)
                ->assertSessionHasErrors('email');
        }

        // The 21st try from the same place is refused before the password is looked at, even a right one.
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertStatus(429);
        $this->assertGuest();
    }

    #[Test]
    public function a_site_can_allow_more_tries_from_one_place(): void
    {
        config(['rate-limits.sign_in_per_minute' => 25]);

        for ($attempt = 1; $attempt <= 25; $attempt++) {
            $this->post('/login', ['email' => "someone{$attempt}@example.com", 'password' => 'wrong-password'])->assertStatus(302);
        }

        $this->post('/login', ['email' => 'someone26@example.com', 'password' => 'wrong-password'])->assertStatus(429);
    }

    #[Test]
    public function another_place_is_not_held_back_by_the_first(): void
    {
        $member = User::factory()->create(['email' => 'member@example.com']);

        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->post('/login', ['email' => "someone{$attempt}@example.com", 'password' => 'wrong-password']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->post('/login', ['email' => $member->email, 'password' => 'password'])
            ->assertRedirect();

        $this->assertAuthenticatedAs($member);
    }

    #[Test]
    public function the_form_still_says_why_after_five_wrong_passwords_for_one_address(): void
    {
        $member = User::factory()->create(['email' => 'member@example.com']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/login', ['email' => $member->email, 'password' => 'wrong-password']);
        }

        // Under the place's 20: the member sees the form's own words, not a bare "too many requests" page.
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])
            ->assertStatus(302)
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
