<?php

namespace Tests\Twitter;

use PHPUnit\Framework\TestCase;
use scripts\twitter\twitter;

class ParsePublishedTest extends TestCase
{
    public function test_last_edited_date_is_parsed_and_flagged(): void
    {
        // Nitter renders the published line of an edited tweet as
        // "Last edited <date>"; the prefix must not reach Carbon
        [$date, $edited] = twitter::parsePublished('Last edited Dec 26, 2026 · 10:21 PM UTC');
        $this->assertTrue($edited);
        $this->assertSame('2026-12-26 22:21:00', $date->format('Y-m-d H:i:s'));
    }

    public function test_plain_date_parses_without_edit_flag(): void
    {
        [$date, $edited] = twitter::parsePublished('Dec 26, 2026 · 10:21 PM UTC');
        $this->assertFalse($edited);
        $this->assertSame('2026-12-26 22:21:00', $date->format('Y-m-d H:i:s'));
    }

    public function test_unparseable_date_still_throws_for_the_catch_block(): void
    {
        $this->expectException(\Exception::class);
        twitter::parsePublished('not a date at all');
    }

    public function test_prefix_without_trailing_space_still_throws(): void
    {
        // "Last edited" without the trailing space is not a form nitter emits;
        // it must fall through to Carbon and throw like any garbage date
        $this->expectException(\Exception::class);
        twitter::parsePublished('Last edited');
    }
}
