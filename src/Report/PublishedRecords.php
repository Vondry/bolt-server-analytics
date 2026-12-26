<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Report;

use Bolt\Entity\Content;
use Bolt\Enum\Statuses;
use Doctrine\ORM\EntityManagerInterface;
use SortDirection;

/**
 * The published records of the site, loaded in batches that are forgotten
 * again: a record with its fields and translations takes some 0.3 MB, so a big
 * site would not fit into PHP's memory.
 */
class PublishedRecords
{
    private const BATCH = 50;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The newest first. Use each record before asking for the next one.
     *
     * @return iterable<Content>
     */
    public function of(string $contentType, int $limit): iterable
    {
        /** @var list<int|string> $ids */
        $ids = $this->entityManager->createQueryBuilder()
            ->select('c.id')
            ->from(Content::class, 'c')
            ->where('c.contentType = :contentType')
            ->andWhere('c.status = :status')
            ->setParameter('contentType', $contentType)
            ->setParameter('status', Statuses::PUBLISHED)
            ->orderBy('c.id', SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        foreach (array_chunk($ids, self::BATCH) as $batch) {
            // What was loaded before belongs to somebody else, who may still save it.
            $loaded = $this->entityManager->getUnitOfWork()
                ->getIdentityMap()[Content::class] ?? [];

            /** @var list<Content> $records */
            $records = $this->entityManager->createQueryBuilder()
                ->select('c', 'f', 't')
                ->from(Content::class, 'c')
                ->leftJoin('c.fields', 'f')
                ->leftJoin('f.translations', 't')
                ->where('c.id IN (:ids)')
                ->setParameter('ids', $batch)
                ->orderBy('c.id', SortDirection::Descending)
                ->getQuery()
                ->getResult();

            foreach ($records as $record) {
                yield $record;
                if (! in_array($record, $loaded, true)) {
                    $this->forget($record);
                }
            }

            // A record and its fields point at each other: PHP frees them only here.
            unset($records, $record);
            gc_collect_cycles();
        }
    }

    /**
     * Not `clear()`: that would also detach the logged-in user, which the
     * security token and the voters keep using.
     */
    private function forget(Content $record): void
    {
        foreach ($record->getRawFields() as $field) {
            foreach ($field->getTranslations() as $translation) {
                $this->entityManager->detach($translation);
            }
            $this->entityManager->detach($field);
        }

        $this->entityManager->detach($record);
    }
}
