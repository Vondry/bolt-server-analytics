<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Report;

use Bolt\Entity\Content;
use Bolt\Entity\User;
use PHPUnit\Framework\TestCase;
use TomVondracek\RequestAnalytics\Report\PublishedRecords;
use TomVondracek\RequestAnalytics\Tests\Support\BoltContent;

final class PublishedRecordsTest extends TestCase
{
    public function testNewestPublishedRecordsOfAContentType(): void
    {
        $bolt = new BoltContent();
        $bolt->records('pages', 1, 120);
        $bolt->records('pages', 500, 5, 'draft');
        $bolt->records('entries', 900, 5);

        $ids = [];
        $titles = [];
        foreach ((new PublishedRecords($bolt->em))->of('pages', 110) as $record) {
            $ids[] = $record->getId();
            $titles[] = $record->getField('title')->getParsedValue();
        }

        self::assertSame(range(120, 11), $ids, 'in several batches');
        self::assertSame('title-120', $titles[0]);
        self::assertSame([], [...(new PublishedRecords($bolt->em))->of('nothing', 10)]);
    }

    /**
     * Thousands of records with all their texts would not fit into PHP's memory.
     */
    public function testMemoryDoesNotGrowWithTheSite(): void
    {
        $bolt = new BoltContent();
        $bolt->records('pages', 1, 800, text: str_repeat('Lorem ipsum ', 2000));

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $count = 0;
        foreach ((new PublishedRecords($bolt->em))->of('pages', 5000) as $record) {
            ++$count;
        }

        self::assertSame(800, $count);
        self::assertLessThan(20 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * What somebody else has loaded is left to them: the record being edited, and the user.
     */
    public function testLeavesEntitiesOfOthersAlone(): void
    {
        $bolt = new BoltContent();
        $bolt->records('pages', 1, 10);
        $edited = $bolt->em->find(Content::class, 5);
        $user = $bolt->em->find(User::class, 1);
        self::assertNotNull($edited);
        self::assertNotNull($user);

        foreach ((new PublishedRecords($bolt->em))->of('pages', 5000) as $record) {
            self::assertTrue($bolt->em->contains($record));
        }

        self::assertTrue($bolt->em->contains($edited));
        self::assertTrue($bolt->em->contains($user));
        self::assertCount(1, $bolt->em->getUnitOfWork()->getIdentityMap()[Content::class] ?? []);
    }
}
