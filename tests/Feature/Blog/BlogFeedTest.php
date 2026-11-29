<?php

namespace Tests\Feature\Blog;

use App\Models\Blog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BlogFeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_feed_returns_atom_xml_with_latest_published_posts(): void
    {
        $olderPost = Blog::factory()->published()->create([
            'published_at' => Carbon::now()->subDays(5),
        ]);

        $newerPost = Blog::factory()->published()->create([
            'published_at' => Carbon::now()->subMinutes(5),
        ]);

        $scheduledPost = Blog::factory()->scheduled()->create([
            'scheduled_for' => Carbon::now()->subMinutes(30),
        ]);
        $expectedScheduledPublishedAt = $scheduledPost->scheduled_for->copy();

        $response = $this->get(route('blogs.feed'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/atom+xml; charset=UTF-8');

        $this->assertDatabaseHas('blogs', [
            'id' => $scheduledPost->id,
            'status' => 'published',
            'published_at' => $expectedScheduledPublishedAt,
        ]);

        $xml = simplexml_load_string($response->getContent());

        $this->assertNotFalse($xml, 'Feed response should be valid XML.');
        $this->assertSame('feed', $xml->getName());
        $this->assertSame(route('blogs.feed'), (string) $xml->id);
        $this->assertCount(3, $xml->entry);

        $firstEntry = $xml->entry[0];
        $this->assertSame($newerPost->title, (string) $firstEntry->title);
        $this->assertSame(route('blogs.view', ['slug' => $newerPost->slug]), (string) $firstEntry->link['href']);
        $this->assertSame($newerPost->excerpt, trim((string) $firstEntry->summary));
        $this->assertSame($newerPost->published_at->toAtomString(), (string) $firstEntry->published);

        $secondEntry = $xml->entry[1];
        $this->assertSame(route('blogs.view', ['slug' => $scheduledPost->slug]), (string) $secondEntry->link['href']);
        $this->assertSame(
            $expectedScheduledPublishedAt->toAtomString(),
            (string) $secondEntry->published,
        );

        $thirdEntry = $xml->entry[2];
        $this->assertSame(route('blogs.view', ['slug' => $olderPost->slug]), (string) $thirdEntry->link['href']);
    }

    public function test_a_character_xml_cannot_hold_is_a_space_and_the_feed_still_reads(): void
    {
        Blog::factory()->published()->create([
            'title' => "Release\x0Bnotes",
            'excerpt' => "What changed\x02and why",
            'published_at' => Carbon::now()->subDay(),
        ]);

        $response = $this->get(route('blogs.feed'))->assertOk();

        $before = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        $this->assertNotFalse($xml, 'Feed response should be valid XML.');
        $this->assertSame('Release notes', (string) $xml->entry[0]->title);
        $this->assertSame('What changed and why', trim((string) $xml->entry[0]->summary));
    }

    public function test_an_excerpt_is_given_as_text_so_a_tag_in_it_is_read_as_typed(): void
    {
        // The excerpt is typed into a plain box and shown as typed on the site. Called `html`, a feed reader takes `<video>` for an
        // element and the words are not read.
        Blog::factory()->published()->create([
            'excerpt' => 'How to use the <video> tag, and Q&A',
            'published_at' => Carbon::now()->subDay(),
        ]);

        $xml = simplexml_load_string($this->get(route('blogs.feed'))->assertOk()->getContent());

        $this->assertNotFalse($xml);
        $this->assertSame('text', (string) $xml->entry[0]->summary['type']);
        $this->assertSame('How to use the <video> tag, and Q&A', trim((string) $xml->entry[0]->summary));
    }
}
