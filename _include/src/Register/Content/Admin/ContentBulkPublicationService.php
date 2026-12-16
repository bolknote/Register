<?php
/**
 * @copyright 2026 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Content\Admin;

use Register\Content\ContentChangeDispatcher;
use Register\Content\ContentId;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Url\ContentSlugService;
use Register\Url\ContentUrlCollisionException;
use Register\Core\Framework\Exception\AccessDeniedException;
use Register\Core\Model\PermissionChecker;
use Register\Core\Pdo\DbLayer;

final readonly class ContentBulkPublicationService
{
    public function __construct(
        private DbLayer                 $dbLayer,
        private PermissionChecker       $permissionChecker,
        private ContentSlugService      $contentSlugService,
        private ContentChangeDispatcher $contentChangeDispatcher,
    ) {
    }

    /**
     * @param list<int> $contentIds
     */
    public function setPublished(ContentType $contentType, array $contentIds, bool $published): int
    {
        if (!$this->permissionChecker->isGranted(PermissionChecker::PERMISSION_CREATE_ARTICLES)) {
            throw new AccessDeniedException('You do not have enough permissions to perform this action.');
        }

        $contentIds = $this->normalizeIds($contentIds);
        $rows       = $this->loadWritableRows($contentType, $contentIds);
        if (\count($rows) !== \count($contentIds)) {
            throw new AccessDeniedException('One or more selected items are unavailable or cannot be edited.');
        }

        $now = time();
        $changedRows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => $published
                ? !(bool)$row['published'] && ($contentType !== ContentType::POST || (int)$row['scheduled_at'] <= $now)
                : (bool)$row['published'] || (int)$row['scheduled_at'] > 0,
        ));
        if ($changedRows === []) {
            return 0;
        }

        if ($published) {
            foreach ($changedRows as $row) {
                $this->assertPublishable($contentType, $row);
            }
        }

        $changedIds = array_map(static fn(array $row): int => (int)$row['id'], $changedRows);
        $query = $this->dbLayer
            ->update(ContentSchema::TABLE_NAME)
            ->set('revision', 'revision + 1')
            ->where('content_type = :content_type')->setParameter('content_type', $contentType->value)
        ;
        if ($published && $contentType === ContentType::POST) {
            // Fixed dates on private drafts live in published_at. Move future
            // dates into the scheduler, just as the editor does on publication.
            $query
                ->set('published', 'CASE WHEN published_at > :visibility_time THEN 0 ELSE 1 END')
                ->setParameter('visibility_time', $now)
                ->set('scheduled_at', 'CASE WHEN published_at > :schedule_time THEN published_at ELSE 0 END')
                ->setParameter('schedule_time', $now)
                ->set('published_at', 'CASE WHEN published_at > :date_time THEN NULL ELSE COALESCE(NULLIF(published_at, 0), :now) END')
                ->setParameter('date_time', $now)
                ->setParameter('now', $now);
        } else {
            $query->set('published', $published ? '1' : '0')->set('scheduled_at', '0');
            if ($published) {
                $query->set('published_at', 'COALESCE(NULLIF(published_at, 0), :now)')->setParameter('now', $now);
            }
        }

        $placeholders = [];
        foreach ($changedIds as $index => $contentId) {
            $placeholder   = 'content_id_' . $index;
            $revision = 'revision_' . $index;
            $placeholders[] = '(id = :' . $placeholder . ' AND revision = :' . $revision . ')';
            $query->setParameter($placeholder, $contentId)->setParameter($revision, (int)$changedRows[$index]['revision']);
        }

        $updated = $query
            ->andWhere('(' . implode(' OR ', $placeholders) . ')')
            ->execute()
            ->affectedRows()
        ;

        if ($updated !== \count($changedIds)) {
            throw new \RuntimeException('The selected content changed while the bulk action was running.');
        }

        $changedContentIds = [];
        foreach ($changedIds as $contentId) {
            if ($contentType === ContentType::PAGE) {
                array_push($changedContentIds, ...$this->contentChangeDispatcher->pageBranch($contentId));
            } else {
                $changedContentIds[] = ContentId::post($contentId);
            }
        }

        $this->contentChangeDispatcher->dispatch(...$changedContentIds);

        return $updated;
    }

    /**
     * @param list<int> $contentIds
     * @return list<array<string, mixed>>
     */
    private function loadWritableRows(ContentType $contentType, array $contentIds): array
    {
        $query = $this->dbLayer
            ->select('id, title, slug, published, scheduled_at, revision')
            ->from(ContentSchema::TABLE_NAME)
            ->where('content_type = :content_type')->setParameter('content_type', $contentType->value)
        ;

        $placeholders = [];
        foreach ($contentIds as $index => $contentId) {
            $placeholder   = 'selected_id_' . $index;
            $placeholders[] = ':' . $placeholder;
            $query->setParameter($placeholder, $contentId);
        }

        $query->andWhere('id IN (' . implode(', ', $placeholders) . ')');

        if (!$this->permissionChecker->isGranted(PermissionChecker::PERMISSION_EDIT_SITE)) {
            $userId = $this->permissionChecker->getUserId();
            if ($userId === null) {
                throw new AccessDeniedException('No authenticated user found.');
            }

            $query->andWhere('author_id = :author_id')->setParameter('author_id', $userId);
        }

        $result = $query->execute();
        $rows   = [];
        while (($row = $result->fetchAssoc()) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private function assertPublishable(ContentType $contentType, array $row): void
    {
        $contentId = (int)$row['id'];
        $status    = $contentType === ContentType::POST
            ? $this->contentSlugService->postStatus($contentId, (string)$row['slug'])
            : $this->contentSlugService->pageStatus($contentId, (string)$row['slug']);
        $allowedStatuses = $contentType === ContentType::PAGE
            ? [ContentSlugService::STATUS_OK, ContentSlugService::STATUS_MAIN_PAGE]
            : [ContentSlugService::STATUS_OK];
        if (!\in_array($status, $allowedStatuses, true)) {
            throw new ContentUrlCollisionException(sprintf(
                'Cannot publish “%s”: its URL is unavailable.',
                (string)$row['title'],
            ));
        }
    }

    /**
     * @param list<int> $contentIds
     * @return non-empty-list<int>
     */
    private function normalizeIds(array $contentIds): array
    {
        $contentIds = array_values(array_unique($contentIds));
        if ($contentIds === [] || \count($contentIds) > 50) {
            throw new \InvalidArgumentException('Select between 1 and 50 items.');
        }

        foreach ($contentIds as $contentId) {
            if ($contentId <= 0) {
                throw new \InvalidArgumentException('Invalid selected item identifier.');
            }
        }

        return $contentIds;
    }
}
