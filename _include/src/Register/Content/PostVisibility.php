<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Content;

/** SQL predicate shared by public post listings, links and individual pages. */
final class PostVisibility
{
    /** @param ''|'content_item' $alias */
    public static function forPostsAndPages(string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : $alias . '.';

        return '(' . self::condition($alias) . ' OR (' . $prefix . "content_type = 'page' AND " . $prefix . 'published = 1))';
    }

    /** @param ''|'p'|'c'|'content'|'content_item' $alias */
    public static function condition(string $alias = '', ?int $now = null): string
    {
        $prefix = $alias === '' ? '' : $alias . '.';

        return $prefix . 'published = 1 AND ' . $prefix . 'published_at IS NOT NULL AND '
            . $prefix . 'published_at <= ' . ($now ?? time());
    }
}
