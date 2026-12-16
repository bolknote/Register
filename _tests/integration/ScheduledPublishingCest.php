<?php
/**
 * @copyright 2026 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace integration;

use Register\Content\ContentIdAllocator;
use Psr\Log\NullLogger;
use Register\Content\ContentId;
use Register\Content\ContentPublicationQueueHandler;
use Register\Content\ContentPublicationScheduler;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Module\Search\Service\ContentIndexer;
use Register\Core\Pdo\DbLayer;
use Register\Core\Queue\QueueConsumer;
use Register\Core\Queue\QueueExecutionBudget;
use Register\Core\Queue\QueueHandlerRegistry;
use Register\Core\Queue\QueuePublisher;
use Register\Schema\BulkPublicationSchemaMigration;

final class ScheduledPublishingCest
{
    public function repairsPreviousBulkPublicationsOnceOnUpgrade(\IntegrationTester $I): void
    {
        $db = $I->grabService(DbLayer::class);
        $future = time() + 3600;
        $post = $this->insertScheduledContent($db, ContentType::POST, 'older-bulk-post', $future);
        $page = $this->insertScheduledContent($db, ContentType::PAGE, 'unrelated-page', $future);
        $db->update(ContentSchema::TABLE_NAME)
            ->set('published', '1')->set('published_at', 'scheduled_at')->set('scheduled_at', '0')
            ->where('id IN (:post, :page)')->setParameter('post', $post)->setParameter('page', $page)->execute();
        $unchanged = $this->contentState($db, $page);
        $migration = $I->grabService(BulkPublicationSchemaMigration::class);
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $migration->migrate($db);
            $state = $this->contentState($db, $post);
            $I->assertSame(0, (int)$state['published']);
            $I->assertSame($future, (int)$state['scheduled_at']);
            $I->assertNull($state['published_at']);
            $I->assertSame(2, (int)$state['revision']);
            $this->assertQueued($I, $db, ContentId::post($post));
            $I->assertSame($unchanged, $this->contentState($db, $page));
        }
    }

    public function bulkPublishRespectsAFixedFutureDraftDate(\IntegrationTester $I): void
    {
        $db = $I->grabService(DbLayer::class);
        $future = time() + 3600;
        $id = $this->insertScheduledContent($db, ContentType::POST, 'future-bulk', $future);
        $db->update(ContentSchema::TABLE_NAME)->set('scheduled_at', '0')
            ->set('published_at', ':future')->setParameter('future', $future)
            ->where('id = :id')->setParameter('id', $id)->execute();
        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/_admin/index.php?entity=BlogPost&action=list');

        $payload = [
            'entity' => 'BlogPost',
            'bulk_action' => 'publish',
            'csrf_token' => $I->grabAttributeFrom('[data-bulk-list]', 'data-csrf-token'),
            'items' => json_encode([['primary_key' => ['id' => $id], 'csrf_token' => '']], JSON_THROW_ON_ERROR),
        ];
        foreach ([1, 0] as $updated) {
            $I->sendPost('https://localhost/_admin/ajax.php?action=register_bulk_list_action', $payload);
            $I->seeResponseCodeIs(200);
            $I->assertJsonSubResponseEquals($updated, ['updated']);
            $state = $this->contentState($db, $id);
            $I->assertSame(0, (int)$state['published']);
            $I->assertSame($future, (int)$state['scheduled_at']);
            $I->assertNull($state['published_at']);
            $I->assertSame(2, (int)$state['revision']);
        }

        $I->logout();
        $I->amOnPage('/future-bulk');
        $I->seeResponseCodeIs(404);
        $I->amOnPage('/all/');
        $I->dontSee('future-bulk');
        $I->amOnPage('/all/');
        $I->dontSee('future-bulk');

        $scheduler = $I->grabService(ContentPublicationScheduler::class);
        $I->assertSame(0, $scheduler->publishDue($future - 1));
        // Move the deadline to the past without sleeping or changing the system clock.
        $past = time() - 60;
        $db->update(ContentSchema::TABLE_NAME)->set('scheduled_at', ':past')->setParameter('past', $past)
            ->where('id = :id')->setParameter('id', $id)->execute();
        $I->assertSame(1, $scheduler->publishDue());
        $I->amOnPage('/all/');
        $I->see('future-bulk');
        foreach (['/future-bulk', '/archive/' . date('Y/m/d/', $past), '/archive/' . date('Y/m/', $past)] as $path) {
            $I->amOnPage($path);
            $I->seeResponseCodeIs(200);
            $I->see('Scheduled content');
        }
    }

    public function bulkUnpublishCancelsTheScheduleAndIsIdempotent(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $scheduledAt = time() + 3600;
        $I->login('admin', 'admin');
        foreach ([ContentType::POST, ContentType::PAGE] as $type) {
            $postId = $this->insertScheduledContent($dbLayer, $type, 'cancel-scheduled-' . $type->value, $scheduledAt);
            $entity = $type === ContentType::POST ? 'BlogPost' : 'Article';
            $I->amOnPage('https://localhost/_admin/index.php?entity=' . $entity . '&action=list');
            $token = $I->grabAttributeFrom('[data-bulk-list]', 'data-csrf-token');
            $I->assertNotNull($token);
            $payload = [
                'entity' => $entity,
                'bulk_action' => 'unpublish',
                'csrf_token' => $token,
                'items' => json_encode([['primary_key' => ['id' => $postId], 'csrf_token' => '']], JSON_THROW_ON_ERROR),
            ];
            $I->sendPost('https://localhost/_admin/ajax.php?action=register_bulk_list_action', $payload);
            $I->seeResponseCodeIs(200);
            $I->assertJsonSubResponseEquals(1, ['updated']);
            $state = $this->contentState($dbLayer, $postId);
            $I->assertSame(0, (int)$state['published']);
            $I->assertSame(0, (int)$state['scheduled_at']);
            $I->assertSame(2, (int)$state['revision']);
            $I->assertNull($state['published_at']);

            $I->sendPost('https://localhost/_admin/ajax.php?action=register_bulk_list_action', $payload);
            $I->seeResponseCodeIs(200);
            $I->assertJsonSubResponseEquals(0, ['updated']);
            $I->assertSame(2, (int)$this->contentState($dbLayer, $postId)['revision']);
        }

        /** @var ContentPublicationScheduler $scheduler */
        $scheduler = $I->grabService(ContentPublicationScheduler::class);
        $I->assertSame(0, $scheduler->publishDue($scheduledAt + 1));
    }

    public function publishesOnlyDueDraftsAndQueuesLifecycleUpdates(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var ContentPublicationScheduler $scheduler */
        $scheduler = $I->grabService(ContentPublicationScheduler::class);

        $now      = 1_800_000_000;
        $postId   = $this->insertScheduledContent($dbLayer, ContentType::POST, 'scheduled-post', $now - 60);
        $pageId   = $this->insertScheduledContent($dbLayer, ContentType::PAGE, 'scheduled-page', $now);
        $futureId = $this->insertScheduledContent($dbLayer, ContentType::POST, 'future-post', $now + 60);

        $I->assertTrue($scheduler->hasDue($now));
        $I->assertSame(2, $scheduler->publishDue($now));
        $this->assertPublished($I, $dbLayer, $postId, $now - 60);
        $this->assertPublished($I, $dbLayer, $pageId, $now);
        $this->assertDraft($I, $dbLayer, $futureId, $now + 60);
        $this->assertQueued($I, $dbLayer, ContentId::post($postId));
        $this->assertQueued($I, $dbLayer, ContentId::page($pageId));

        $I->assertFalse($scheduler->hasDue($now));
        $I->assertTrue($scheduler->hasDue($now + 60));
        $I->assertSame(0, $scheduler->publishDue($now));

        $data = ['published' => true, 'scheduled_at' => $now + 120];
        $scheduler->prepareForSave($data);
        $I->assertNull($data['scheduled_at']);
    }

    public function queueHandlerContinuesLargePublicationSetsInBoundedBatches(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var \PDO $pdo */
        $pdo = $I->grabService(\PDO::class);
        /** @var ContentPublicationQueueHandler $handler */
        $handler = $I->grabService(ContentPublicationQueueHandler::class);

        $now = time();
        for ($number = 1; $number <= ContentPublicationQueueHandler::BATCH_SIZE + 1; ++$number) {
            $this->insertScheduledContent($dbLayer, ContentType::POST, 'batch-' . $number, $now - 1);
        }

        $publisher = new QueuePublisher($pdo, '');
        $publisher->publish(
            ContentPublicationQueueHandler::JOB_ID,
            ContentPublicationQueueHandler::CODE,
        );
        $consumer = new QueueConsumer(
            $pdo,
            '',
            new NullLogger(),
            new QueueHandlerRegistry($handler),
        );

        $runAt = time();
        $I->assertTrue($consumer->runQueue($runAt, new QueueExecutionBudget(5.0)));
        $I->assertSame(ContentPublicationQueueHandler::BATCH_SIZE, $this->publishedCount($dbLayer));

        $continuation = $this->publicationJob($pdo);
        $I->assertSame(2, (int)$continuation['generation']);
        $I->assertSame(QueuePublisher::PRIORITY_HIGH, (int)$continuation['priority']);

        $pdo->exec("DELETE FROM queue WHERE code = '" . ContentIndexer::QUEUE_CODE . "'");
        $I->assertTrue($consumer->runQueue($runAt + 2, new QueueExecutionBudget(5.0)));
        $I->assertSame(ContentPublicationQueueHandler::BATCH_SIZE + 1, $this->publishedCount($dbLayer));
        $I->assertFalse($this->findPublicationJob($pdo));
    }

    private function insertScheduledContent(
        DbLayer $dbLayer,
        ContentType $contentType,
        string $slug,
        int $scheduledAt,
    ): int {
        $dbLayer->insert(ContentSchema::TABLE_NAME)->values([
            'content_type' => ':content_type',
            'slug_scope'   => "'root'",
            'slug'         => ':slug',
            'title'        => ':title',
            'excerpt'      => "''",
            'body'         => "'<p>Scheduled content</p>'",
            'created_at'   => ':created_at',
            'published_at' => 'NULL',
            'scheduled_at' => ':scheduled_at',
            'updated_at'   => ':updated_at',
            'published'    => '0',
        ])->setValue('id', (string)ContentIdAllocator::allocate($dbLayer))
        ->execute([
            'content_type' => $contentType->value,
            'slug'         => $slug,
            'title'        => $slug,
            'created_at'   => $scheduledAt - 300,
            'scheduled_at' => $scheduledAt,
            'updated_at'   => $scheduledAt - 300,
        ]);

        return (int)$dbLayer->insertId();
    }

    private function assertPublished(\IntegrationTester $I, DbLayer $dbLayer, int $id, int $publishedAt): void
    {
        $row = $this->contentState($dbLayer, $id);
        $I->assertSame(1, (int)$row['published']);
        $I->assertSame($publishedAt, (int)$row['published_at']);
        $I->assertSame(0, (int)$row['scheduled_at']);
        $I->assertSame(2, (int)$row['revision']);
    }

    private function assertDraft(\IntegrationTester $I, DbLayer $dbLayer, int $id, int $scheduledAt): void
    {
        $row = $this->contentState($dbLayer, $id);
        $I->assertSame(0, (int)$row['published']);
        $I->assertNull($row['published_at']);
        $I->assertSame($scheduledAt, (int)$row['scheduled_at']);
        $I->assertSame(1, (int)$row['revision']);
    }

    /** @return array<string, mixed> */
    private function contentState(DbLayer $dbLayer, int $id): array
    {
        $row = $dbLayer
            ->select('published, published_at, scheduled_at, revision')
            ->from(ContentSchema::TABLE_NAME)
            ->where('id = :id')->setParameter('id', $id)
            ->execute()
            ->fetchAssoc()
        ;

        if ($row === false) {
            throw new \RuntimeException('Scheduled content fixture disappeared.');
        }

        return $row;
    }

    private function assertQueued(\IntegrationTester $I, DbLayer $dbLayer, ContentId $contentId): void
    {
        $count = $dbLayer
            ->select('COUNT(*)')
            ->from('queue')
            ->where('id = :id')->setParameter('id', (string)$contentId)
            ->andWhere('code = :code')->setParameter('code', ContentIndexer::QUEUE_CODE)
            ->execute()
            ->result()
        ;

        $I->assertSame(1, (int)$count);
    }

    private function publishedCount(DbLayer $dbLayer): int
    {
        return (int)$dbLayer
            ->select('COUNT(*)')
            ->from(ContentSchema::TABLE_NAME)
            ->where('slug LIKE :prefix')->setParameter('prefix', 'batch-%')
            ->andWhere('published = 1')
            ->execute()
            ->result()
        ;
    }

    /** @return array<string, mixed> */
    private function publicationJob(\PDO $pdo): array
    {
        $job = $this->findPublicationJob($pdo);
        if (!\is_array($job)) {
            throw new \RuntimeException('The scheduled-publication continuation is missing.');
        }

        return $job;
    }

    /** @return array<string, mixed>|false */
    private function findPublicationJob(\PDO $pdo): array|false
    {
        $statement = $pdo->prepare('SELECT * FROM queue WHERE id = :id AND code = :code');
        if ($statement === false) {
            throw new \RuntimeException('Unable to prepare the scheduled-publication queue query.');
        }

        $statement->execute([
            'id'   => ContentPublicationQueueHandler::JOB_ID,
            'code' => ContentPublicationQueueHandler::CODE,
        ]);
        return $statement->fetch(\PDO::FETCH_ASSOC);
    }
}
