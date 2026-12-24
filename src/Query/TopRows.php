<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Query;

/**
 * How much the reports read of values that visitors send: paths, Referers,
 * search terms, campaigns. Anybody can make up any number of them, so a query
 * grouped by such a value returns the largest groups only, and what is left as
 * one group named OTHER. The totals stay right, and the memory a report needs
 * does not depend on what somebody sent.
 */
final class TopRows
{
    /**
     * Groups of one query. Far more than a report lists.
     */
    public const LIMIT = 5000;

    /**
     * Stored pages: a big site has more of them than of anything else, and one
     * takes little memory.
     */
    public const PAGES = 20_000;

    /**
     * What the smaller groups are summed up as; also a value of the tables,
     * see DailyCap. Not a path, so it never becomes a link.
     */
    public const OTHER = '(other)';
}
