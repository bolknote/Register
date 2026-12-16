<?php
/**
 * @copyright 2026 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Import\Telegram;

use Register\Comment\CommentImportService;
use Register\Comment\CommentSchema;
use Register\Content\ContentId;
use Register\Content\ContentType;
use Register\Core\Model\UserpicSchema;
use Register\Core\Pdo\DbLayer;
use Register\Core\Pdo\QueryBuilder\SelectBuilder;
use Register\Import\ExternalImportMapRepository;
use Register\Import\ExternalImportMapSchema;

/** Binds Telegram identities to pictures, filling only comments without an existing picture. */
final readonly class TelegramAvatarService
{
    private const int BATCH = 128;

    public function __construct(
        private DbLayer $db,
        private ExternalImportMapRepository $maps,
        private CommentImportService $comments,
        private TelegramAvatarStorage $storage,
    ) {
    }

    public static function validAuthor(string $author): bool
    {
        return preg_match('/^(?:user|channel)([1-9][0-9]{0,15})$/D', $author, $matches) === 1
            && (int)$matches[1] <= 9_007_199_254_740_991;
    }

    /** @param array<mixed> $data */
    public static function commentAuthor(array $data): string
    {
        $author = $data['telegram']['comment']['author']['id'] ?? null;

        return \is_string($author) && self::validAuthor($author) ? $author : '';
    }

    /**
     * @param list<string> $authors
     * @return list<string>
     */
    public function requests(int $scope, array $authors = [], int $limit = 10): array
    {
        $query = $this->missingComments($scope)
            ->addSelect('retry.source_data AS retry_data')
            ->leftJoin(ExternalImportMapSchema::TABLE_NAME . ' AS retry', $this->authorJoin('retry', 'avatar_request'));
        if ($authors !== []) {
            $parameters = [];
            foreach ($authors as $i => $author) {
                $parameters[] = ':author' . $i;
                $query->setParameter('author' . $i, $author);
            }

            $query->andWhere('m.external_author IN (' . implode(', ', $parameters) . ')');
        }

        $now = time();
        $selected = [];
        foreach ($this->rows($query) as $row) {
            $author = (string)$row['external_author'];
            if (isset($selected[$author])) {
                continue;
            }

            if ($row['retry_data'] !== null) {
                $retry = json_decode((string)$row['retry_data'], true, 512, JSON_THROW_ON_ERROR);
                if ((int)($retry['retry_at'] ?? 0) > $now) {
                    continue;
                }
            }

            $selected[$author] = true;
            if (\count($selected) >= max(1, min(20, $limit))) {
                break;
            }
        }

        return array_keys($selected);
    }

    /** @param list<int>|null $commentIds */
    public function fillCached(int $scope, ?array $commentIds = null): int
    {
        $query = $this->missingComments($scope)
            ->addSelect('picture.id AS picture_id')
            ->innerJoin(ExternalImportMapSchema::TABLE_NAME . ' AS avatar', $this->authorJoin('avatar', 'avatar'))
            ->innerJoin(UserpicSchema::TABLE_NAME . ' AS picture', 'picture.id = avatar.target_id')
            ->andWhere("avatar.target_type = 'userpic'");
        if ($commentIds === null) {
            return $this->fill($query);
        }

        $filled = 0;
        foreach (array_chunk($commentIds, self::BATCH) as $ids) {
            $batch = clone $query;
            $batch->andWhere('m.target_id IN (' . implode(', ', array_map(intval(...), $ids)) . ')');
            $filled += $this->fill($batch);
        }

        return $filled;
    }

    private function fill(SelectBuilder $query): int
    {
        $filled = 0;
        foreach ($this->rows($query) as $row) {
            $content = new ContentId(ContentType::from((string)$row['content_type']), (int)$row['content_id']);
            if ($this->comments->fillMissingUserpic((int)$row['target_id'], $content, (int)$row['picture_id'])) {
                ++$filled;
            }
        }

        return $filled;
    }

    public function unavailable(int $scope, string $author): void
    {
        $comment = $this->firstMissing($scope, $author);
        if ($comment === null) {
            return;
        }

        $data = ['retry_at' => time() + 86_400];
        $this->maps->store('telegram', (string)$scope, 'avatar_request', $author, 'comment', (int)$comment['target_id'],
            hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)), $data, time());
    }

    public function accept(int $scope, string $author, string $uniqueId, string $bytes): int
    {
        if (!self::validAuthor($author) || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $uniqueId) !== 1) {
            throw new \UnexpectedValueException('The Telegram avatar identity is invalid.');
        }

        if ($this->firstMissing($scope, $author) === null) {
            return 0;
        }

        $image = $this->storage->store($bytes);
        $pictureId = $this->pictureId($image);
        $data = ['file_unique_id' => $uniqueId];
        $this->maps->store('telegram', (string)$scope, 'avatar', $author, 'userpic', $pictureId,
            $image['content_hash'], $data, time());

        return $this->fill($this->missingComments($scope)
            ->addSelect($pictureId . ' AS picture_id')
            ->andWhere('m.external_author = :author')->setParameter('author', $author));
    }

    /** @return array<string, mixed>|null */
    private function firstMissing(int $scope, string $author): ?array
    {
        if (!self::validAuthor($author)) {
            throw new \UnexpectedValueException('The Telegram avatar author is invalid.');
        }

        $row = $this->missingComments($scope)
            ->andWhere('m.external_author = :author')->setParameter('author', $author)
            ->limit(1)->execute()->fetchAssoc();

        return $row === false ? null : $row;
    }

    /**
     * @param 'avatar'|'retry' $alias
     * @param 'avatar'|'avatar_request' $entity
     */
    private function authorJoin(string $alias, string $entity): string
    {
        return "$alias.source = m.source AND $alias.external_scope = m.external_scope"
            . " AND $alias.entity_type = '$entity' AND $alias.external_id = m.external_author";
    }

    private function missingComments(int $scope): SelectBuilder
    {
        return $this->db->select('m.target_id, m.external_id, m.external_author, c.content_type, c.content_id')
            ->from(ExternalImportMapSchema::TABLE_NAME . ' AS m')
            ->innerJoin(CommentSchema::TABLE_NAME . ' AS c', 'c.id = m.target_id')
            ->where("m.source = 'telegram' AND m.entity_type = 'comment' AND m.target_type = 'comment'")
            ->andWhere('m.external_scope = :scope')->setParameter('scope', (string)$scope)
            ->andWhere("m.external_author <> ''")
            ->andWhere('c.userpic_id IS NULL')->andWhere('c.deleted = 0')
            ->orderBy('m.target_id', 'm.external_id');
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function rows(SelectBuilder $query): \Generator
    {
        $query->limit(self::BATCH)
            ->andWhere('(m.target_id, m.external_id) > (:last_id, :last_external)')
            ->setParameter('last_id', 0)->setParameter('last_external', '');
        do {
            $rows = $query->execute()->fetchAssocAll();
            foreach ($rows as $row) {
                yield $row;
            }

            if (\count($rows) < self::BATCH) {
                return;
            }

            // Filling a picture removes that row from the next result set.
            // Seek past the last mapping instead of skipping rows by offset.
            $last = $rows[self::BATCH - 1];
            $query->setParameter('last_id', (int)$last['target_id'])
                ->setParameter('last_external', $last['external_id']);
        } while (true);
    }

    /** @param array{storage_key: string, content_hash: string, mime_type: string, width: int, height: int, byte_size: int} $image */
    private function pictureId(array $image): int
    {
        $find = fn(): array|false => $this->db->select('id')->from(UserpicSchema::TABLE_NAME)
            ->where('content_hash = :hash')->setParameter('hash', $image['content_hash'])->execute()->fetchAssoc();
        $existing = $find();
        if ($existing !== false) {
            return (int)$existing['id'];
        }

        try {
            $insert = $this->db->insert(UserpicSchema::TABLE_NAME);
            foreach ($image as $key => $value) {
                $insert->setValue($key, ':' . $key)->setParameter($key, $value);
            }

            $insert->setValue('source_url', ':source')->setParameter('source', '')
                ->setValue('created_time', ':time')->setParameter('time', time())->execute();
            return (int)$this->db->insertId();
        } catch (\PDOException $exception) {
            $existing = $find();
            if ($existing === false) {
                throw $exception;
            }

            return (int)$existing['id'];
        }
    }
}
