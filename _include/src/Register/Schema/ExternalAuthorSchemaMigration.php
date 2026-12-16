<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Schema;

use Register\Core\Pdo\DbLayer;
use Register\Core\Pdo\SchemaBuilderInterface;
use Register\Import\ExternalImportMapSchema;
use Register\Import\Telegram\TelegramAvatarService;

final readonly class ExternalAuthorSchemaMigration implements SchemaMigrationInterface
{
    private const int BATCH = 128;

    #[\Override]
    public function fromGeneration(): int
    {
        return 40;
    }

    #[\Override]
    public function toGeneration(): int
    {
        return 41;
    }

    #[\Override]
    public function migrate(DbLayer $dbLayer): void
    {
        $table = ExternalImportMapSchema::TABLE_NAME;
        $dbLayer->addField($table, 'external_author', SchemaBuilderInterface::TYPE_STRING, 32, false, '', 'external_id');
        // Old imports only recorded author IDs inside provenance JSON. Read
        // bounded pages in primary-key order, including on an interrupted retry.
        $scope = '';
        $id = '';
        do {
            $rows = $dbLayer->select('external_scope, external_id, source_data')
                ->from($table)
                ->where("source = 'telegram' AND entity_type = 'comment' AND target_type = 'comment'")
                ->andWhere("external_author = ''")
                ->andWhere('(external_scope, external_id) > (:scope, :id)')
                ->setParameter('scope', $scope)->setParameter('id', $id)
                ->orderBy('external_scope', 'external_id')->limit(self::BATCH)
                ->execute()->fetchAssocAll();
            $updates = [];
            foreach ($rows as $row) {
                $scope = (string)$row['external_scope'];
                $id = (string)$row['external_id'];
                $data = json_decode((string)$row['source_data'], true);
                $author = \is_array($data) ? TelegramAvatarService::commentAuthor($data) : '';
                if ($author !== '') {
                    $updates[$scope][] = [$id, $author];
                }
            }

            foreach ($updates as $updateScope => $authors) {
                $query = $dbLayer->update($table)
                    ->where("source = 'telegram' AND entity_type = 'comment' AND target_type = 'comment'")
                    ->andWhere('external_scope = :scope')->setParameter('scope', $updateScope)
                    ->andWhere("external_author = ''");
                $ids = [];
                $cases = [];
                foreach ($authors as $i => [$externalId, $author]) {
                    $ids[] = ':id' . $i;
                    $cases[] = 'WHEN :match' . $i . ' THEN :author' . $i;
                    $query->setParameter('id' . $i, $externalId)->setParameter('match' . $i, $externalId)
                        ->setParameter('author' . $i, $author);
                }

                $query->set('external_author', 'CASE external_id ' . implode(' ', $cases) . ' ELSE external_author END')
                    ->andWhere('external_id IN (' . implode(', ', $ids) . ')')->execute();
            }
        } while (\count($rows) === self::BATCH);

        $dbLayer->addIndex($table, 'author_idx', ExternalImportMapSchema::AUTHOR_INDEX);
        $dbLayer->addIndex($table, 'target_order_idx', ExternalImportMapSchema::TARGET_ORDER_INDEX);
    }
}
