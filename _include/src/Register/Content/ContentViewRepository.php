<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Content;

use Psr\Cache\CacheItemPoolInterface;
use Register\Comment\CommentSchema;
use Register\Core\Framework\StatefulServiceInterface;
use Register\Core\Pdo\DbLayer;
use Register\Core\Pdo\DbLayerPostgres;
use Register\Core\Pdo\DbLayerSqlite;
use Register\Core\Pdo\PDO;

/** Writes daily aggregates and builds popular/hot post rankings without storing visitor data. */
final class ContentViewRepository implements StatefulServiceInterface, ContentViewRecorderInterface
{
    private const string TOTAL_CACHE_PREFIX = 'content_view_total_v2_';

    private const string TOTAL_VERSION_PREFIX = 'content_view_total_version_v1_';

    /** @var array<string, true> */
    private array $pendingTotalInvalidations = [];

    /** @var array<string, ContentId> */
    private array $pendingMirrorIds = [];

    public function __construct(
        private readonly DbLayer                 $dbLayer,
        private readonly ?CacheItemPoolInterface $totalCache = null,
        private readonly ?PDO                    $pdo = null,
        private readonly ?\Closure               $publishTotals = null,
    )
    {
    }

    #[\Override]
    public function record(ContentId $contentId, ?string $day = null): void
    {
        $this->recordBatch(new ContentViewIncrement($contentId, $day ?? gmdate('Y-m-d')));
    }

    public function recordBatch(ContentViewIncrement ...$increments): void
    {
        if ($increments === []) {
            return;
        }

        /** @var array<string, ContentViewIncrement> $aggregated */
        $aggregated = [];
        foreach ($increments as $increment) {
            $key = $increment->key();
            $existing = $aggregated[$key] ?? null;
            $aggregated[$key] = $existing instanceof ContentViewIncrement
                ? new ContentViewIncrement(
                    $increment->contentId,
                    $increment->day,
                    $existing->views + $increment->views,
                )
                : $increment;
        }

        $table = $this->dbLayer->getPrefix() . ContentViewSchema::TABLE_NAME;
        foreach (array_chunk(array_values($aggregated), 250) as $chunkIndex => $chunk) {
            $parameters = [];
            $values = [];
            foreach ($chunk as $rowIndex => $increment) {
                $parameterPrefix = 'view_' . $chunkIndex . '_' . $rowIndex . '_';
                $values[] = sprintf(
                    '(:%stype, :%sid, :%sday, :%scount)',
                    $parameterPrefix,
                    $parameterPrefix,
                    $parameterPrefix,
                    $parameterPrefix,
                );
                $parameters[$parameterPrefix . 'type'] = $increment->contentId->type->value;
                $parameters[$parameterPrefix . 'id'] = $increment->contentId->value;
                $parameters[$parameterPrefix . 'day'] = $increment->day;
                $parameters[$parameterPrefix . 'count'] = $increment->views;
            }

            $conflict = match (true) {
                $this->dbLayer instanceof DbLayerPostgres => ' ON CONFLICT (content_type, content_id, day)'
                    . ' DO UPDATE SET views = ' . $table . '.views + EXCLUDED.views',
                $this->dbLayer instanceof DbLayerSqlite => ' ON CONFLICT (content_type, content_id, day)'
                    . ' DO UPDATE SET views = views + excluded.views',
                default => ' ON DUPLICATE KEY UPDATE views = views + VALUES(views)',
            };
            $this->dbLayer->query(
                'INSERT INTO ' . $table . ' (content_type, content_id, day, views) VALUES '
                . implode(', ', $values)
                . $conflict,
                $parameters,
            );
        }

        foreach ($aggregated as $increment) {
            $this->invalidateTotal($increment->contentId);
        }

        if ($this->publishTotals !== null) {
            $ids = array_values(array_map(static fn(ContentViewIncrement $item): ContentId => $item->contentId, $aggregated));
            if ($this->pdo instanceof PDO && $this->pdo->inTransaction()) {
                foreach ($ids as $id) {
                    $this->pendingMirrorIds[(string)$id] = $id;
                }

                $this->pdo->afterCommitOnce('early-page-view-totals', function (): void {
                    $ids = array_values($this->pendingMirrorIds);
                    $this->pendingMirrorIds = [];
                    $this->databaseTotals($ids);
                });
                $this->pdo->afterRollbackOnce('early-page-view-totals', function (): void { $this->pendingMirrorIds = []; });
            } else {
                $this->databaseTotals($ids);
            }
        }
    }

    public function total(ContentId $contentId): int
    {
        return $this->totals([$contentId])[(string)$contentId];
    }

    /**
     * @param list<ContentId> $contentIds
     * @return array<string, int>
     */
    public function totals(array $contentIds): array
    {
        $result = [];
        foreach ($contentIds as $contentId) {
            $result[(string)$contentId] = 0;
        }

        if ($result === []) {
            return [];
        }

        if (!$this->totalCache instanceof CacheItemPoolInterface) {
            return $this->databaseTotals($contentIds);
        }

        $contentByCacheKey = [];
        foreach ($contentIds as $requestedContentId) {
            $contentByCacheKey[$this->totalCacheKey($requestedContentId)] = $requestedContentId;
        }

        $versions = [];
        foreach ($contentByCacheKey as $cacheKey => $cachedContentId) {
            $versions[$cacheKey] = $this->totalVersion($cachedContentId);
        }

        $missing = [];
        $items = [];
        foreach ($this->totalCache->getItems(array_keys($contentByCacheKey)) as $cacheKey => $item) {
            $items[$cacheKey] = $item;
        }

        foreach ($contentByCacheKey as $cacheKey => $cachedContentId) {
            $item = $items[$cacheKey] ?? null;
            $cached = $item?->isHit() === true ? $item->get() : null;
            $value = \is_array($cached)
                && ($cached['version'] ?? null) === $versions[$cacheKey]
                && \is_int($cached['value'] ?? null)
                && $cached['value'] >= 0
                ? $cached['value']
                : null;
            if (!isset($this->pendingTotalInvalidations[$cacheKey]) && $value !== null) {
                $result[(string)$cachedContentId] = $value;
                continue;
            }

            $missing[] = $cachedContentId;
        }

        if ($missing === []) {
            return $result;
        }

        $loaded = $this->databaseTotals($missing);
        foreach ($missing as $missingContentId) {
            $value = $loaded[(string)$missingContentId];
            $result[(string)$missingContentId] = $value;
            if (isset($this->pendingTotalInvalidations[$this->totalCacheKey($missingContentId)])) {
                continue;
            }

            $cacheKey = $this->totalCacheKey($missingContentId);
            $version = $versions[$cacheKey];
            if ($this->totalVersion($missingContentId) !== $version) {
                // A concurrent view changed this total after our SELECT. Its
                // invalidation version wins; never overwrite it with this snapshot.
                continue;
            }

            $item = $items[$cacheKey] ?? $this->totalCache->getItem($cacheKey);
            $item->set(['version' => $version, 'value' => $value]);
            $this->totalCache->saveDeferred($item);
        }

        $this->totalCache->commit();

        return $result;
    }

    #[\Override]
    public function clearState(): void
    {
        if (!$this->pdo instanceof PDO || !$this->pdo->inTransaction()) {
            $this->pendingTotalInvalidations = [];
            $this->pendingMirrorIds = [];
        }
    }

    /**
     * @param list<ContentId> $contentIds
     * @return array<string, int>
     */
    private function databaseTotals(array $contentIds): array
    {
        $result = [];
        $idsByType = [];
        foreach ($contentIds as $contentId) {
            $result[(string)$contentId] = 0;
            $idsByType[$contentId->type->value][$contentId->value] = $contentId->value;
        }

        foreach ($idsByType as $type => $ids) {
            $parameters = ['content_type' => $type];
            $placeholders = [];
            foreach (array_values($ids) as $index => $id) {
                $name = 'view_content_' . $index;
                $placeholders[] = ':' . $name;
                $parameters[$name] = $id;
            }

            $rows = $this->dbLayer
                ->select('content_id, SUM(views) AS view_count')
                ->from(ContentViewSchema::TABLE_NAME)
                ->where('content_type = :content_type')
                ->andWhere('content_id IN (' . implode(', ', $placeholders) . ')')
                ->groupBy('content_id')
                ->execute($parameters)
                ->fetchAssocAll()
            ;
            foreach ($rows as $row) {
                $result[$type . ':' . (int)$row['content_id']] = (int)$row['view_count'];
            }
        }

        if ($this->pdo === null || !$this->pdo->inTransaction()) {
            $this->publishTotals?->__invoke($result);
        }

        return $result;
    }

    private function totalCacheKey(ContentId $contentId): string
    {
        return self::TOTAL_CACHE_PREFIX . hash('sha256', (string)$contentId);
    }

    private function totalVersionKey(ContentId $contentId): string
    {
        return self::TOTAL_VERSION_PREFIX . hash('sha256', (string)$contentId);
    }

    private function totalVersion(ContentId $contentId): string
    {
        if (!$this->totalCache instanceof CacheItemPoolInterface) {
            throw new \LogicException('A content-view cache version requires a cache pool.');
        }

        $item = $this->totalCache->getItem($this->totalVersionKey($contentId));
        $value = $item->isHit() ? $item->get() : null;
        if (\is_string($value) && preg_match('/^[a-f0-9]{16}$/D', $value) === 1) {
            return $value;
        }

        $value = bin2hex(random_bytes(8));
        $item->set($value);
        $this->totalCache->save($item);

        return $value;
    }

    private function invalidateTotal(ContentId $contentId): void
    {
        if (!$this->totalCache instanceof CacheItemPoolInterface) {
            return;
        }

        $totalCache = $this->totalCache;
        $cacheKey = $this->totalCacheKey($contentId);
        $versionKey = $this->totalVersionKey($contentId);
        if ($this->pdo instanceof PDO && $this->pdo->inTransaction()) {
            // Keep the old committed value visible to concurrent readers. This
            // request bypasses it below; COMMIT removes it for future requests.
            $this->pendingTotalInvalidations[$cacheKey] = true;
            $this->pdo->afterCommitOnce('content-view-total:' . (string)$contentId, function () use ($totalCache, $cacheKey, $versionKey): void {
                $totalCache->deleteItem($cacheKey);
                $totalCache->deleteItem($versionKey);
                unset($this->pendingTotalInvalidations[$cacheKey]);
            });
            $this->pdo->afterRollbackOnce('content-view-total:' . (string)$contentId, function () use ($cacheKey): void {
                unset($this->pendingTotalInvalidations[$cacheKey]);
            });
            return;
        }

        $totalCache->deleteItem($cacheKey);
        $totalCache->deleteItem($versionKey);
    }

    /** @return list<int> */
    public function popularPostIds(int $limit): array
    {
        return $this->rankedPostIds($limit, null, false);
    }

    /** @return list<int> */
    public function hotPostIds(int $limit, int $days = 7): array
    {
        if ($days < 1) {
            throw new \InvalidArgumentException('The hot-ranking window must be positive.');
        }

        return $this->rankedPostIds($limit, gmdate('Y-m-d', time() - ($days - 1) * 86400), true);
    }

    /** @return list<int> */
    private function rankedPostIds(int $limit, ?string $sinceDay, bool $includeComments): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The ranking limit must be positive.');
        }

        $viewQuery = $this->dbLayer
            ->select('content_id, SUM(views) AS score')
            ->from(ContentViewSchema::TABLE_NAME)
            ->where('content_type = :content_type')->setParameter('content_type', ContentType::POST->value)
            ->groupBy('content_id')
        ;
        if ($sinceDay !== null) {
            $viewQuery->andWhere('day >= :since_day')->setParameter('since_day', $sinceDay);
        }

        $views = [];
        foreach ($viewQuery->execute()->fetchAssocAll() as $row) {
            $views[(int)$row['content_id']] = (int)$row['score'];
        }

        $comments = [];
        if ($includeComments) {
            $commentSince = strtotime(($sinceDay ?? gmdate('Y-m-d')) . ' 00:00:00 UTC');
            $rows = $this->dbLayer
                ->select('content_id, COUNT(*) AS score')
                ->from(CommentSchema::TABLE_NAME)
                ->where('content_type = :content_type')->setParameter('content_type', ContentType::POST->value)
                ->andWhere('shown = 1')
                ->andWhere('time >= :since')->setParameter('since', $commentSince)
                ->groupBy('content_id')
                ->execute()
                ->fetchAssocAll()
            ;
            foreach ($rows as $row) {
                $comments[(int)$row['content_id']] = (int)$row['score'];
            }
        }

        $ranked = [];
        $rows = $this->dbLayer
            ->select('id, featured, published_at')
            ->from(ContentSchema::TABLE_NAME)
            ->where('content_type = :content_type')->setParameter('content_type', ContentType::POST->value)
            ->andWhere(PostVisibility::condition())
            ->execute()
            ->fetchAssocAll()
        ;
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $score = (float)($views[$id] ?? 0)
                + ($includeComments ? 5.0 * (float)($comments[$id] ?? 0) : 0.0);
            if ($score <= 0.0) {
                continue;
            }

            if ((bool)$row['featured']) {
                $score *= 1.25;
            }

            $ranked[] = ['id' => $id, 'score' => $score, 'published_at' => (int)$row['published_at']];
        }

        usort($ranked, static function (array $left, array $right): int {
            $scoreComparison = $right['score'] <=> $left['score'];

            return $scoreComparison !== 0
                ? $scoreComparison
                : $right['published_at'] <=> $left['published_at'];
        });

        return array_map(
            static fn(array $row): int => $row['id'],
            array_slice($ranked, 0, $limit),
        );
    }
}
