<?php

namespace Tests\Feature\Validation;

use Illuminate\Support\Facades\File;
use Tests\Support\RuleScanner;
use Tests\TestCase;

/**
 * Every title, subject and body that a member writes has to have something in it to read (app/Rules/TextThatShows.php).
 *
 * A title made of a non-breaking space, or of a text-direction mark, is a title to `required` and `max:255`: a thread in every list with
 * a link nobody can see. This reads `app/Http` (the staff's side, under `Admin`, is left out: it is written by people who are trusted
 * with the site and who see what they type) and names every `title`, `subject` and `body` rule list that does not carry `TextThatShows`, so
 * a form that is added later cannot leave it out.
 *
 * The list is for a field that cannot carry it, with the reason, and with where the check is instead. A line on it that no longer matches
 * fails too.
 */
class TextRulesCheckTheTextShowsTest extends TestCase
{
    /**
     * `path::field` => why the rule is not on it, and where the check is.
     *
     * @var array<string, string>
     */
    private const OTHER = [
        'Controllers/DirectMessageController.php::body' => 'a message is checked by DirectMessages::send(), on the text left once the tags are taken off',
        'Controllers/ForumController.php::body' => 'stored HTML: asked of the sanitiser\'s output with PlainText::isBlank() (`strip_tags` takes "<3 you" for a tag)',
        'Controllers/ForumPostController.php::body' => 'stored HTML: asked of the sanitiser\'s output with PlainText::isBlank()',
        'Requests/Api/V1/Forum/StoreForumPostRequest.php::body' => 'stored HTML: asked of the sanitiser\'s output with PlainText::isBlank() in the controller',
        'Requests/Api/V1/Forum/StoreForumThreadRequest.php::body' => 'stored HTML: asked of the sanitiser\'s output with PlainText::isBlank() in the controller',
        'Requests/Api/V1/Forum/UpdateForumPostRequest.php::body' => 'stored HTML: asked of the sanitiser\'s output with PlainText::isBlank() in the controller',
    ];

    /** The fields that are what a reader reads first, or all of it. */
    private const FIELDS = ['title', 'subject', 'body'];

    public function test_every_form_that_takes_a_title_a_subject_or_a_body_checks_that_it_shows(): void
    {
        $missing = array_values(array_diff(array_keys($this->withoutTheRule()), array_keys(self::OTHER)));

        $this->assertSame(
            [],
            $missing,
            "These rule lists take text a reader sees without TextThatShows. Add `new TextThatShows` to them, or, if the text is stored HTML or is checked elsewhere, add it to OTHER with the reason:\n".implode("\n", $missing),
        );
    }

    public function test_every_line_of_the_list_still_names_a_rule_without_it(): void
    {
        $stale = array_values(array_diff(array_keys(self::OTHER), array_keys($this->withoutTheRule())));

        $this->assertSame([], $stale, "These are on the list but the rule is gone or now has TextThatShows: take them off.\n".implode("\n", $stale));
    }

    public function test_the_scan_sees_what_it_is_meant_to(): void
    {
        // A scan that reads nothing passes for ever.
        $all = array_filter(RuleScanner::entries(), fn (string $key) => $this->isMemberField($key), ARRAY_FILTER_USE_KEY);

        $this->assertArrayHasKey('Controllers/ForumController.php::title', $all);
        $this->assertArrayHasKey('Controllers/ForumThreadModerationController.php::title', $all);
        $this->assertArrayHasKey('Requests/Api/V1/Forum/StoreForumThreadRequest.php::title', $all);
        $this->assertArrayHasKey('Requests/StorePublicSupportTicketRequest.php::subject', $all);
        $this->assertArrayHasKey('Controllers/BlogCommentController.php::body', $all);
        $this->assertArrayNotHasKey('Requests/Admin/BlogRequest.php::title', $all);
        $this->assertGreaterThan(count(self::OTHER), count($all));
    }

    public function test_the_scan_names_what_it_should_in_files_it_is_given(): void
    {
        $directory = storage_path('framework/testing/text-rules-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory.'/Admin');

        try {
            File::put($directory.'/Sample.php', <<<'PHP'
<?php

class Sample
{
    public function store() { return ['title' => ['required', 'string', new TextThatShows], 'body' => ['required', 'string']]; }

    // The same field in the next action says nothing about it: it has to be found, whatever the first one says.
    public function update() { return ['title' => ['required', 'string', 'max:255']]; }

    public function other() { return ['name' => 'required|max:255', 'subject' => 'required|max:255']; }
}
PHP);
            File::put($directory.'/Admin/Staff.php', "<?php\n\nclass Staff { public function rules() { return ['title' => 'required|max:255']; } }\n");

            $this->assertSame(
                ['Sample.php::body', 'Sample.php::subject', 'Sample.php::title'],
                collect(array_keys($this->withoutTheRule($directory)))->sort()->values()->all(),
            );
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * `path::field` => the rule text, for every title, subject and body rule list outside the staff's side that lacks TextThatShows.
     *
     * @return array<string, string>
     */
    private function withoutTheRule(?string $base = null): array
    {
        $found = [];

        foreach (RuleScanner::entries($base) as $key => $rules) {
            if (! $this->isMemberField($key)) {
                continue;
            }

            foreach ($rules as $rule) {
                if (! str_contains($rule, 'TextThatShows')) {
                    $found[$key] ??= preg_replace('/\s+/', ' ', trim($rule));
                }
            }
        }

        return $found;
    }

    private function isMemberField(string $key): bool
    {
        [$path, $field] = explode('::', $key, 2);

        return in_array($field, self::FIELDS, true)
            && ! str_contains($path, 'Admin/')
            && ! str_starts_with($path, 'Admin');
    }
}
