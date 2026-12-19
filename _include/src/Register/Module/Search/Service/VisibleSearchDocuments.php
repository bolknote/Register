<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Module\Search\Service;

use Register\Content\ContentId;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Content\PostVisibility;
use Register\Core\Pdo\DbLayer;
use Register\Core\Pdo\QueryBuilder\UnionAll;
use Register\Rose\Entity\ExternalId;
use Register\Rose\Entity\ExternalIdCollection;
use Register\Url\ContentUrlGenerator;

/** The index is updated asynchronously. Check current publication before returning matches. */
final readonly class VisibleSearchDocuments
{
    public function __construct(private DbLayer $dbLayer, private ContentUrlGenerator $urls)
    {
    }

    public function filter(ExternalIdCollection $documents): ExternalIdCollection
    {
        $candidates = $documents->toArray();
        $ids = [];
        $visible = [];
        foreach ($candidates as $candidate) {
            try {
                $id = ContentId::fromString($candidate->getId());
                $ids[$id->type->value][$id->value] = $id->value;
            } catch (\InvalidArgumentException) {
                // Leave identifiers belonging to other index integrations alone.
                $visible[$candidate->getId()] = true;
            }
        }

        $now = time();
        foreach ($ids as $type => $values) {
            foreach (array_chunk($values, 500) as $chunk) {
                $query = $this->dbLayer->select('id')->from(ContentSchema::TABLE_NAME);
                if ($type === ContentType::POST->value) {
                    $query->where("content_type = 'post'")->andWhere(PostVisibility::condition(now: $now));
                } elseif ($this->urls->usesHierarchy()) {
                    $roots = $query->where("content_type = 'page'")->andWhere('published = 1')->andWhere('parent_id IS NULL');
                    $children = $this->dbLayer->select('child.id')->from(ContentSchema::TABLE_NAME . ' AS child')
                        ->innerJoin('search_pages AS parent', 'parent.id = child.parent_id')
                        ->where("child.content_type = 'page'")->andWhere('child.published = 1');
                    $query = $this->dbLayer->withRecursive('search_pages', new UnionAll($roots, $children))
                        ->select('id')->from('search_pages');
                } else {
                    $query->where("content_type = 'page'")->andWhere('published = 1');
                }

                $rows = $query->andWhere('id IN (' . implode(', ', array_fill(0, \count($chunk), '?')) . ')')
                    ->execute($chunk)->fetchColumn();
                foreach ($rows as $value) {
                    $visible[$type . ':' . $value] = true;
                }
            }
        }

        return new ExternalIdCollection(array_filter($candidates, static fn(ExternalId $id): bool => isset($visible[$id->getId()])));
    }
}
