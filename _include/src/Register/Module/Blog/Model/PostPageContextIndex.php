<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Module\Blog\Model;

/** Serializable, bounded source for all cross-post fragments on cached post pages. */
final readonly class PostPageContextIndex
{
    /**
     * @param array<int, array{string, string, string, string, int, string}> $posts title, link, author, series, published timestamp, slug
     * @param array<string, list<int>> $series
     * @param array<int, int> $back
     * @param array<int, int> $forward
     * @param array<string, array<int, list<int>>> $monthPosts
     */
    public function __construct(
        private array $posts,
        private array $series,
        private array $back,
        private array $forward,
        private array $monthPosts,
        private bool  $showAuthors,
    ) {
    }

    /** Keep all direct references needed by posts in this ID range, including links outside it. */
    public function slice(int $start, int $size): self
    {
        $offset = $size - 1;
        $ids = array_fill_keys(range($start, $start + $offset), true);
        $back = array_intersect_key($this->back, $ids);
        $forward = array_intersect_key($this->forward, $ids);
        $months = [];
        $series = [];
        foreach (array_intersect_key($this->posts, $ids) as $post) {
            $month = date('Y-n', $post[4]);
            $months[$month] = $this->monthPosts[$month] ?? [];
            if ($post[3] !== '') {
                $series[$post[3]] = $this->series[$post[3]] ?? [];
            }
        }

        $ids += array_fill_keys($back, true) + array_fill_keys($forward, true);
        foreach ($months as $days) {
            foreach ($days as $dayIds) {
                $ids += array_fill_keys($dayIds, true);
            }
        }

        foreach ($series as $relatedIds) {
            $ids += array_fill_keys($relatedIds, true);
        }

        return new self(array_intersect_key($this->posts, $ids), $series, $back, $forward, $months, $this->showAuthors);
    }

    public function forPost(int $postId): ?PostPageContext
    {
        $post = $this->posts[$postId] ?? null;
        if (!\is_array($post)) {
            return null;
        }

        $seeAlso = [];
        if ($post[3] !== '') {
            foreach ($this->series[$post[3]] ?? [] as $relatedId) {
                if ($relatedId === $postId || !isset($this->posts[$relatedId])) {
                    continue;
                }

                $seeAlso[] = $this->link($relatedId);
            }
        }

        $backId = $this->back[$postId] ?? null;
        $forwardId = $this->forward[$postId] ?? null;

        $publishedAt = $post[4];
        $dayUrls = [];
        $monthKey = date('Y-n', $publishedAt);
        foreach ($this->monthPosts[$monthKey] ?? [] as $day => $postIds) {
            foreach ($postIds as $monthPostId) {
                if (isset($this->posts[$monthPostId])) {
                    $dayUrls[$day][] = $this->posts[$monthPostId][5];
                }
            }
        }

        return new PostPageContext(
            $this->showAuthors ? $post[2] : '',
            $seeAlso,
            $backId === null ? null : $this->link($backId),
            $forwardId === null ? null : $this->link($forwardId),
            (int)date('Y', $publishedAt),
            (int)date('n', $publishedAt),
            (int)date('j', $publishedAt),
            $post[5],
            $dayUrls,
        );
    }

    /** @return array{title: string, link: string} */
    private function link(int $postId): array
    {
        return [
            'title' => $this->posts[$postId][0],
            'link'  => $this->posts[$postId][1],
        ];
    }
}
