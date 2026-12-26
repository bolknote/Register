<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Module\Blog\Model;

use Register\Content\PostVisibility;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Core\Pdo\DbLayer;
use Register\Url\ContentUrlGenerator;

/** Builds one post index instead of repeating cross-post SQL for every cached route. */
final readonly class PostPageContextProvider
{
    public function __construct(
        private DbLayer             $dbLayer,
        private ContentUrlGenerator $contentUrlGenerator,
        private BlogPageCache       $pageCache,
    ) {
    }

    public function forPost(int $postId): ?PostPageContext
    {
        return $this->pageCache->indexedPostContext($postId, $this->buildIndex(...));
    }

    private function buildIndex(): PostPageContextIndex
    {
        $result = $this->dbLayer
            ->select('p.id, p.title, p.published_at, p.slug, p.series, p.author_id, u.name AS author')
            ->from(ContentSchema::TABLE_NAME . ' AS p')
            ->leftJoin('users AS u', 'u.id = p.author_id')
            ->where('p.content_type = :content_type')->setParameter('content_type', ContentType::POST->value)
            ->andWhere(PostVisibility::condition('p'))
            ->orderBy('p.published_at ASC, p.id ASC')
            ->execute()
        ;

        $posts = [];
        $series = [];
        $back = [];
        $forward = [];
        $previousId = null;
        $monthPosts = [];
        $authors = [];
        while (($row = $result->fetchAssoc()) !== false) {
            $id = (int)$row['id'];
            $publishedAt = (int)$row['published_at'];
            $slug = (string)$row['slug'];
            $seriesName = (string)$row['series'];
            $monthKey = date('Y-n', $publishedAt);
            $day = (int)date('j', $publishedAt);

            $posts[$id] = [
                (string)$row['title'],
                $this->contentUrlGenerator->post($slug),
                (string)($row['author'] ?? ''),
                $seriesName,
                $publishedAt,
                $slug,
            ];
            if ($previousId !== null) {
                $back[$id] = $previousId;
                $forward[$previousId] = $id;
            }

            $previousId = $id;
            $monthPosts[$monthKey][$day][] = $id;
            if ($seriesName !== '') {
                $series[$seriesName][] = $id;
            }

            if ($row['author_id'] !== null) {
                $authors[(int)$row['author_id']] = true;
            }
        }

        foreach ($series as &$postIds) {
            $postIds = array_reverse($postIds);
        }

        unset($postIds);

        return new PostPageContextIndex(
            $posts,
            $series,
            $back,
            $forward,
            $monthPosts,
            \count($authors) > 1,
        );
    }
}
