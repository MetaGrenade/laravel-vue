# Blog addresses

The address of a blog post (`/blogs/the-address`) is made from its title, and no two posts have the same one.

> **Status:** built: new posts, edited posts, restored revisions, and posts and subscription plans made in code. **Not built:** see [below](#not-built).

## Using it

**A new post gets the first free address.** `Release notes` is `release-notes`; a second post with that title is `release-notes-1`, a third `release-notes-2`. Titles that differ only in case or punctuation make the same address (`Hello, world!`, `Hello world` and `HELLO -- WORLD`), so they are numbered too. A title with nothing in it to make an address from (a row of emoji, a few symbols) is `post`, then `post-1`.

**Editing a post changes its address only when the title changes.** A new title makes a new address, numbered if another post has it. The same title leaves the address as it is, so saving the text of a post does not move it: not a post that was numbered, not one whose address was set by hand, and not one whose title only changed in case or punctuation (its own address does not count as taken). A post that is saved with a new title is found at its new address and no longer at the old one, see [below](#not-built).

**Restoring a revision gives the post the address the revision had, exactly as it was stored**, unless another post has taken it since; then the post gets the next free one. The stored address is not made over first: one longer than 240 characters (a title of 255 made one), one in capitals, or one set by hand with an underscore or a dot in it comes back as it was, because links to it may be out there. Only an address that another post has, or an empty one, is made over (`App\Support\Text\UniqueSlug::keeping()`).

**Two editors saving at the same moment** can both find an address free. The database refuses the second, and the second save looks again and takes the next one, up to three tries. The editor sees nothing. A refusal for any other column is not hidden (`App\Support\Text\UniqueSlug::writing()`).

**A long title is cut before the number is added**: an address that is made from a title is at most 240 characters before its number, so that `-1` still fits the column of 255. An address that a post already has is never cut while nobody else has it: not when the post is saved with its title unchanged, and not when a revision is restored.

A post made in code (a seeder, an import) without an address gets one in the same way, from the model, and a post made with an address keeps it. A subscription plan made without one is treated the same way, from its name (`pro`, `pro-1`, and `plan` for a name with nothing in it to make an address from). In the admin form a plan name that makes a taken address is refused with a message instead.

The categories, the tags, the badges, the polls, the FAQ categories and the forum boards number a clash too, each in its own code. A forum thread always ends its address with six random characters.

Where a page adds the number itself (the blog categories and tags, the FAQ categories, the polls, the forum categories, boards and prefixes, the products, and the brands, categories and tags of the shop), `App\Support\Text\UniqueSlug::numbered()` cuts the address by what the number needs, and only when the two would not fit the column of 255: a name of 255 characters used twice makes `aaa…a` (255) and then 253 characters and `-1`, not an address of 257 that the database refuses. An address that has room for its number is not touched.

## Not built

- **A redirect from the old address.** Changing the title of a post that was published changes the address that was shared, and the old address answers 404. Keep the title when the address matters.
- **A field for the address in the editor.** It is made from the title, and nobody can type one.

## Testing

`tests/Feature/Admin/BlogPostSlugsTest.php`: the same title twice, titles that differ in punctuation, titles of emoji, symbols and Japanese (twice each, and their pages open), renaming a post to the title of another, saving with the title unchanged (numbered, set by hand, and changed only in case), the longest title, restoring a revision whose address was taken, kept, and the same as the post's own, restoring one whose address is 255 characters long or was set by hand (it comes back as it was), whose long address was taken (cut to 240), and which has none, a post made in code, and an editor who loses the race for the address on a new post, a new title and a restored revision. `tests/Feature/Support/UniqueSlugTest.php`: the retry (once, twice, three times, another column, another error, the way MariaDB names the index) the first free address, and `keeping()` (an address nobody else has is returned untouched, a taken or empty one is made over). `tests/Feature/Admin/LongNamesMakeFittingAddressesTest.php`: the same name of 255 characters saved three times on each of ten pages (the first keeps all 255, the others are cut by what the number takes), and `numbered()` itself (a short address, the cut, a number of two digits, the dash at the cut, another column width). `tests/Feature/Admin/SubscriptionPlanSlugsTest.php`: plans with no address made from a name with nothing in it, twice, and from the same name twice.
