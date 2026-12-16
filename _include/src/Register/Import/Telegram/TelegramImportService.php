<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Import\Telegram;

use Register\Comment\Comment;
use Register\Comment\CommentImport;
use Register\Comment\CommentImportService;
use Register\Comment\CommentRepository;
use Register\Content\ContentId;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Core\Comment\CommentHtml;
use Register\Core\Pdo\DbLayer;
use Register\Import\ExternalImportMapRepository;
use Register\Module\Reactions\ReactionAggregate;
use Register\Module\Reactions\ReactionAggregateRepository;
use Register\Module\Reactions\ReactionAggregateSchema;
use Register\Module\Reactions\ReactionAggregateTargetType;
use Register\Url\ContentUrlAliasSchema;

/** Idempotently reconciles Telegram comments and aggregate reactions with live Register data. */
final readonly class TelegramImportService
{
    private const string SOURCE = 'telegram';

    private const string COMMENT_ENTITY = 'comment';

    public function __construct(
        private DbLayer                     $dbLayer,
        private \PDO                        $pdo,
        private CommentImportService        $commentImportService,
        private CommentRepository           $commentRepository,
        private ReactionAggregateRepository $reactionRepository,
        private ExternalImportMapRepository $mapRepository,
        private TelegramManagedMediaStorage $mediaStorage,
        private string                      $baseUrl,
        private ?TelegramSettings           $settings = null,
        private ?TelegramAvatarService      $avatars = null,
    ) {
    }

    /**
     * @return array{
     *     dry_run: bool,
     *     source: array<string, mixed>,
     *     archive: array<string, int>,
     *     changes: array<string, int>,
     *     excluded_roots: list<array<string, mixed>>
     * }
     */
    public function importFile(
        string $path,
        ?int $siteAuthorUserId = null,
        bool $dryRun = false,
        string $clientOriginalName = '',
    ): array
    {
        $config = $this->settings?->liveConfig() ?? new TelegramLiveImportConfig();
        $authorUserId = $config->authorUserId;
        $ownerTelegramId = $config->ownerTelegramUserId;
        return $this->importPackage(
            TelegramExportPackage::fromFile($path, $clientOriginalName),
            $siteAuthorUserId ?? ($authorUserId > 0 ? $authorUserId : null),
            $dryRun,
            siteAuthorTelegramIds: $ownerTelegramId > 0 ? ['user' . $ownerTelegramId] : [],
        );
    }

    /**
     * Import a bounded live thread snapshot without reconciling archive-only reactions.
     *
     * @param list<string> $siteAuthorTelegramIds
     * @return array<string, mixed>
     */
    public function importLiveSnapshot(string $json, bool $publishComments = true, array $siteAuthorTelegramIds = [], ?int $siteAuthorUserId = null, ?TelegramFileClientInterface $fileClient = null): array
    {
        $package = $fileClient === null ? TelegramExportPackage::fromJson($json) : TelegramExportPackage::fromLiveSnapshot($json, $fileClient);
        return $this->importPackage($package, $siteAuthorUserId, false, true, $publishComments, $siteAuthorTelegramIds);
    }

    /**
     * @return array{
     *     dry_run: bool,
     *     source: array<string, mixed>,
     *     archive: array<string, int>,
     *     changes: array<string, int>,
     *     excluded_roots: list<array<string, mixed>>
     * }
     * @param list<string> $siteAuthorTelegramIds
     */
    private function importPackage(
        TelegramExportPackage $package,
        ?int $siteAuthorUserId,
        bool $dryRun,
        bool $liveSnapshot = false,
        bool $publishComments = true,
        array $siteAuthorTelegramIds = [],
    ): array {
        $siteHost = strtolower((string)parse_url($this->baseUrl, PHP_URL_HOST));
        if ($siteHost === '') {
            throw new \LogicException('The configured site URL has no host.');
        }

        $postIndex = $this->postIndex();
        $basePath = trim(rawurldecode((string)parse_url($this->baseUrl, PHP_URL_PATH)), '/');
        $archive = $package->discussionArchive()->extract(
            static function (string $path) use ($postIndex, $basePath): ?array {
                if ($basePath !== '') {
                    if (!str_starts_with($path, $basePath . '/')) {
                        return null;
                    }

                    $path = substr($path, \strlen($basePath) + 1);
                }

                $post = $postIndex[$path] ?? null;
                return \is_array($post) ? $post : null;
            },
            [$siteHost],
            $siteAuthorTelegramIds,
        );
        $source = (array)$archive['source'];
        $chatId = $this->positiveInt($source['chat_id'] ?? null, 'chat ID');
        $scope = (string)$chatId;
        $owner = $this->siteAuthor($siteAuthorUserId);
        $maps = $this->mapRepository->forScope(self::SOURCE, $scope, self::COMMENT_ENTITY);
        $genericMapIds = array_fill_keys(array_keys($maps), true);
        foreach ($this->legacyCommentMaps($chatId) as $messageId => $legacyMap) {
            $maps[$messageId] ??= $legacyMap;
        }

        $reactionRows = $liveSnapshot ? [] : $this->telegramReactions($chatId);
        $now = time();
        $changes = [
            'comments_inserted'              => 0,
            'comments_updated'               => 0,
            'comments_avatars_filled'         => 0,
            'comments_unchanged'             => 0,
            'comments_media_available'       => 0,
            'comments_media_unavailable'     => 0,
            'comments_media_preserved'       => 0,
            'comments_media_repaired'        => 0,
            'comments_local_edits_preserved' => 0,
            'comments_stale_ignored'         => 0,
            'legacy_mappings_backfilled'     => 0,
            'provenance_updated'             => 0,
            'reaction_groups_inserted'       => 0,
            'reaction_groups_updated'        => 0,
            'reaction_groups_unchanged'      => 0,
            'reaction_groups_removed'        => 0,
        ];

        $startedTransaction = false;
        $createdMediaFiles = [];
        $avatarCommentIds = [];
        try {
            if (!$this->pdo->inTransaction()) {
                $this->pdo->beginTransaction();
                $startedTransaction = true;
            }

            foreach ((array)$archive['threads'] as $thread) {
                if (!\is_array($thread)) {
                    throw new \UnexpectedValueException('A Telegram thread is malformed.');
                }

                $contentId = ContentId::post($this->positiveInt($thread['content_id'] ?? null, 'post ID'));
                $rootMessageId = $this->positiveInt($thread['root_message_id'] ?? null, 'root message ID');
                $rootCreatedAt = $this->positiveInt($thread['root_date_unixtime'] ?? null, 'root message timestamp');
                if ($liveSnapshot) {
                    $this->storeLivePostMapping($scope, $rootMessageId, $contentId->value, $thread, $now);
                }

                $threadComments = $thread['comments'] ?? null;
                if (!\is_array($threadComments) || !array_is_list($threadComments)) {
                    throw new \UnexpectedValueException('A Telegram thread has no valid comment list.');
                }

                $orderedComments = $this->orderComments($threadComments, $rootMessageId);

                foreach ($orderedComments as $sourceComment) {
                    $messageId = $this->positiveInt($sourceComment['message_id'] ?? null, 'comment message ID');
                    $externalId = (string)$messageId;
                    if (($sourceComment['reference'] ?? false) === true) {
                        if (!$liveSnapshot) {
                            throw new TelegramMissingReference();
                        }

                        $referenceMap = $maps[$externalId] ?? null;
                        $referenceData = $referenceMap['source_data']['telegram'] ?? [];
                        $referenceComment = \is_array($referenceMap)
                            ? $this->commentRepository->find($this->mappedCommentId($referenceMap, $externalId)) : null;
                        if (!$referenceComment instanceof Comment) {
                            throw new TelegramMissingReference();
                        }

                        if (!$referenceComment->contentId->equals($contentId)
                            || (int)($referenceData['root_message_id'] ?? 0) !== $rootMessageId
                            || ($referenceData['comment']['parent_message_id'] ?? null) !== ($sourceComment['parent_message_id'] ?? null)
                        ) {
                            throw new TelegramMissingReference();
                        }

                        continue;
                    }

                    $parentMessageId = $sourceComment['parent_message_id'] ?? null;
                    $parentId = null;
                    if ($parentMessageId !== null) {
                        $parentExternalId = (string)$this->positiveInt($parentMessageId, 'parent message ID');
                        $parentMap = $maps[$parentExternalId] ?? null;
                        if (!\is_array($parentMap)) {
                            throw new \UnexpectedValueException(
                                'Telegram comment ' . $messageId . ' has an unresolved parent.',
                            );
                        }

                        $parentId = (int)$parentMap['target_id'];
                    }

                    $author = \is_array($sourceComment['author'] ?? null)
                        ? $sourceComment['author']
                        : [];
                    $isSiteAuthor = (bool)($author['is_site_author'] ?? false);
                    $userId = $isSiteAuthor ? ($owner['id'] ?? null) : null;
                    $name = $isSiteAuthor && isset($owner['name'])
                        ? $owner['name']
                        : trim((string)($author['name'] ?? ''));
                    if ($name === '') {
                        $name = 'Telegram user';
                    }

                    $name = mb_substr($name, 0, 50);
                    $createdAt = $this->positiveInt($sourceComment['date_unixtime'] ?? null, 'comment timestamp');
                    $modifiedAt = (int)($sourceComment['edited_unixtime'] ?? 0);
                    $modifiedAt = $modifiedAt > $createdAt ? $modifiedAt : null;
                    $existingMap = $maps[$externalId] ?? null;
                    if (!$liveSnapshot && \is_array($existingMap)) {
                        $previous = $this->mappedSourceComment($existingMap['source_data'] ?? []);
                        // Desktop exports have no bot update ID. Keep the last known event
                        // at the same timestamp so a delayed callback cannot undo this import.
                        if ($this->sourceTime($sourceComment) === $this->sourceTime($previous)
                            && (int)($previous['bot_update_id'] ?? 0) > 0
                        ) {
                            $sourceComment['bot_update_id'] = max((int)($sourceComment['bot_update_id'] ?? 0), (int)$previous['bot_update_id']);
                        }
                    }

                    if (\is_array($existingMap)
                        && $this->isOlderSource($sourceComment, $existingMap['source_data'] ?? [], $liveSnapshot)
                    ) {
                        ++$changes['comments_stale_ignored'];
                        continue;
                    }

                    $media = \is_array($sourceComment['media'] ?? null) ? $sourceComment['media'] : [];
                    $mediaResult = $this->commentText(
                        $sourceComment,
                        $package,
                        $chatId,
                        $messageId,
                        $dryRun,
                        $liveSnapshot ? $this->mappedSourceComment($existingMap['source_data'] ?? []) : [],
                        $this->mappedMediaState($existingMap['source_data'] ?? []),
                        $liveSnapshot,
                    );
                    $text = $mediaResult['text'];
                    foreach ($mediaResult['created_files'] as $createdMediaFile) {
                        $createdMediaFiles[] = $createdMediaFile;
                    }

                    $availableMedia = 0;
                    $unavailableMedia = 0;
                    foreach ($mediaResult['state'] as $mediaState) {
                        if ($mediaState['status'] === 'available') {
                            ++$availableMedia;
                        } else {
                            ++$unavailableMedia;
                        }
                    }

                    $changes['comments_media_available'] += $availableMedia;
                    $changes['comments_media_unavailable'] += $unavailableMedia;
                    $changes['comments_media_preserved'] += $mediaResult['preserved_count'];
                    $comment = new CommentImport(
                        $contentId,
                        $name,
                        $text,
                        $parentId,
                        $createdAt,
                        $userId,
                        $modifiedAt,
                    );
                    $sourceHash = (string)($sourceComment['source_hash'] ?? '');
                    if (preg_match('/^[a-f0-9]{64}$/D', $sourceHash) !== 1) {
                        $sourceHash = TelegramDiscussionArchive::commentHash($sourceComment);
                    }

                    $sourceData = $this->sourceData(
                        $source,
                        $thread,
                        $sourceComment,
                        $text,
                        $mediaResult['state'],
                    );

                    if (!\is_array($existingMap)) {
                        $commentId = $this->commentImportService->import($comment);
                        if ($publishComments && !$this->commentImportService->publish($commentId, $contentId)) {
                            throw new \RuntimeException('A newly imported Telegram comment could not be published.');
                        }

                        ++$changes['comments_inserted'];
                        $createdMapAt = $now;
                    } else {
                        $commentId = $this->mappedCommentId($existingMap, $externalId);
                        $storedComment = $this->commentRepository->find($commentId);
                        if (!$storedComment instanceof Comment) {
                            throw new \UnexpectedValueException(
                                'Telegram comment ' . $messageId . ' is mapped to a different content item.',
                            );
                        }

                        if (!$storedComment->contentId->equals($contentId)) {
                            throw new \UnexpectedValueException(
                                'Telegram comment ' . $messageId . ' is mapped to a different content item.',
                            );
                        }

                        $previousSourceData = $existingMap['source_data'] ?? [];
                        $previousModifiedAt = $this->mappedModifiedAt($previousSourceData);
                        $previousRenderedHash = $this->mappedString(
                            $previousSourceData,
                            'rendered_text_sha256',
                        );
                        $previousMediaHash = $this->mappedString(
                            $previousSourceData,
                            'media_state_sha256',
                        );
                        $currentMediaHash = $this->mediaStateHash($mediaResult['state']);
                        $storedTextHash = hash('sha256', $storedComment->text);
                        $hasLocalEdit = $previousRenderedHash !== null
                            && !hash_equals($previousRenderedHash, $storedTextHash);
                        $hasSourceChange = (string)($existingMap['source_hash'] ?? '') !== $sourceHash;
                        $hasMediaChange = $previousMediaHash !== null
                            && !hash_equals($previousMediaHash, $currentMediaHash);
                        $repairsLegacyPlaceholder = $this->hasLegacyMediaPlaceholder($storedComment->text);
                        $previousComment = $this->mappedSourceComment($previousSourceData);
                        $wasSiteAuthor = ($previousComment['author']['is_site_author'] ?? false) === true;
                        $hasIdentityChange = $isSiteAuthor && $userId !== null
                            && ($storedComment->userId !== $userId || $storedComment->name !== $name)
                            || ($wasSiteAuthor && !$isSiteAuthor && $storedComment->userId !== null);
                        $needsSynchronization = ($modifiedAt !== null && $modifiedAt > $previousModifiedAt)
                            || $hasSourceChange
                            || $hasMediaChange
                            || $hasIdentityChange
                            || $repairsLegacyPlaceholder;

                        if ($hasIdentityChange && $hasLocalEdit) {
                            $identityRepair = new CommentImport(
                                $storedComment->contentId,
                                $name,
                                $storedComment->text,
                                $storedComment->parentId,
                                $storedComment->time,
                                $userId,
                                $storedComment->modifyTime > 0 ? $storedComment->modifyTime : null,
                            );
                            if ($this->commentImportService->synchronize($commentId, $identityRepair)) {
                                ++$changes['comments_updated'];
                            }

                            ++$changes['comments_local_edits_preserved'];
                            $this->discardCreatedMedia($mediaResult['created_files'], $createdMediaFiles);
                        } elseif ($needsSynchronization && !$hasLocalEdit) {
                            if ($this->commentImportService->synchronize($commentId, $comment)) {
                                ++$changes['comments_updated'];
                                if ($media !== [] && ($hasMediaChange || $repairsLegacyPlaceholder)) {
                                    ++$changes['comments_media_repaired'];
                                }
                            } else {
                                ++$changes['comments_unchanged'];
                            }
                        } elseif ($hasLocalEdit && $needsSynchronization) {
                            ++$changes['comments_local_edits_preserved'];
                            ++$changes['comments_unchanged'];
                            $this->discardCreatedMedia($mediaResult['created_files'], $createdMediaFiles);
                        } else {
                            ++$changes['comments_unchanged'];
                        }

                        $createdMapAt = (int)($existingMap['created_at'] ?? $now);
                    }

                    $shouldStoreMap = !isset($genericMapIds[$externalId])
                        || !\is_array($existingMap)
                        || (string)($existingMap['source_hash'] ?? '') !== $sourceHash
                        || ($existingMap['source_data'] ?? null) !== $sourceData;
                    if ($shouldStoreMap) {
                        $this->mapRepository->store(
                            self::SOURCE,
                            $scope,
                            self::COMMENT_ENTITY,
                            $externalId,
                            'comment',
                            $commentId,
                            $sourceHash,
                            $sourceData,
                            $now,
                            $createdMapAt,
                            TelegramAvatarService::commentAuthor($sourceData),
                        );
                        if (\is_array($existingMap)) {
                            if (!isset($genericMapIds[$externalId])) {
                                ++$changes['legacy_mappings_backfilled'];
                            } else {
                                ++$changes['provenance_updated'];
                            }
                        }
                    }

                    $avatarCommentIds[] = $commentId;
                    $maps[$externalId] = [
                        'target_type' => 'comment',
                        'target_id'   => $commentId,
                        'source_hash' => $sourceHash,
                        'source_data' => $sourceData,
                        'created_at'  => $createdMapAt,
                        'updated_at'  => $now,
                    ];
                    $genericMapIds[$externalId] = true;

                    if ($liveSnapshot) {
                        continue;
                    }

                    $commentReactions = $sourceComment['reactions'] ?? null;
                    if (!\is_array($commentReactions) || !array_is_list($commentReactions)) {
                        throw new \UnexpectedValueException('A Telegram comment has an invalid reaction list.');
                    }

                    $this->syncReactions(
                        ReactionAggregateTargetType::COMMENT,
                        $commentId,
                        $contentId,
                        $chatId,
                        $messageId,
                        'comment',
                        $commentReactions,
                        $createdAt,
                        $reactionRows,
                        $changes,
                    );
                }

                if ($liveSnapshot) {
                    continue;
                }

                $postReactions = $thread['post_reactions'] ?? null;
                if (!\is_array($postReactions) || !array_is_list($postReactions)) {
                    throw new \UnexpectedValueException('A Telegram post has an invalid reaction list.');
                }

                $this->syncReactions(
                    ReactionAggregateTargetType::POST,
                    $contentId->value,
                    $contentId,
                    $chatId,
                    $rootMessageId,
                    'post',
                    $postReactions,
                    $rootCreatedAt,
                    $reactionRows,
                    $changes,
                );
            }

            if (!$dryRun) {
                $changes['comments_avatars_filled'] = $this->avatars?->fillCached($chatId, $avatarCommentIds) ?? 0;
            }

            if ($startedTransaction) {
                if ($dryRun) {
                    $this->pdo->rollBack();
                    $this->removeMediaFiles($createdMediaFiles);
                } else {
                    $this->pdo->commit();
                }
            } elseif ($dryRun) {
                throw new \LogicException('A dry-run import cannot join an existing transaction.');
            }
        } catch (\Throwable $throwable) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            $this->removeMediaFiles($createdMediaFiles);

            throw $throwable;
        }

        return [
            'dry_run'       => $dryRun,
            'source'        => $source,
            'archive'       => (array)$archive['stats'],
            'changes'       => $changes,
            'excluded_roots' => array_values((array)$archive['excluded_roots']),
        ];
    }

    /** @param array<string, mixed> $thread */
    private function storeLivePostMapping(string $scope, int $rootMessageId, int $contentId, array $thread, int $now): void
    {
        $data = ['date_unixtime' => (int)$thread['root_date_unixtime'], 'post_url' => (string)$thread['post_url']];
        $previous = $this->mapRepository->find(self::SOURCE, $scope, 'post', (string)$rootMessageId);
        if (\is_array($previous) && (int)$previous['target_id'] === $contentId) {
            foreach (['discussion_scope', 'discussion_message_id'] as $key) {
                if (isset($previous['source_data'][$key])) {
                    $data[$key] = $previous['source_data'][$key];
                }
            }
        }

        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $this->mapRepository->store(self::SOURCE, $scope, 'post', (string)$rootMessageId, 'post', $contentId, $hash, $data, $now);
        $channelId = (int)($thread['channel_export_id'] ?? 0);
        $channelMessageId = (int)($thread['channel_message_id'] ?? 0);
        if ($channelId > 0 && $channelMessageId > 0 && (string)$channelId !== $scope) {
            $data['discussion_scope'] = $scope;
            $data['discussion_message_id'] = $rootMessageId;
            $this->mapRepository->store(self::SOURCE, (string)$channelId, 'post', (string)$channelMessageId, 'post', $contentId,
                hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)), $data, $now);
        }
    }

    /** @return array{type: string, id: int, content_id: int, date: int, scope: int, message_id: int}|null */
    public function liveReactionTarget(int $scope, int $messageId): ?array
    {
        $maps = $this->mapRepository->forScope(self::SOURCE, (string)$scope, self::COMMENT_ENTITY);
        $maps += $this->legacyCommentMaps($scope);
        $commentMap = $maps[$messageId] ?? null;
        if (\is_array($commentMap)) {
            $comment = $this->commentRepository->find((int)$commentMap['target_id']);
            if ($comment instanceof Comment) {
                return ['type' => 'comment', 'id' => $comment->id, 'content_id' => $comment->contentId->value,
                    'date' => $comment->time, 'scope' => $scope, 'message_id' => $messageId];
            }
        }

        $post = $this->mapRepository->forScope(self::SOURCE, (string)$scope, 'post')[$messageId] ?? null;
        if (\is_array($post)) {
            return ['type' => 'post', 'id' => $post['target_id'], 'content_id' => $post['target_id'],
                'date' => (int)($post['source_data']['date_unixtime'] ?? $post['created_at']),
                'scope' => (int)($post['source_data']['discussion_scope'] ?? $scope),
                'message_id' => (int)($post['source_data']['discussion_message_id'] ?? $messageId)];
        }

        // Archives from before the live bridge already retain the root in comment provenance.
        foreach ($maps as $map) {
            if ((int)($map['source_data']['telegram']['root_message_id'] ?? 0) !== $messageId) {
                continue;
            }

            $comment = $this->commentRepository->find($map['target_id']);
            if ($comment instanceof Comment) {
                return ['type' => 'post', 'id' => $comment->contentId->value, 'content_id' => $comment->contentId->value,
                    'date' => (int)($map['source_data']['telegram']['comment']['date_unixtime'] ?? $comment->time),
                    'scope' => $scope, 'message_id' => $messageId];
            }
        }

        return null;
    }

    /**
     * @param array{type: string, id: int, content_id: int, date: int, scope: int, message_id: int} $target
     * @return list<array<string, mixed>>
     */
    public function liveReactionCounts(array $target): array
    {
        $prefix = $target['scope'] . ':' . $target['message_id'] . ':' . $target['type'] . ':';
        $result = [];
        foreach ($this->telegramReactions($target['scope']) as $row) {
            if ((string)$row['target_type'] === $target['type'] && (int)$row['target_id'] === $target['id']
                && str_starts_with((string)$row['source_key'], $prefix)
            ) {
                $reaction = (array)$row['source_data'];
                $reaction['emoji'] = (string)$row['emoji'];
                $reaction['count'] = (int)$row['reaction_count'];
                $result[] = $reaction;
            }
        }

        return $result;
    }

    /**
     * @param array{type: string, id: int, content_id: int, date: int, scope: int, message_id: int} $target
     * @param list<array<string, mixed>> $reactions
     * @return array<string, int>
     */
    public function synchronizeLiveReactions(array $target, array $reactions, int $sourceScope, int $sourceMessageId): array
    {
        $changes = array_fill_keys(['reaction_groups_inserted', 'reaction_groups_updated', 'reaction_groups_unchanged', 'reaction_groups_removed'], 0);
        $rows = $this->telegramReactions($target['scope']);
        $contentId = ContentId::post($target['content_id']);
        $type = ReactionAggregateTargetType::from($target['type']);
        $this->syncReactions($type, $target['id'], $contentId, $target['scope'], $target['message_id'], $target['type'],
            $reactions, $target['date'], $rows, $changes);
        if ($sourceScope !== $target['scope'] || $sourceMessageId !== $target['message_id']) {
            // A channel update and its automatic discussion forward share one aggregate.
            $rows = $this->telegramReactions($sourceScope);
            $this->syncReactions($type, $target['id'], $contentId, $sourceScope, $sourceMessageId, $target['type'],
                [], $target['date'], $rows, $changes);
        }

        return $changes;
    }

    /** @return array<string, array{content_id: int, canonical_path: string}> */
    private function postIndex(): array
    {
        $posts = [];
        $canonicalPaths = [];
        $rows = $this->dbLayer
            ->select('id, slug')
            ->from(ContentSchema::TABLE_NAME)
            ->where('content_type = :content_type')->setParameter('content_type', ContentType::POST->value)
            ->andWhere('published = 1')
            ->execute()
            ->fetchAssocAll()
        ;
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $path = trim(rawurldecode((string)$row['slug']), '/');
            if ($id <= 0 || $path === '' || isset($posts[$path])) {
                throw new \UnexpectedValueException('Published post paths are missing or duplicated.');
            }

            $posts[$path] = ['content_id' => $id, 'canonical_path' => $path];
            $canonicalPaths[$id] = $path;
        }

        $aliases = $this->dbLayer
            ->select('path, content_id')
            ->from(ContentUrlAliasSchema::TABLE_NAME)
            ->execute()
            ->fetchAssocAll()
        ;
        foreach ($aliases as $alias) {
            $id = (int)$alias['content_id'];
            $canonicalPath = $canonicalPaths[$id] ?? null;
            $path = trim(rawurldecode((string)$alias['path']), '/');
            if ($canonicalPath !== null && $path !== '') {
                $posts[$path] = ['content_id' => $id, 'canonical_path' => $canonicalPath];
            }
        }

        return $posts;
    }

    /** @return array{id: int, name: string}|array{} */
    private function siteAuthor(?int $requestedUserId): array
    {
        $query = $this->dbLayer
            ->select('id, name, login')
            ->from('users')
        ;
        if ($requestedUserId !== null) {
            $query->where('id = :id')->setParameter('id', $requestedUserId);
        } else {
            $query->where('edit_site = 1')->orderBy('id')->limit(1);
        }

        $row = $query->execute()->fetchAssoc();
        if ($row === false) {
            if ($requestedUserId !== null) {
                throw new \InvalidArgumentException('The selected site-author user does not exist.');
            }

            return [];
        }

        return [
            'id'   => (int)$row['id'],
            'name' => trim((string)$row['name']) !== ''
                ? trim((string)$row['name'])
                : (string)$row['login'],
        ];
    }

    /**
     * Reads the one-off E2 migration ledger so the first recurring import does not duplicate
     * historical Telegram comments. The compatibility path is intentionally read-only.
     *
     * @return array<int, array<string, mixed>>
     */
    private function legacyCommentMaps(int $chatId): array
    {
        if (!$this->dbLayer->tableExists('e2_import_map') || $chatId >= 9_000_000_000) {
            return [];
        }

        $namespaceStart = $chatId * 1_000_000_000;
        $rows = $this->dbLayer
            ->select('source_id, target_id, source_data')
            ->from('e2_import_map')
            ->where('entity_type = :entity_type')->setParameter('entity_type', 'comment_telegram')
            ->execute()
            ->fetchAssocAll()
        ;

        $result = [];
        foreach ($rows as $row) {
            $sourceId = (int)$row['source_id'];
            if ($sourceId <= $namespaceStart || $sourceId >= $namespaceStart + 1_000_000_000) {
                continue;
            }

            $messageId = $sourceId - $namespaceStart;
            if ($messageId <= 0 || $messageId >= 1_000_000_000) {
                continue;
            }

            try {
                $sourceData = json_decode((string)$row['source_data'], true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $sourceData = [];
            }

            if (!\is_array($sourceData)) {
                $sourceData = [];
            }

            $legacyComment = \is_array($sourceData['TelegramComment'] ?? null)
                ? $sourceData['TelegramComment']
                : [];
            $sourceHash = $legacyComment === []
                ? hash('sha256', (string)$row['source_data'])
                : TelegramDiscussionArchive::commentHash($legacyComment);
            $createdAt = (int)($legacyComment['date_unixtime'] ?? time());
            $result[$messageId] = [
                'target_type' => 'comment',
                'target_id'   => (int)$row['target_id'],
                'source_hash' => $sourceHash,
                'source_data' => $sourceData,
                'created_at'  => max(0, $createdAt),
                'updated_at'  => max(0, (int)($legacyComment['edited_unixtime'] ?? $createdAt)),
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $sourceComment
     * @param array<string, mixed> $previousSource
     * @param array<mixed> $previousState
     * @return array{
     *     text: string,
     *     state: list<array{status: 'available'|'unavailable', kind: string, source_sha256: string}>,
     *     created_files: list<string>,
     *     preserved_count: int
     * }
     */
    private function commentText(
        array                 $sourceComment,
        TelegramExportPackage $package,
        int                   $chatId,
        int                   $messageId,
        bool                  $dryRun,
        array                 $previousSource = [],
        array                 $previousState = [],
        bool                  $liveSnapshot = false,
    ): array {
        $html = (string)($sourceComment['html'] ?? '');
        $state = [];
        $createdFiles = [];
        $unavailableKinds = [];
        $preservedCount = 0;
        $existingMedia = null;
        $handledPositions = [];
        try {
            foreach ((array)($sourceComment['media'] ?? []) as $position => $media) {
                if (!\is_array($media)) {
                    continue;
                }

                $mediaPosition = (int)$position + 1;
                $relativePath = trim((string)($media['path'] ?? ''));
                $sourceSha256 = hash('sha256', $relativePath);
                $storedMedia = null;
                if ($liveSnapshot && str_starts_with($relativePath, 'live/')) {
                    $identity = preg_replace('~^live/[1-9][0-9]*/[1-9][0-9]*-~', '', $relativePath);
                    foreach ((array)($previousSource['media'] ?? []) as $previousPosition => $previousMedia) {
                        $previousPath = (string)($previousMedia['path'] ?? '');
                        if (!str_starts_with($previousPath, 'live/')
                            || preg_replace('~^live/[1-9][0-9]*/[1-9][0-9]*-~', '', $previousPath) !== $identity
                        ) {
                            continue;
                        }

                        $sourceIdentity = (string)($previousState[$previousPosition]['source_sha256'] ?? '');
                        $prefix = hash('sha256', $previousPath) . ':';
                        if (str_starts_with($sourceIdentity, $prefix)) {
                            $storedMedia = $this->mediaStorage->findForMessage($chatId, $messageId, substr($sourceIdentity, \strlen($prefix)));
                        }

                        break;
                    }
                }

                $storedMedia ??= $this->mediaStorage->import(
                    $package,
                    $relativePath,
                    $chatId,
                    $messageId,
                    $mediaPosition,
                    $dryRun,
                    ($media['sticker'] ?? false) === true,
                );
                $mediaStateIdentity = $storedMedia === null ? null : substr($storedMedia['sha256'] ?? $storedMedia['storage_id'] ?? '', 0, 20);
                if ($storedMedia === null && !$liveSnapshot) {
                    if ($existingMedia === null) {
                        $existingMedia = $this->mediaStorage->existingForMessage($chatId, $messageId);
                        foreach (array_keys($handledPositions) as $handledPosition) {
                            unset($existingMedia[$handledPosition]);
                        }
                    }

                    $storedMedia = $existingMedia[$mediaPosition] ?? null;
                    if ($storedMedia !== null) {
                        $mediaStateIdentity = $storedMedia['storage_id'];
                        ++$preservedCount;
                    }
                }

                if ($existingMedia !== null) {
                    unset($existingMedia[$mediaPosition]);
                }

                $handledPositions[$mediaPosition] = true;
                if ($storedMedia === null) {
                    $kind = $this->missingMediaKind($media);
                    $unavailableKinds[] = $kind;
                    $state[] = [
                        'status'        => 'unavailable',
                        'kind'          => $kind,
                        'source_sha256' => $sourceSha256,
                    ];
                    continue;
                }

                if ($mediaStateIdentity === null) {
                    throw new \LogicException('Available Telegram media has no storage identity.');
                }

                $html .= $this->mediaHtml($storedMedia['url'], $storedMedia['kind'], $media);
                $state[] = [
                    'status'        => 'available',
                    'kind'          => $storedMedia['kind'],
                    'source_sha256' => $sourceSha256 . ':' . $mediaStateIdentity,
                ];
                if ($storedMedia['created_file'] !== null) {
                    $createdFiles[] = $storedMedia['created_file'];
                }
            }

            $existingMedia = $liveSnapshot ? [] : ($existingMedia ?? $this->mediaStorage->existingForMessage($chatId, $messageId));
            foreach (array_keys($handledPositions) as $handledPosition) {
                unset($existingMedia[$handledPosition]);
            }

            foreach ($existingMedia as $position => $storedMedia) {
                $html .= $this->mediaHtml($storedMedia['url'], $storedMedia['kind'], []);
                $state[] = [
                    'status'        => 'available',
                    'kind'          => $storedMedia['kind'],
                    'source_sha256' => 'preserved:' . $position . ':' . $storedMedia['storage_id'],
                ];
                ++$preservedCount;
            }

            if ($unavailableKinds !== []) {
                $kind = \count($unavailableKinds) === 1 ? $unavailableKinds[0] : 'attachment';
                $html .= '<span class="comment-media-missing" data-kind="' . $kind
                    . '" data-count="' . \count($unavailableKinds)
                    . '">Telegram attachment unavailable</span>';
            }

            $stored = CommentHtml::sanitizeImportedForStorage($html);
            if ($stored === '') {
                throw new \UnexpectedValueException(
                    'Telegram comment ' . (int)($sourceComment['message_id'] ?? 0) . ' is empty.',
                );
            }

            return [
                'text'            => $stored,
                'state'           => $state,
                'created_files'   => $createdFiles,
                'preserved_count' => $preservedCount,
            ];
        } catch (\Throwable $exception) {
            $this->removeMediaFiles($createdFiles);
            throw $exception;
        }
    }

    /** @param array<string, mixed> $sourceMedia */
    private function mediaHtml(string $mediaUrl, string $mediaKind, array $sourceMedia): string
    {
        $url = htmlspecialchars($mediaUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $emoji = trim((string)($sourceMedia['emoji'] ?? ''));
        $sticker = ($sourceMedia['sticker'] ?? false) === true;
        $figureClass = $sticker ? 'comment-media comment-sticker-media' : 'comment-media';

        return match ($mediaKind) {
            'lottie' => '<span class="comment-sticker" data-animation="' . $url . '">'
                . htmlspecialchars($emoji !== '' ? $emoji : '✦', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</span>',
            'image' => '<figure class="' . $figureClass . '"><img src="' . $url
                . '" alt="" loading="lazy" decoding="async"></figure>',
            'video' => '<figure class="' . $figureClass . '"><video src="' . $url
                . '"' . ($sticker ? ' class="comment-sticker-video" autoplay loop muted playsinline' : '')
                . ' controls preload="metadata"></video></figure>',
            'audio' => '<span class="comment-media"><audio src="' . $url
                . '" controls preload="metadata"></audio></span>',
            default => '<a class="comment-media-file" href="' . $url . '">'
                . htmlspecialchars(
                    $this->mediaFileName($sourceMedia),
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8',
                )
                . '</a>',
        };
    }

    /** @param array<string, mixed> $media */
    private function missingMediaKind(array $media): string
    {
        if (($media['kind'] ?? null) === 'photo') {
            return 'photo';
        }

        $mimeType = mb_strtolower(trim((string)($media['mime_type'] ?? '')));
        if (str_starts_with($mimeType, 'video/')) {
            return 'video';
        }

        if (str_starts_with($mimeType, 'audio/')) {
            return 'audio';
        }

        return 'attachment';
    }

    /** @param array<string, mixed> $media */
    private function mediaFileName(array $media): string
    {
        $name = basename(trim((string)($media['file_name'] ?? '')));

        return $name !== '' && $name !== '.' ? $name : 'Telegram attachment';
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $thread
     * @param array<string, mixed> $comment
     * @param list<array{status: 'available'|'unavailable', kind: string, source_sha256: string}> $mediaState
     * @return array<string, mixed>
     */
    private function sourceData(
        array $source,
        array $thread,
        array $comment,
        string $renderedText,
        array $mediaState,
    ): array
    {
        return [
            'telegram' => [
                'chat_id'         => (int)$source['chat_id'],
                'chat_name'       => (string)($source['chat_name'] ?? ''),
                'root_message_id' => (int)$thread['root_message_id'],
                'message_id'      => (int)$comment['message_id'],
                'post_url'        => (string)($thread['post_url'] ?? ''),
                'comment'         => $comment,
                'rendered_text_sha256' => hash('sha256', $renderedText),
                'media_state_sha256' => $this->mediaStateHash($mediaState),
                'media_state' => $mediaState,
            ],
        ];
    }

    /** @param array<string, mixed> $mapping */
    private function mappedCommentId(array $mapping, string $externalId): int
    {
        $targetId = (int)($mapping['target_id'] ?? 0);
        if (($mapping['target_type'] ?? null) !== 'comment' || $targetId <= 0) {
            throw new \UnexpectedValueException('Telegram message ' . $externalId . ' has an invalid mapping.');
        }

        return $targetId;
    }

    private function mappedModifiedAt(mixed $sourceData): int
    {
        return (int)($this->mappedSourceComment($sourceData)['edited_unixtime'] ?? 0);
    }

    /** @return array<string, mixed> */
    private function mappedSourceComment(mixed $sourceData): array
    {
        if (!\is_array($sourceData)) {
            return [];
        }

        $telegram = \is_array($sourceData['telegram'] ?? null) ? $sourceData['telegram'] : [];
        $comment = $telegram['comment']
            ?? $sourceData['TelegramComment']
            ?? null;
        return \is_array($comment) ? $comment : [];
    }

    /** @param array<string, mixed> $incoming */
    private function isOlderSource(array $incoming, mixed $sourceData, bool $useUpdateId): bool
    {
        $previous = $this->mappedSourceComment($sourceData);
        $previousTime = $this->sourceTime($previous);
        $incomingTime = $this->sourceTime($incoming);

        return $incomingTime < $previousTime
            || ($useUpdateId && $incomingTime === $previousTime && (int)($incoming['bot_update_id'] ?? 0) < (int)($previous['bot_update_id'] ?? 0));
    }

    /** @param array<string, mixed> $comment */
    private function sourceTime(array $comment): int
    {
        return max((int)($comment['date_unixtime'] ?? 0), (int)($comment['edited_unixtime'] ?? 0));
    }

    /** @return array<mixed> */
    private function mappedMediaState(mixed $sourceData): array
    {
        if (!\is_array($sourceData) || !\is_array($sourceData['telegram'] ?? null)) {
            return [];
        }

        $state = $sourceData['telegram']['media_state'] ?? null;
        return \is_array($state) ? $state : [];
    }

    private function mappedString(mixed $sourceData, string $key): ?string
    {
        if (!\is_array($sourceData) || !\is_array($sourceData['telegram'] ?? null)) {
            return null;
        }

        $value = $sourceData['telegram'][$key] ?? null;

        return \is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1
            ? $value
            : null;
    }

    /** @param list<array{status: 'available'|'unavailable', kind: string, source_sha256: string}> $state */
    private function mediaStateHash(array $state): string
    {
        return hash('sha256', json_encode(
            $state,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    private function hasLegacyMediaPlaceholder(string $storedText): bool
    {
        return str_contains($storedText, 'Telegram attachment is not contained in the JSON:');
    }

    /**
     * @param list<string> $files
     * @param list<string> $allCreatedFiles
     */
    private function discardCreatedMedia(array $files, array &$allCreatedFiles): void
    {
        $this->removeMediaFiles($files);
        if ($files === []) {
            return;
        }

        $discarded = array_fill_keys($files, true);
        $allCreatedFiles = array_values(array_filter(
            $allCreatedFiles,
            static fn(string $file): bool => !isset($discarded[$file]),
        ));
    }

    /** @param list<string> $files */
    private function removeMediaFiles(array $files): void
    {
        $this->mediaStorage->removeCreatedFiles($files);
    }

    /**
     * @param list<array<string, mixed>> $comments
     * @return list<array<string, mixed>>
     */
    private function orderComments(array $comments, int $rootMessageId): array
    {
        $pending = [];
        foreach ($comments as $comment) {
            $id = $this->positiveInt($comment['message_id'] ?? null, 'comment message ID');
            if (isset($pending[$id])) {
                throw new \UnexpectedValueException('A Telegram thread contains duplicate comments.');
            }

            $pending[$id] = $comment;
        }

        ksort($pending);

        $ordered = [];
        $resolved = [$rootMessageId => true];
        while ($pending !== []) {
            $progress = false;
            foreach ($pending as $id => $comment) {
                $parent = $comment['parent_message_id'] ?? null;
                if ($parent !== null && !isset($resolved[(int)$parent])) {
                    continue;
                }

                $ordered[] = $comment;
                $resolved[$id] = true;
                unset($pending[$id]);
                $progress = true;
            }

            if (!$progress) {
                throw new \UnexpectedValueException('A Telegram comment tree has missing or cyclic parents.');
            }
        }

        return $ordered;
    }

    /** @return array<string, array<string, mixed>> */
    private function telegramReactions(int $chatId): array
    {
        $rows = $this->dbLayer
            ->select('target_type, target_id, source_key, reaction, emoji, reaction_count, created_at, source_data')
            ->from(ReactionAggregateSchema::TABLE_NAME)
            ->where('source = :source')->setParameter('source', self::SOURCE)
            ->andWhere('source_key LIKE :prefix')->setParameter('prefix', $chatId . ':%')
            ->execute()
            ->fetchAssocAll()
        ;
        $result = [];
        foreach ($rows as $row) {
            $key = (string)$row['target_type'] . ':' . (int)$row['target_id'] . ':' . (string)$row['source_key'];
            try {
                $sourceData = json_decode((string)$row['source_data'], true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $sourceData = [];
            }

            $row['source_data'] = \is_array($sourceData) ? $sourceData : [];
            $result[$key] = $row;
        }

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $reactions
     * @param array<string, array<string, mixed>> $storedRows
     * @param array<string, int> $changes
     */
    private function syncReactions(
        ReactionAggregateTargetType $targetType,
        int                         $targetId,
        ContentId                   $contentId,
        int                         $chatId,
        int                         $messageId,
        string                      $kind,
        array                       $reactions,
        int                         $createdAt,
        array                       &$storedRows,
        array                       &$changes,
    ): void {
        $prefix = $chatId . ':' . $messageId . ':' . $kind . ':';
        $incomingKeys = [];
        foreach ($reactions as $index => $reaction) {
            $count = $this->positiveInt($reaction['count'] ?? null, 'reaction count');
            $emoji = (string)($reaction['emoji'] ?? '');
            if ($emoji === '') {
                $emoji = '✦';
            }

            $sourceKey = $prefix . $index;
            $rowKey = $targetType->value . ':' . $targetId . ':' . $sourceKey;
            $incomingKeys[$rowKey] = true;
            $aggregate = new ReactionAggregate(
                $targetType,
                $targetId,
                self::SOURCE,
                $sourceKey,
                $this->canonicalReaction($emoji),
                $emoji,
                $count,
                $createdAt,
                $reaction,
            );
            $stored = $storedRows[$rowKey] ?? null;
            $matches = \is_array($stored)
                && (string)$stored['reaction'] === $aggregate->reaction
                && (string)$stored['emoji'] === $aggregate->emoji
                && (int)$stored['reaction_count'] === $aggregate->count
                && (int)$stored['created_at'] === $aggregate->createdAt
                && ($stored['source_data'] ?? []) === $aggregate->sourceData;
            if ($matches) {
                ++$changes['reaction_groups_unchanged'];
                continue;
            }

            $this->reactionRepository->store($aggregate, $contentId, deferUntilCommit: true);
            \is_array($stored)
                ? ++$changes['reaction_groups_updated']
                : ++$changes['reaction_groups_inserted'];
            $storedRows[$rowKey] = [
                'target_type'    => $targetType->value,
                'target_id'      => $targetId,
                'source_key'     => $sourceKey,
                'reaction'       => $aggregate->reaction,
                'emoji'          => $aggregate->emoji,
                'reaction_count' => $aggregate->count,
                'created_at'     => $aggregate->createdAt,
                'source_data'    => $aggregate->sourceData,
            ];
        }

        foreach ($storedRows as $rowKey => $stored) {
            if ((string)($stored['target_type'] ?? '') !== $targetType->value
                || (int)($stored['target_id'] ?? 0) !== $targetId
                || !str_starts_with((string)($stored['source_key'] ?? ''), $prefix)
                || isset($incomingKeys[$rowKey])
            ) {
                continue;
            }

            if ($this->reactionRepository->remove(
                $targetType,
                $targetId,
                self::SOURCE,
                (string)$stored['source_key'],
                $contentId,
                deferUntilCommit: true,
            )) {
                ++$changes['reaction_groups_removed'];
            }

            unset($storedRows[$rowKey]);
        }
    }

    private function canonicalReaction(string $emoji): string
    {
        return match ($emoji) {
            '👍' => 'like',
            '❤', '❤️' => 'love',
            '😁', '😂', '🤣' => 'haha',
            '😮', '😱' => 'wow',
            '😢', '😭' => 'sad',
            '😡', '🤬' => 'angry',
            default => '',
        };
    }

    private function positiveInt(mixed $value, string $label): int
    {
        $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) {
            throw new \UnexpectedValueException('Invalid Telegram ' . $label . '.');
        }

        return $value;
    }
}
