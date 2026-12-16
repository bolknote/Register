<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace unit\Register\Schema;

use Codeception\Test\Unit;
use Register\Core\Pdo\DbLayerSqlite;
use Register\Core\Pdo\SchemaBuilderInterface;
use Register\Import\ExternalImportMapSchema;
use Register\Schema\ExternalAuthorSchemaMigration;

final class ExternalAuthorSchemaMigrationTest extends Unit
{
    public function testBackfillsOldMappingsInBatchesAndCanBeRetried(): void
    {
        $db = new DbLayerSqlite(new \PDO('sqlite::memory:'), 'test_');
        $table = ExternalImportMapSchema::TABLE_NAME;
        $db->createTable($table, static function (SchemaBuilderInterface $schema): void {
            $schema->addString('source', 32)->addString('external_scope', 64)
                ->addString('entity_type', 32)->addString('external_id', 128)
                ->addString('target_type', 32)->addInteger('target_id', true)
                ->addLongText('source_data', nullable: false)
                ->setPrimaryKey(['source', 'external_scope', 'entity_type', 'external_id'])
                ->addIndex('target_idx', ['target_type', 'target_id']);
        });
        $insert = $db->insert($table)
            ->setValue('source', ':source')->setValue('external_scope', ':scope')
            ->setValue('entity_type', "'comment'")->setValue('external_id', ':external')
            ->setValue('target_type', "'comment'")->setValue('target_id', ':id')
            ->setValue('source_data', ':data');
        for ($i = 1; $i <= 300; ++$i) {
            $insert->execute([
                'source' => $i === 1 ? 'other' : 'telegram',
                'scope' => $i > 150 ? '2' : '1',
                'external' => (string)($i % 150),
                'id' => $i,
                'data' => json_encode(['telegram' => ['comment' => ['author' => [
                    'id' => $i === 2 ? 'invalid' : 'user' . $i,
                ]]]], JSON_THROW_ON_ERROR),
            ]);
        }

        $migration = new ExternalAuthorSchemaMigration();
        $migration->migrate($db);
        $migration->migrate($db);
        self::assertTrue($db->indexExists($table, 'target_idx'));
        self::assertTrue($db->indexExists($table, 'author_idx'));
        self::assertTrue($db->indexExists($table, 'target_order_idx'));
        $authors = $db->select('external_author')->from($table)->orderBy('target_id')->execute()->fetchColumn();
        self::assertCount(300, $authors);
        self::assertSame(['', '', 'user3'], array_slice($authors, 0, 3));
        self::assertSame(['user150', 'user151'], array_slice($authors, 149, 2));
        self::assertSame('user300', $authors[299]);
    }
}
