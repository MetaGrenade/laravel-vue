<?php

namespace App\Support\Text;

use App\Support\Database\Transaction;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * The address of a record that is made from a title (`/blogs/{slug}`), for a column that is unique.
 *
 * Three things go wrong with `Str::slug($title)` on its own, and each one was an error page for the editor:
 *
 * - two titles make the same address (the same title twice, or `Hello, world!` and `Hello world`), and the database refuses the second;
 * - a title with no letters or digits in it (a row of emoji, a few symbols) makes an empty address, which is a page nobody can open;
 * - an address as long as the column, numbered after a clash, no longer fits it.
 *
 * `among()` takes care of the three, as the categories, the tags, the polls and the forum boards already do for themselves: the first free
 * address, then `-1`, `-2`... `writing()` is for the two editors who save the same title at the same moment: both find the address free, one
 * of them is refused by the database, and the refused one looks again.
 */
final class UniqueSlug
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $others  Every row the address must not match: the table, without the row that is being saved when it is an edit.
     * @param  string  $text  What the address is made from, usually the title.
     * @param  string  $fallback  The address of a text with nothing in it to make one from.
     * @param  int  $limit  Room that is left for the number in a column of 255.
     */
    public static function among(Builder $others, string $text, string $fallback, int $limit = 240): string
    {
        $base = rtrim(Str::limit(Str::slug($text), $limit, ''), '-');

        if ($base === '') {
            $base = $fallback;
        }

        $candidate = $base;
        $number = 1;

        while ((clone $others)->where('slug', $candidate)->exists()) {
            $candidate = $base.'-'.$number++;
        }

        return $candidate;
    }

    /**
     * `$base` followed by `-$number`, for a page that numbers a clash itself: the base is cut short, only when it has to be, so that the two
     * still fit the column. A name of 255 characters makes an address of 255, and the second one with that name would be 257, which the
     * database refuses (MariaDB and PostgreSQL; SQLite does not look at the width) and the editor sees as an error page.
     */
    public static function numbered(string $base, int $number, int $column = 255): string
    {
        $suffix = '-'.$number;

        return rtrim(Str::limit($base, $column - strlen($suffix), ''), '-').$suffix;
    }

    /**
     * An address a record has already had, exactly as it was stored: links to it may be out there, so it is not cut to `$limit`, not made over
     * to lower case and dashes, and not numbered, as long as no other row holds it. Only a taken or an empty one is made over with `among()`.
     *
     * For putting an address back (restoring a revision). An address that is made from a title is `among()`'s.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $others  Every row the address must not match, as for `among()`.
     * @param  string  $slug  The address the record had.
     * @param  string  $fallback  The address to make one from when there is nothing in `$slug`.
     * @param  int  $limit  Room that is left for the number, when one is needed.
     */
    public static function keeping(Builder $others, string $slug, string $fallback, int $limit = 240): string
    {
        if ($slug !== '' && ! (clone $others)->where('slug', $slug)->exists()) {
            return $slug;
        }

        return self::among($others, $slug, $fallback, $limit);
    }

    /**
     * Runs a write that chooses its address with `among()`, and runs it again, choosing again, when the database says the address was taken in the
     * meantime. Anything else that goes wrong is not hidden, and neither is a third clash in a row.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $write
     * @return TReturn
     */
    public static function writing(Closure $write, int $attempts = 3)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return Transaction::run($write);
            } catch (UniqueConstraintViolationException $exception) {
                // What the driver said, and not the whole message: that one has the statement in it, and "slug" is in the column list of
                // every insert. Another column that is unique is somebody else's to explain.
                $said = $exception->getPrevious()?->getMessage() ?? '';

                if ($attempt >= $attempts || ! str_contains($said, 'slug')) {
                    throw $exception;
                }
            }
        }
    }
}
