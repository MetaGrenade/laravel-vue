<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Rules\NameThatShows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A nickname has to show as what it is: no character that prints nothing, no space that is not an ordinary one (app/Rules/NameThatShows.php).
 *
 * Laravel's `TrimStrings` cuts the spaces and the characters of `Str::INVISIBLE_CHARACTERS` (a zero-width space, a word joiner, the "blank"
 * Hangul and Braille characters and more) off both ends of what a form sends, and `required` refuses what is then empty. The same
 * characters in the middle of a name, and every invisible one that list does not have (a text-direction mark, a tag character, a control),
 * got through. The tests run on SQLite, which compares the bytes, so they see what MySQL and MariaDB (whose collation ignores a
 * zero-width space) hide.
 */
class NamesThatShowTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'a-long-password-123';

    /**
     * @return array<string, array{string}>
     */
    public static function namesThatShow(): array
    {
        return [
            'plain' => ['Ada'],
            'two words' => ['Ada Lovelace'],
            'accents' => ['Zoë'],
            'polish' => ['Łukasz'],
            'a full stop at the end' => ['Ada.'],
            'punctuation' => ["O'Brien-Smith_99"],
            'han characters' => ['山田太郎'],
            'persian, written with a zero-width non-joiner' => ["می\u{200C}خواهم"],
            'a hindi word with its marks' => ['नमस्ते'],
            'a family, made with joiners' => ["👨\u{200D}👩\u{200D}👧"],
            'a rainbow flag, a selector and a joiner' => ["🏳\u{FE0F}\u{200D}🌈"],
            'a red heart, a selector after a symbol' => ["Ada \u{2764}\u{FE0F}"],
            'a keycap, a selector after a digit' => ["1\u{FE0F}\u{20E3}"],
            'an emoji' => ['Ada 🔥'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function namesThatDoNot(): array
    {
        return [
            'a zero-width space in the middle' => ["Ad\u{200B}min", 'invisible'],
            'a zero-width space on the end' => ["Admin\u{200B}", 'invisible'],
            'a zero-width space and nothing else' => ["\u{200B}", 'invisible'],
            'a right-to-left override' => ["\u{202E}Ada", 'invisible'],
            'a bidirectional isolate' => ["Ada\u{2066}", 'invisible'],
            'a left-to-right mark' => ["Ada\u{200E}", 'invisible'],
            'a word joiner' => ["Ada\u{2060}", 'invisible'],
            'a byte order mark' => ["\u{FEFF}Ada", 'invisible'],
            'a soft hyphen' => ["Ad\u{00AD}a", 'invisible'],
            'a null byte' => ["Ad\0a", 'invisible'],
            'a tab' => ["Ada\tLovelace", 'invisible'],
            'a line break' => ["Ada\nLovelace", 'invisible'],
            'an escape' => ["Ada\e[31m", 'invisible'],
            'a line separator' => ["Ada\u{2028}", 'invisible'],
            'a paragraph separator' => ["Ada\u{2029}", 'invisible'],
            'a tag character' => ["Ada\u{E0041}", 'invisible'],
            'a Hangul filler' => ["\u{3164}", 'invisible'],
            'a halfwidth Hangul filler' => ["Ada\u{FFA0}", 'invisible'],
            'a Braille blank' => ["\u{2800}", 'invisible'],
            'a Hangul choseong filler' => ["Ada\u{115F}Lovelace", 'invisible'],
            'a Hangul jungseong filler' => ["Ada\u{1160}Lovelace", 'invisible'],
            'a Khmer inherent vowel' => ["Ada\u{17B4}Lovelace", 'invisible'],
            'a second Khmer inherent vowel' => ["Ada\u{17B5}Lovelace", 'invisible'],
            'a combining grapheme joiner' => ["Ada\u{034F}", 'invisible'],
            'a joiner at the start' => ["\u{200D}Ada", 'invisible'],
            'a joiner on the end' => ["Ada\u{200D}", 'invisible'],
            'a joiner between two letters of the alphabet' => ["Ad\u{200D}a", 'invisible'],
            'a non-joiner between two digits' => ["12\u{200C}34", 'invisible'],
            'two joiners in a row' => ["é\u{200D}\u{200D}a", 'invisible'],
            'a joiner after a space' => ["é \u{200D}é", 'invisible'],
            'a joiner before a space' => ["é\u{200D} é", 'invisible'],
            'a variation selector after a letter' => ["Ada\u{FE0F}", 'invisible'],
            'a variation selector on its own' => ["\u{FE00}", 'invisible'],
            'a supplementary variation selector' => ["Ada\u{E0100}", 'invisible'],
            'the last supplementary variation selector' => ["Ada\u{E01EF}", 'invisible'],
            'bytes that are not UTF-8' => ["Ada\xC3\x28", 'invisible'],
            'a no-break space' => ["Ada\u{00A0}Lovelace", 'spacing'],
            'a no-break space and nothing else' => ["\u{00A0}", 'spacing'],
            'an ideographic space' => ["Ada\u{3000}", 'spacing'],
            'a thin space' => ["Ada\u{2009}Lovelace", 'spacing'],
            'a space at the start' => [' Ada', 'spacing'],
            'a space at the end' => ['Ada ', 'spacing'],
            'two spaces in a row' => ['Ada  Lovelace', 'spacing'],
        ];
    }

    #[DataProvider('namesThatShow')]
    public function test_a_name_that_shows_is_accepted(string $name): void
    {
        $this->assertNull(NameThatShows::problem($name), 'the name was refused');
        $this->assertFalse(Validator::make(['nickname' => $name], ['nickname' => [new NameThatShows]])->fails());
    }

    #[DataProvider('namesThatDoNot')]
    public function test_a_name_that_does_not_show_is_refused(string $name, string $problem): void
    {
        $this->assertSame($problem, NameThatShows::problem($name));
        $this->assertTrue(Validator::make(['nickname' => $name], ['nickname' => [new NameThatShows]])->fails());
    }

    public function test_the_member_is_told_what_is_wrong_in_words(): void
    {
        $invisible = Validator::make(['nickname' => "Admin\u{200B}"], ['nickname' => [new NameThatShows]]);
        $spacing = Validator::make(['nickname' => "Ada\u{00A0}Lovelace"], ['nickname' => [new NameThatShows]]);

        $this->assertSame('The nickname cannot have a character that shows as nothing, such as a zero-width space or a text-direction mark.', $invisible->errors()->first('nickname'));
        $this->assertSame('The nickname can only have ordinary spaces, one at a time between words and none at either end.', $spacing->errors()->first('nickname'));
    }

    public function test_a_value_that_is_not_text_is_left_to_the_other_rules(): void
    {
        foreach ([null, '', ['Ada'], 12] as $value) {
            $this->assertFalse(Validator::make(['nickname' => $value], ['nickname' => [new NameThatShows]])->fails(), 'the rule judged '.json_encode($value));
        }
    }

    public function test_a_name_that_is_only_a_space_is_left_to_required_and_the_rule_would_refuse_it_too(): void
    {
        $this->assertSame('spacing', NameThatShows::problem(' '));
        $this->assertTrue(Validator::make(['nickname' => ' '], ['nickname' => ['required', new NameThatShows]])->fails());
    }

    public function test_registering_with_another_members_name_and_something_invisible_in_it_or_on_the_end_is_refused(): void
    {
        User::factory()->create(['nickname' => 'Admin', 'email' => 'first@example.com']);

        // A zero-width space is cut off the ends of what is sent (TrimStrings), so these are the ones that get through: one in the
        // middle, and a text-direction mark on the end.
        foreach (["Ad\u{200B}min", "Admin\u{202E}", "Admin\u{2066}", "Admin\u{E0041}"] as $name) {
            $this->post(route('register'), ['nickname' => $name, 'email' => 'other@example.com', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
                ->assertSessionHasErrors('nickname');
        }

        $this->assertGuest();
        $this->assertSame(1, User::count());
    }

    public function test_registering_with_a_name_that_is_nothing_at_all_is_refused(): void
    {
        // One TrimStrings knows (`required` refuses it) and the ones it does not. Five registrations a minute is all the form allows.
        foreach (["\u{200B}", "\u{202E}", "\u{2066}", "\u{E0041}", "\u{202E}\u{202C}"] as $name) {
            $this->post(route('register'), ['nickname' => $name, 'email' => 'nobody@example.com', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
                ->assertSessionHasErrors('nickname');
        }

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_registering_with_a_name_of_any_language_still_works(): void
    {
        $this->post(route('register'), ['nickname' => 'Zoë Łukasz', 'email' => 'zoe@example.com', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame('Zoë Łukasz', User::firstOrFail()->nickname);
    }

    public function test_a_member_cannot_change_their_nickname_to_one_that_does_not_show(): void
    {
        $grace = User::factory()->create(['nickname' => 'Grace']);

        foreach (["\u{202E}", "Grace\u{202E}", "\u{202E}ecarG", "Gr\u{00A0}ace", "Gr\u{200B}ace", 'Gr  ace', "Gr\u{0007}ace"] as $name) {
            $this->actingAs($grace)->patch(route('profile.update'), ['nickname' => $name, 'email' => $grace->email])
                ->assertSessionHasErrors('nickname');
        }

        $this->assertSame('Grace', $grace->fresh()->nickname);
    }

    public function test_a_member_who_already_has_such_a_name_is_asked_to_change_it_and_can(): void
    {
        $member = User::factory()->create(['nickname' => "Pa\u{200B}t", 'profile_bio' => 'Before']);

        $this->actingAs($member)->patch(route('profile.update'), ['nickname' => "Pa\u{200B}t", 'email' => $member->email, 'profile_bio' => 'Hello'])
            ->assertSessionHasErrors('nickname');
        $this->assertSame('Before', $member->fresh()->profile_bio);

        $this->patch(route('profile.update'), ['nickname' => 'Pat', 'email' => $member->email, 'profile_bio' => 'Hello'])
            ->assertSessionDoesntHaveErrors();
        $this->assertSame('Pat', $member->fresh()->nickname);
    }

    public function test_staff_cannot_give_a_member_a_nickname_that_does_not_show(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $grace = User::factory()->create(['nickname' => 'Grace', 'email' => 'grace@example.com']);

        $this->actingAs($admin)->put(route('acp.users.update', $grace), ['nickname' => "\u{202E}", 'email' => 'grace@example.com', 'roles' => []])
            ->assertSessionHasErrors('nickname');
        $this->put(route('acp.users.update', $grace), ['nickname' => "Admin\u{202E}", 'email' => 'grace@example.com', 'roles' => []])
            ->assertSessionHasErrors('nickname');

        $this->assertSame('Grace', $grace->fresh()->nickname);

        $this->put(route('acp.users.update', $grace), ['nickname' => 'Grace Hopper', 'email' => 'grace@example.com', 'roles' => []])
            ->assertSessionDoesntHaveErrors();
        $this->assertSame('Grace Hopper', $grace->fresh()->nickname);
    }
}
