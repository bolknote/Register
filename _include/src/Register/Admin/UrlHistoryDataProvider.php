<?php

declare(strict_types = 1);

namespace Register\Admin;

use Register\AdminYard\Database\Key;
use Register\AdminYard\Database\PdoDataProvider;
use Register\AdminYard\Database\SafeDataProviderException;
use Register\AdminYard\Database\TypeTransformerInterface;
use Register\Content\ContentId;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Url\ContentUrlCollisionException;
use Register\Url\TagUrlAliasRepository;
use Register\Url\UrlHistoryService;

/** Preserves the URLs of actual authorized AdminYard writes, including inline patches. */
final readonly class UrlHistoryDataProvider extends PdoDataProvider
{
    public const string EXPECTED_REVISION = '_register_expected_revision';

    private UrlHistoryInsertState $insertState;

    public function __construct(
        private \PDO $pdo,
        TypeTransformerInterface $typeTransformer,
        private UrlHistoryService $history,
        private TagUrlAliasRepository $tagAliases,
        private string $prefix,
    ) {
        parent::__construct($pdo, $typeTransformer);
        $this->insertState = new UrlHistoryInsertState();
    }

    /**
     * @param array<mixed> $dataTypes
     * @param array<\Register\AdminYard\Database\LogicalExpression> $conditions
     * @param array<mixed> $data
     */
    #[\Override]
    public function updateEntity(string $tableName, array $dataTypes, array $conditions, Key $primaryKey, array $data): void
    {
        $expectedRevision = $data[self::EXPECTED_REVISION] ?? null;
        unset($data[self::EXPECTED_REVISION]);

        try {
            $write = function () use ($tableName, $dataTypes, $conditions, $primaryKey, $data, $expectedRevision): void {
                if ($expectedRevision !== null) {
                    $this->assertPageRevision($tableName, $primaryKey, $expectedRevision);
                }

                if ($tableName === $this->prefix . 'tags' && isset($data['url'])) {
                    $url = (string)$data['url'];
                    if ($url === '' || preg_match('/\s/u', $url) === 1) {
                        $source = trim($url) !== '' ? $url : (string)($data['name'] ?? '');
                        $data['url'] = $this->tagAliases->generate($source, $primaryKey->getIntId());
                    }
                }

                parent::updateEntity($tableName, $dataTypes, $conditions, $primaryKey, $data);
            };
            if ($tableName === $this->prefix . ContentSchema::TABLE_NAME && (isset($data['slug']) || isset($data['parent_id']))) {
                $row = $this->getEntity($tableName, ['id' => 'int', 'content_type' => 'string'], [], $conditions, $primaryKey);
                if ($row !== null) {
                    $this->history->changeContent(new ContentId(ContentType::from((string)$row['column_content_type']), $primaryKey->getIntId()), $write);
                    return;
                }
            }

            if ($tableName === $this->prefix . 'tags') {
                $this->history->changeTag($primaryKey->getIntId(), $write);
                return;
            }

            if ($expectedRevision !== null) {
                $this->history->run($write);
            } else {
                $write();
            }
        } catch (ContentUrlCollisionException $exception) {
            throw $this->safeCollision($exception);
        }
    }

    /**
     * @param array<mixed> $dataTypes
     * @param array<mixed> $data
     */
    #[\Override]
    public function createEntity(string $tableName, array $dataTypes, array $data): void
    {
        $this->insertState->id = null;
        $isContent = $tableName === $this->prefix . ContentSchema::TABLE_NAME;
        $isTag = $tableName === $this->prefix . 'tags';
        if (!$isContent && !$isTag) {
            parent::createEntity($tableName, $dataTypes, $data);
            return;
        }

        try {
            $this->history->run(function () use ($tableName, $dataTypes, $data, $isContent, $isTag): void {
                if ($isTag) {
                    $url = (string)($data['url'] ?? '');
                    if ($url === '' || $url === ($data['name'] ?? null) || preg_match('/\s/u', $url) === 1) {
                        $data['url'] = $this->tagAliases->generate(trim($url) !== '' ? $url : (string)($data['name'] ?? ''));
                    } else {
                        $this->tagAliases->assertAvailable($url, 0);
                    }
                }

                parent::createEntity($tableName, $dataTypes, $data);
                // MySQL clears PDO::lastInsertId() on commit; keep the AdminYard contract intact.
                $this->insertState->id = parent::lastInsertId();
                if ($isContent) {
                    $this->history->assertCreatedContentAvailable((int)$this->insertState->id);
                }
            });
        } catch (ContentUrlCollisionException $exception) {
            throw $this->safeCollision($exception);
        }
    }

    #[\Override]
    public function lastInsertId(): ?string
    {
        return $this->insertState->id ?? parent::lastInsertId();
    }

    /** Checks again while holding the content-row lock, including against scheduler writes. */
    private function assertPageRevision(string $tableName, Key $primaryKey, mixed $expectedRevision): void
    {
        if ($tableName !== $this->prefix . ContentSchema::TABLE_NAME
            || !\is_int($expectedRevision) && !\is_string($expectedRevision)
            || !ctype_digit((string)$expectedRevision)
        ) {
            throw new \LogicException('Expected revision must identify a page-content update.');
        }

        $lock = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $statement = $this->pdo->prepare("SELECT revision FROM $tableName WHERE id = :id AND content_type = 'page'" . $lock);
        if ($statement === false) {
            throw new SafeDataProviderException('Cannot save entity to database', 500);
        }

        $statement->execute(['id' => $primaryKey->getIntId()]);

        $revision = $statement->fetchColumn();
        if ($revision === false || (string)$revision !== (string)$expectedRevision) {
            throw new SafeDataProviderException('Outdated version', 422);
        }
    }

    private function safeCollision(ContentUrlCollisionException $exception): SafeDataProviderException
    {
        return new SafeDataProviderException(
            $exception->getMessage() === ContentUrlCollisionException::PATH_TOO_LONG
                ? ContentUrlCollisionException::PATH_TOO_LONG
                : 'The entity with same parameters already exists.',
            422,
            $exception,
        );
    }
}
