<?php

namespace Tests\Feature\Support;

use App\Models\Blog;
use App\Models\User;
use App\Support\Text\UniqueSlug;
use Exception;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `UniqueSlug::writing()` runs a write again when another save took its address a moment before, a few times, and only for that.
 */
class UniqueSlugTest extends TestCase
{
    use RefreshDatabase;

    private function clash(string $driverSaid): UniqueConstraintViolationException
    {
        // The statement names "slug" in its column list whatever column was refused: that is not what says which one it was.
        return new UniqueConstraintViolationException('sqlite', 'insert into "blogs" ("title", "slug") values (?, ?)', [], new Exception($driverSaid));
    }

    #[Test]
    public function a_write_that_goes_through_runs_once_and_its_result_is_given_back(): void
    {
        $calls = 0;

        $result = UniqueSlug::writing(function () use (&$calls) {
            $calls++;

            return 'written';
        });

        $this->assertSame('written', $result);
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function a_clash_on_the_address_is_tried_again_and_the_second_try_is_given_back(): void
    {
        $calls = 0;

        $result = UniqueSlug::writing(function () use (&$calls) {
            if (++$calls === 1) {
                throw $this->clash('UNIQUE constraint failed: blogs.slug');
            }

            return 'written the second time';
        });

        $this->assertSame('written the second time', $result);
        $this->assertSame(2, $calls);
    }

    #[Test]
    public function a_clash_that_keeps_happening_is_reported_after_three_tries(): void
    {
        $calls = 0;

        try {
            UniqueSlug::writing(function () use (&$calls) {
                $calls++;

                throw $this->clash('UNIQUE constraint failed: blogs.slug');
            });

            $this->fail('The clash was swallowed.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(3, $calls);
        }
    }

    #[Test]
    public function a_clash_on_another_column_is_reported_at_once(): void
    {
        $calls = 0;

        try {
            UniqueSlug::writing(function () use (&$calls) {
                $calls++;

                throw $this->clash('UNIQUE constraint failed: blogs.preview_token');
            });

            $this->fail('The clash was swallowed.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, $calls);
        }
    }

    #[Test]
    public function the_address_of_a_database_that_names_the_index_and_not_the_column_is_known_too(): void
    {
        $calls = 0;

        UniqueSlug::writing(function () use (&$calls) {
            if (++$calls === 1) {
                throw $this->clash("Duplicate entry 'a' for key 'blogs_slug_unique'");
            }

            return null;
        });

        $this->assertSame(2, $calls);
    }

    #[Test]
    public function an_address_the_database_really_refuses_is_recognised_and_the_next_try_is_written(): void
    {
        Blog::factory()->create(['slug' => 'taken']);
        $calls = 0;

        // The refusal is the database's own, so the words are the ones this driver uses, and on PostgreSQL the save that was refused has
        // to be undone for the next one to be accepted at all.
        $written = UniqueSlug::writing(function () use (&$calls) {
            $calls++;

            return Blog::factory()->create(['slug' => $calls === 1 ? 'taken' : 'free']);
        });

        $this->assertSame(2, $calls);
        $this->assertSame('free', $written->slug);
        $this->assertSame(['free', 'taken'], Blog::query()->orderBy('slug')->pluck('slug')->all());
    }

    #[Test]
    public function a_refusal_for_another_column_by_the_database_itself_is_reported_at_once(): void
    {
        User::factory()->create(['email' => 'same@example.test']);
        $calls = 0;

        try {
            UniqueSlug::writing(function () use (&$calls) {
                $calls++;

                return User::factory()->create(['email' => 'same@example.test']);
            });

            $this->fail('The refusal was swallowed.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, $calls);
        }
    }

    #[Test]
    public function any_other_error_is_not_hidden_or_repeated(): void
    {
        $calls = 0;

        try {
            UniqueSlug::writing(function () use (&$calls) {
                $calls++;

                throw new Exception('the disk is full');
            });

            $this->fail('The error was swallowed.');
        } catch (Exception $exception) {
            $this->assertSame('the disk is full', $exception->getMessage());
            $this->assertSame(1, $calls);
        }
    }

    #[Test]
    public function the_first_free_address_is_the_text_itself_then_the_next_number(): void
    {
        Blog::factory()->create(['slug' => 'taken']);
        Blog::factory()->create(['slug' => 'taken-1']);

        $this->assertSame('free', UniqueSlug::among(Blog::query(), 'Free', 'post'));
        $this->assertSame('taken-2', UniqueSlug::among(Blog::query(), 'Taken!', 'post'));
        $this->assertSame('post', UniqueSlug::among(Blog::query(), '🎉', 'post'));
    }

    #[Test]
    public function the_row_that_is_being_saved_does_not_count_as_taking_its_own_address(): void
    {
        $mine = Blog::factory()->create(['slug' => 'mine']);

        $this->assertSame('mine', UniqueSlug::among(Blog::query()->whereKeyNot($mine->getKey()), 'Mine', 'post'));
        $this->assertSame('mine-1', UniqueSlug::among(Blog::query(), 'Mine', 'post'));
    }

    #[Test]
    public function a_long_text_is_cut_before_the_number_and_never_ends_in_a_dash(): void
    {
        // 48 words of four letters: the cut at 240 falls right after a dash.
        $text = trim(str_repeat('word ', 51));

        $first = UniqueSlug::among(Blog::query(), $text, 'post');
        Blog::factory()->create(['slug' => $first]);
        $second = UniqueSlug::among(Blog::query(), $text, 'post');

        $this->assertSame(239, strlen($first));
        $this->assertStringEndsWith('word', $first);
        $this->assertSame($first.'-1', $second);
    }

    #[Test]
    public function the_cut_can_be_asked_for(): void
    {
        $this->assertSame('abcde', UniqueSlug::among(Blog::query(), 'abcdefghij', 'post', 5));
    }

    #[Test]
    public function an_address_nobody_else_has_is_kept_exactly_as_it_was(): void
    {
        $long = str_repeat('a', 254).'b';

        // Longer than the room that is kept for a number, in capitals, with an underscore and a dot: `among()` would make all of them over.
        $this->assertSame($long, UniqueSlug::keeping(Blog::query(), $long, 'post'));
        $this->assertSame('Shared_in_2019.v2', UniqueSlug::keeping(Blog::query(), 'Shared_in_2019.v2', 'post'));
        $this->assertSame('abcdefghij', UniqueSlug::keeping(Blog::query(), 'abcdefghij', 'post', 5));
    }

    #[Test]
    public function an_address_another_row_has_is_made_over_and_numbered(): void
    {
        Blog::factory()->create(['slug' => 'Taken_Address']);
        Blog::factory()->create(['slug' => 'taken-address']);

        $this->assertSame('taken-address-1', UniqueSlug::keeping(Blog::query(), 'Taken_Address', 'post'));
    }

    #[Test]
    public function a_long_address_another_row_has_is_cut_to_leave_room_for_the_number(): void
    {
        $long = str_repeat('a', 254).'b';
        Blog::factory()->create(['slug' => $long]);

        $made = UniqueSlug::keeping(Blog::query(), $long, 'post');

        $this->assertSame(str_repeat('a', 240), $made);
        $this->assertLessThanOrEqual(255, strlen($made));
    }

    #[Test]
    public function the_row_that_has_the_address_does_not_count_as_taking_it_from_itself(): void
    {
        $mine = Blog::factory()->create(['slug' => 'Mine_As_It_Was']);

        $this->assertSame('Mine_As_It_Was', UniqueSlug::keeping(Blog::query()->whereKeyNot($mine->getKey()), 'Mine_As_It_Was', 'post'));
        $this->assertSame('mine-as-it-was', UniqueSlug::keeping(Blog::query(), 'Mine_As_It_Was', 'post'));
    }

    #[Test]
    public function the_room_kept_for_the_number_can_be_asked_for_when_the_address_is_made_over(): void
    {
        Blog::factory()->create(['slug' => 'abcdefghij']);

        $this->assertSame('abcde', UniqueSlug::keeping(Blog::query(), 'abcdefghij', 'post', 5));
    }

    #[Test]
    public function an_empty_address_is_made_from_the_fallback(): void
    {
        $this->assertSame('elsewhere', UniqueSlug::keeping(Blog::query(), '', 'elsewhere'));

        Blog::factory()->create(['slug' => 'elsewhere']);

        $this->assertSame('elsewhere-1', UniqueSlug::keeping(Blog::query(), '', 'elsewhere'));
    }
}
