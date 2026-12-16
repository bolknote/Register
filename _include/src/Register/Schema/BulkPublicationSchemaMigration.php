<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Schema;

use Register\Core\Pdo\DbLayer;

/** Repair posts published with a future date by the old bulk action. */
final readonly class BulkPublicationSchemaMigration implements SchemaMigrationInterface
{
    public function __construct(private FuturePublicationSchemaMigration $futurePublication)
    {
    }

    #[\Override]
    public function fromGeneration(): int
    {
        return 41;
    }

    #[\Override]
    public function toGeneration(): int
    {
        return 42;
    }

    #[\Override]
    public function migrate(DbLayer $dbLayer): void
    {
        $this->futurePublication->scheduleFutureContent($dbLayer, postsOnly: true);
    }
}
