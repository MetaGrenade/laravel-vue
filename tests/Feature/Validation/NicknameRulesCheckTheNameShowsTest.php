<?php

namespace Tests\Feature\Validation;

use Illuminate\Support\Facades\File;
use Tests\Support\RuleScanner;
use Tests\TestCase;

/**
 * Every form that takes the name a member is known by checks that it shows (app/Rules/NameThatShows.php).
 *
 * A name made of a zero-width space, or another member's name with one on the end, is a name to `required` and `max:255`. This reads
 * `app/Http` and names every `nickname` rule list that does not carry `NameThatShows`, so a form that is added later cannot leave it out.
 *
 * The list is for a `nickname` that is not a member's name, with its reason. A line on it that no longer matches fails too.
 */
class NicknameRulesCheckTheNameShowsTest extends TestCase
{
    /**
     * `path::nickname` => why it may take any text.
     *
     * @var array<string, string>
     */
    private const OTHER = [
        'Requests/Admin/AttachSocialAccountRequest.php::nickname' => 'the name a provider gave for an account staff link by hand, kept for staff to read; not the name the member is known by',
    ];

    public function test_every_form_that_takes_a_members_nickname_checks_that_it_shows(): void
    {
        $missing = array_values(array_diff(array_keys($this->withoutTheRule()), array_keys(self::OTHER)));

        $this->assertSame(
            [],
            $missing,
            "These rule lists take a nickname without NameThatShows. Add `new NameThatShows` to them, or, if the field is not the name a member is known by, add it to OTHER with the reason:\n".implode("\n", $missing),
        );
    }

    public function test_every_line_of_the_list_still_names_a_rule_without_it(): void
    {
        $stale = array_values(array_diff(array_keys(self::OTHER), array_keys($this->withoutTheRule())));

        $this->assertSame([], $stale, "These are on the list but the rule is gone or now has NameThatShows: take them off.\n".implode("\n", $stale));
    }

    public function test_the_scan_sees_what_it_is_meant_to(): void
    {
        // A scan that reads nothing passes for ever.
        $all = array_filter(RuleScanner::entries(), fn (string $key) => str_ends_with($key, '::nickname'), ARRAY_FILTER_USE_KEY);

        $this->assertArrayHasKey('Controllers/Auth/RegisteredUserController.php::nickname', $all);
        $this->assertArrayHasKey('Requests/Settings/ProfileUpdateRequest.php::nickname', $all);
        $this->assertArrayHasKey('Requests/Admin/UpdateUserRequest.php::nickname', $all);
        $this->assertArrayHasKey('Requests/Admin/StoreUserRequest.php::nickname', $all);
        $this->assertGreaterThan(count(self::OTHER), count($all));
    }

    public function test_the_scan_names_what_it_should_in_files_it_is_given(): void
    {
        $directory = storage_path('framework/testing/nickname-rules-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory);

        try {
            File::put($directory.'/Sample.php', <<<'PHP'
<?php

class Sample
{
    public function store() { return ['nickname' => ['required', new NameThatShows, UniqueIgnoringCase::in('users', 'nickname')]]; }

    // The same field in the next action says nothing about it: it has to be found, whatever the first one says.
    public function update() { return ['nickname' => ['required', 'string', 'max:255']]; }

    public function other() { return ['title' => 'required|max:255', 'nickname' => 'required|max:255']; }
}
PHP);

            $this->assertSame(['Sample.php::nickname'], array_keys($this->withoutTheRule($directory)));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * `path::nickname` => the rule text, for every `nickname` rule list under `app/Http` (or the directory) that lacks NameThatShows.
     *
     * @return array<string, string>
     */
    private function withoutTheRule(?string $base = null): array
    {
        $found = [];

        foreach (RuleScanner::entries($base) as $key => $rules) {
            if (! str_ends_with($key, '::nickname')) {
                continue;
            }

            foreach ($rules as $rule) {
                if (! str_contains($rule, 'NameThatShows')) {
                    $found[$key] ??= preg_replace('/\s+/', ' ', trim($rule));
                }
            }
        }

        return $found;
    }
}
