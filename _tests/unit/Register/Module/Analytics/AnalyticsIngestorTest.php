<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace unit\Register\Module\Analytics;

use Codeception\Test\Unit;
use Register\Core\Pdo\DbLayerSqlite;
use Register\Core\Pdo\SchemaBuilderInterface;
use Register\Core\Queue\QueueExecutionBudget;
use Register\Module\Analytics\AnalyticsEvent;
use Register\Module\Analytics\FeedRead;
use Register\Module\Analytics\AnalyticsBlogProjector;
use Register\Module\Analytics\AnalyticsIngestor;
use Register\Module\Analytics\AnalyticsMaintenanceTask;
use Register\Module\Analytics\AnalyticsRepository;
use Register\Module\Analytics\AnalyticsReportCache;
use Register\Module\Analytics\AnalyticsSchema;
use Register\Module\Analytics\AnalyticsSpool;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Filesystem\Filesystem;

final class AnalyticsIngestorTest extends Unit
{
    public function testReplayingFeedReadsKeepsDailySubscriberWeightsWithoutCreatingBrowserEvents(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $db = new DbLayerSqlite($pdo);
        $this->createLegacyStorage($db);
        $ingestor = new AnalyticsIngestor($pdo, $db, new AnalyticsRepository($db),
            new AnalyticsReportCache(new NullAdapter()), new AnalyticsBlogProjector($db));
        $reads = [
            new FeedRead('2026-08-30', 'feed:news', str_repeat('a', 64), 38),
            new FeedRead('2026-08-30', 'feed:news', str_repeat('b', 64), 1),
            new FeedRead('2026-08-30', 'feed:news', str_repeat('a', 64), 45),
        ];
        $ingestor->ingest([], $reads);
        $ingestor->ingest([], $reads);
        self::assertSame([['day' => '2026-08-30', 'hits' => 2, 'unique_count' => 39]],
            $db->select('day, hits, unique_count')->from('register_analytics_daily')->execute()->fetchAssocAll());
    }

    public function testMidnightCleanupWaitsForActiveAndSealedFeedReads(): void
    {
        [$db, $ingestor] = $this->storage();
        $directory = sys_get_temp_dir() . '/register_feeds_' . bin2hex(random_bytes(6));
        $spool = new AnalyticsSpool($directory, minimumSegmentAge: 10);
        $task = new AnalyticsMaintenanceTask(new AnalyticsRepository($db), $spool, $ingestor);
        $budget = new QueueExecutionBudget(10);
        $time = (new \DateTimeImmutable('2026-03-26 23:59:59'))->getTimestamp();
        $feed = new FeedRead('2026-03-26', 'feed:news', str_repeat('a', 64), 38);
        try {
            $spool->append([$feed], $time - 120);
            self::assertTrue($task->runIfDue($time - 100, $budget));
            $spool->append([$feed], $time);
            self::assertFalse($task->runIfDue($time + 2, $budget));
            $task->schedule($time + 2, $budget);
            self::assertSame(['2026-03-26'], $db->select('day')->from('register_analytics_visitor')->execute()->fetchColumn());
            self::assertSame(1, $spool->sealDue($time + 12));
            $task->schedule($time + 12, $budget);
            self::assertTrue($task->runIfDue($time + 12, $budget));
            self::assertSame(['hits' => 1, 'unique_count' => 38],
                $db->select('hits, unique_count')->from('register_analytics_daily')->execute()->fetchAssoc());
            $task->schedule($time + 13, $budget);
            self::assertSame([], $db->select('day')->from('register_analytics_visitor')->execute()->fetchColumn());
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    public function testEngagementReceivedBeforeItsViewIsProjectedExactlyOnce(): void
    {
        [$db, $ingestor] = $this->storage();
        $time = 1_788_100_000;
        $view = $this->pageView(str_repeat('1', 32), str_repeat('a', 64), str_repeat('b', 64), '/first', $time);
        $activity = $this->derivedEvent($view, str_repeat('2', 32), AnalyticsEvent::TYPE_ENGAGEMENT,
            $time + 12, engagementSeconds: 12, scrollDepth: 80);

        self::assertSame(1, $ingestor->ingest([$activity]));
        self::assertSame(1, $ingestor->ingest([$view]));
        self::assertSame(0, $ingestor->ingest([$view, $activity]));
        foreach ([AnalyticsSchema::SESSION_TABLE, AnalyticsSchema::PAGE_VIEW_TABLE] as $table) {
            self::assertSame(['engaged_seconds' => 12, 'max_scroll_depth' => 80, 'last_seen_at' => $time + 12],
                $db->select('engaged_seconds, max_scroll_depth, last_seen_at')->from($table)->execute()->fetchAssoc());
        }

        self::assertSame(['sessions' => 1, 'bounces' => 0, 'engaged_seconds' => 12],
            $db->select('sessions, bounces, engaged_seconds')->from(AnalyticsSchema::DAY_ROLLUP_TABLE)
                ->where("dimension = 'global'")->execute()->fetchAssoc());
    }

    public function testDelayedNavigationMatchesChronologicalSessionAndRollups(): void
    {
        $time = (new \DateTimeImmutable('2026-03-26 23:59:50'))->getTimestamp();
        $first = $this->pageView(str_repeat('1', 32), str_repeat('a', 64), str_repeat('b', 64), '/first', $time);
        $second = AnalyticsEvent::fromArray([
            ...$this->pageView(str_repeat('2', 32), $first->sessionKey, str_repeat('c', 64), '/second', $time + 20)->toArray(),
            'source_key' => str_repeat('8', 64),
        ]);
        $activity = $this->derivedEvent($first, str_repeat('3', 32), AnalyticsEvent::TYPE_ENGAGEMENT,
            $time + 30, engagementSeconds: 32, scrollDepth: 95);
        $third = $this->pageView(str_repeat('4', 32), $first->sessionKey, str_repeat('d', 64), '/third', $time + 25);
        [$ordered, $normal] = $this->storage();
        [$reversed, $late] = $this->storage();
        $normal->ingest([$first, $second, $third, $activity]);
        $late->ingest([$second]);
        $late->ingest([$activity]);
        self::assertSame(0, $reversed->select('engaged_seconds')->from(AnalyticsSchema::SESSION_TABLE)->execute()->result());
        $late->ingest([$first]);
        self::assertSame($second->pageKey, $reversed->select('last_page_key')->from(AnalyticsSchema::SESSION_TABLE)->execute()->result());
        $late->ingest([$third]);
        self::assertSame(0, $late->ingest([$activity, $first]));

        self::assertSame($ordered->select('*')->from(AnalyticsSchema::SESSION_TABLE)->execute()->fetchAssoc(),
            $reversed->select('*')->from(AnalyticsSchema::SESSION_TABLE)->execute()->fetchAssoc());
        foreach ([AnalyticsSchema::DAY_ROLLUP_TABLE, AnalyticsSchema::HOUR_ROLLUP_TABLE] as $table) {
            self::assertSame(
                $ordered->select('*')->from($table)->orderBy('bucket', 'dimension', 'dimension_key')->execute()->fetchAssocAll(),
                $reversed->select('*')->from($table)->orderBy('bucket', 'dimension', 'dimension_key')->execute()->fetchAssocAll(),
            );
        }
    }

    public function testPageAndSourceKeepBothEndsOfTheBatchAndLatestMetadata(): void
    {
        [$db, $ingestor] = $this->storage();
        $time = 1_788_100_000;
        $view = $this->pageView(str_repeat('1', 32), str_repeat('a', 64), str_repeat('b', 64), '/article', $time);
        $latest = AnalyticsEvent::fromArray([
            ...$this->pageView(str_repeat('2', 32), $view->sessionKey, $view->pageKey, $view->path, $time + 9)->toArray(),
            'title' => 'Updated title',
            'properties_json' => '{"word_count":123}',
        ]);
        $ingestor->ingest([$latest, $view]);
        $earlier = $this->pageView(str_repeat('3', 32), $view->sessionKey, $view->pageKey, $view->path, $time - 15);
        foreach ([$time, $time - 15] as $first) {
            if ($first < $time) {
                $ingestor->ingest([$earlier]);
            }

            foreach ([AnalyticsSchema::PAGE_TABLE, AnalyticsSchema::SOURCE_TABLE, AnalyticsSchema::PAGE_METADATA_TABLE] as $table) {
                self::assertSame(['first_seen_at' => $first, 'last_seen_at' => $time + 9],
                    $db->select('first_seen_at, last_seen_at')->from($table)->execute()->fetchAssoc());
            }

            self::assertSame('Updated title', $db->select('title')->from(AnalyticsSchema::PAGE_TABLE)->execute()->result());
            self::assertSame(123, $db->select('word_count')->from(AnalyticsSchema::PAGE_METADATA_TABLE)->execute()->result());
        }
    }

    /** @return array{DbLayerSqlite, AnalyticsIngestor} */
    private function storage(): array
    {
        $pdo = new \PDO('sqlite::memory:');
        $db = new DbLayerSqlite($pdo);
        $this->createLegacyStorage($db);
        AnalyticsSchema::createEventStorage($db);
        return [$db, new AnalyticsIngestor($pdo, $db, new AnalyticsRepository($db),
            new AnalyticsReportCache(new NullAdapter()), new AnalyticsBlogProjector($db))];
    }

    public function testBuildsIdempotentSessionsAndRollupsInOneBatch(): void
    {
        $pdo     = new \PDO('sqlite::memory:');
        $dbLayer = new DbLayerSqlite($pdo);
        $this->createLegacyStorage($dbLayer);
        AnalyticsSchema::createEventStorage($dbLayer);
        $ingestor = new AnalyticsIngestor(
            $pdo,
            $dbLayer,
            new AnalyticsRepository($dbLayer),
            new AnalyticsReportCache(new NullAdapter()),
            new AnalyticsBlogProjector($dbLayer),
        );
        $time     = (new \DateTimeImmutable('2026-08-30T12:15:00+00:00'))->getTimestamp();
        $first    = $this->pageView(str_repeat('1', 32), str_repeat('a', 64), str_repeat('b', 64), '/first', $time);
        $second   = $this->pageView(str_repeat('2', 32), str_repeat('a', 64), str_repeat('c', 64), '/second', $time + 60);

        self::assertSame(2, $ingestor->ingest([$second, $first]));
        self::assertSame(0, $ingestor->ingest([$first, $second]));

        $global = $dbLayer->select('views, sessions, unique_count, bounces, engaged_seconds')
            ->from(AnalyticsSchema::DAY_ROLLUP_TABLE)
            ->where('bucket = :bucket')->setParameter('bucket', '2026-08-30')
            ->andWhere('dimension = :dimension')->setParameter('dimension', AnalyticsIngestor::DIMENSION_GLOBAL)
            ->andWhere('dimension_key = :dimension_key')->setParameter('dimension_key', AnalyticsIngestor::GLOBAL_KEY)
            ->execute()
            ->fetchAssoc();
        self::assertSame([
            'views'           => 2,
            'sessions'        => 1,
            'unique_count'    => 1,
            'bounces'         => 0,
            'engaged_seconds' => 0,
        ], $global);

        $session = $dbLayer->select('pageviews, bounced, landing_page_key, last_page_key')
            ->from(AnalyticsSchema::SESSION_TABLE)
            ->execute()
            ->fetchAssoc();
        self::assertNotFalse($session);
        self::assertSame(2, (int)$session['pageviews']);
        self::assertSame(0, (int)$session['bounced']);
        self::assertSame($first->pageKey, $session['landing_page_key']);
        self::assertSame($second->pageKey, $session['last_page_key']);

        $legacy = $dbLayer->select('hits, unique_count')
            ->from('register_analytics_daily')
            ->execute()
            ->fetchAssoc();
        self::assertSame(['hits' => 2, 'unique_count' => 1], $legacy);
        self::assertSame(2, (int)$dbLayer->select('COUNT(*)')->from(AnalyticsSchema::EVENT_TABLE)->execute()->result());
    }

    public function testSameSecondActivityIsAppliedAfterItsViewRegardlessOfEventId(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $dbLayer = new DbLayerSqlite($pdo);
        $this->createLegacyStorage($dbLayer);
        AnalyticsSchema::createEventStorage($dbLayer);
        $ingestor = new AnalyticsIngestor(
            $pdo,
            $dbLayer,
            new AnalyticsRepository($dbLayer),
            new AnalyticsReportCache(new NullAdapter()),
            new AnalyticsBlogProjector($dbLayer),
        );
        $time = 1_788_100_000;
        $view = $this->pageView(str_repeat('e', 32), str_repeat('a', 64), str_repeat('b', 64), '/short', $time);
        $scroll = $this->derivedEvent($view, str_repeat('1', 32), AnalyticsEvent::TYPE_ENGAGEMENT, $time, scrollDepth: 75);

        self::assertSame(2, $ingestor->ingest([$scroll, $view]));
        self::assertSame(0, $ingestor->ingest([$scroll, $view]));
        foreach ([AnalyticsSchema::PAGE_VIEW_TABLE, AnalyticsSchema::SESSION_TABLE] as $table) {
            self::assertSame(75, (int)$dbLayer->select('max_scroll_depth')->from($table)->execute()->result());
        }
    }

    public function testEngagementTurnsASinglePageSessionIntoANonBounce(): void
    {
        $pdo     = new \PDO('sqlite::memory:');
        $dbLayer = new DbLayerSqlite($pdo);
        $this->createLegacyStorage($dbLayer);
        AnalyticsSchema::createEventStorage($dbLayer);
        $ingestor = new AnalyticsIngestor(
            $pdo,
            $dbLayer,
            new AnalyticsRepository($dbLayer),
            new AnalyticsReportCache(new NullAdapter()),
            new AnalyticsBlogProjector($dbLayer),
        );
        $time     = (new \DateTimeImmutable('2026-08-30T12:15:00+00:00'))->getTimestamp();
        $view     = $this->pageView(str_repeat('3', 32), str_repeat('d', 64), str_repeat('e', 64), '/engaged', $time);
        $engaged  = new AnalyticsEvent(
            str_repeat('4', 32),
            AnalyticsEvent::TYPE_ENGAGEMENT,
            $time + 15,
            $time + 15,
            $view->visitorKey,
            $view->sessionKey,
            $view->pageViewId,
            $view->pageKey,
            $view->path,
            $view->title,
            $view->sourceKey,
            $view->sourceKind,
            '',
            '',
            '',
            '',
            '',
            12,
            75,
            '{}',
        );

        self::assertSame(1, $ingestor->ingest([$view]));
        self::assertSame(1, $ingestor->ingest([$engaged]));

        $session = $dbLayer->select('engaged_seconds, max_scroll_depth, bounced')
            ->from(AnalyticsSchema::SESSION_TABLE)
            ->execute()
            ->fetchAssoc();
        self::assertSame([
            'engaged_seconds'  => 12,
            'max_scroll_depth' => 75,
            'bounced'          => 0,
        ], $session);

        $global = $dbLayer->select('views, sessions, unique_count, bounces, engaged_seconds')
            ->from(AnalyticsSchema::DAY_ROLLUP_TABLE)
            ->where('dimension = :dimension')->setParameter('dimension', AnalyticsIngestor::DIMENSION_GLOBAL)
            ->execute()
            ->fetchAssoc();
        self::assertSame([
            'views'           => 1,
            'sessions'        => 1,
            'unique_count'    => 1,
            'bounces'         => 0,
            'engaged_seconds' => 12,
        ], $global);
    }

    public function testProjectsBlogDimensionsGoalsReadingDepthAndPerformance(): void
    {
        $pdo     = new \PDO('sqlite::memory:');
        $dbLayer = new DbLayerSqlite($pdo);
        $this->createLegacyStorage($dbLayer);
        AnalyticsSchema::createEventStorage($dbLayer);
        $ingestor = new AnalyticsIngestor(
            $pdo,
            $dbLayer,
            new AnalyticsRepository($dbLayer),
            new AnalyticsReportCache(new NullAdapter()),
            new AnalyticsBlogProjector($dbLayer),
        );
        $time = (new \DateTimeImmutable('2026-08-30T12:15:00+00:00'))->getTimestamp();
        $properties = json_encode([
            'content_type' => 'post',
            'author'       => 'Alice',
            'section'      => 'PHP',
            'device'       => 'mobile',
            'browser'      => 'Chrome',
            'os'           => 'Android',
            'screen'       => 'small',
            'language'     => 'ru-RU',
            'published_at' => $time - 86400,
            'word_count'   => 1200,
        ], JSON_THROW_ON_ERROR);
        $view = $this->pageView(
            str_repeat('5', 32),
            str_repeat('d', 64),
            str_repeat('e', 64),
            '/post',
            $time,
            $properties,
        );
        $engaged = $this->derivedEvent(
            $view,
            str_repeat('6', 32),
            AnalyticsEvent::TYPE_ENGAGEMENT,
            $time + 31,
            engagementSeconds: 31,
            scrollDepth: 80,
            propertiesJson: $properties,
        );
        $finished = $this->derivedEvent(
            $view,
            str_repeat('7', 32),
            AnalyticsEvent::TYPE_ENGAGEMENT,
            $time + 40,
            scrollDepth: 100,
            propertiesJson: $properties,
        );
        $vitals = $this->derivedEvent(
            $view,
            str_repeat('8', 32),
            AnalyticsEvent::TYPE_CUSTOM,
            $time + 41,
            name: AnalyticsBlogProjector::EVENT_WEB_VITALS,
            propertiesJson: '{"lcp_ms":2100,"cls_milli":80,"inp_ms":180}',
        );
        $comment = $this->derivedEvent(
            $view,
            str_repeat('9', 32),
            AnalyticsEvent::TYPE_CUSTOM,
            $time + 42,
            name: 'comment.submit',
        );

        self::assertSame(5, $ingestor->ingest([$comment, $finished, $view, $vitals, $engaged]));

        $duplicate = $this->pageView(
            str_repeat('a', 32),
            $view->sessionKey,
            $view->pageKey,
            $view->path,
            $time + 1,
            $properties,
            $view->pageViewId,
        );
        self::assertSame(0, $ingestor->ingest([$duplicate]));
        self::assertSame(5, (int)$dbLayer->select('COUNT(*)')->from(AnalyticsSchema::EVENT_TABLE)->execute()->result());

        $pageView = $dbLayer->select('engaged_seconds, max_scroll_depth, engaged_30, read_75, read_100')
            ->from(AnalyticsSchema::PAGE_VIEW_TABLE)
            ->execute()
            ->fetchAssoc();
        self::assertSame([
            'engaged_seconds'  => 31,
            'max_scroll_depth' => 100,
            'engaged_30'       => 1,
            'read_75'          => 1,
            'read_100'         => 1,
        ], $pageView);

        $labels = $dbLayer->select('kind, label')
            ->from(AnalyticsSchema::DIMENSION_TABLE)
            ->orderBy('kind')
            ->execute()
            ->fetchAssocAll();
        self::assertCount(8, $labels);
        self::assertContains(['kind' => 'author', 'label' => 'Alice'], $labels);
        self::assertContains(['kind' => 'device', 'label' => 'mobile'], $labels);
        self::assertContains(['kind' => 'section', 'label' => 'PHP'], $labels);

        $goals = $dbLayer->query(
            'SELECT g.name, d.events FROM register_analytics_goal_day d '
            . 'INNER JOIN register_analytics_goal g ON g.goal_key = d.goal_key '
            . 'WHERE d.page_key = :page_key ORDER BY g.name',
            ['page_key' => AnalyticsIngestor::GLOBAL_KEY],
        )->fetchAssocAll();
        self::assertSame([
            ['name' => 'comment.submit', 'events' => 1],
            ['name' => AnalyticsBlogProjector::GOAL_ENGAGED_30, 'events' => 1],
            ['name' => AnalyticsBlogProjector::GOAL_READ_100, 'events' => 1],
            ['name' => AnalyticsBlogProjector::GOAL_READ_75, 'events' => 1],
        ], $goals);

        $performance = $dbLayer->select('sample_count, lcp_count, lcp_good, cls_count, cls_good, inp_count, inp_good')
            ->from(AnalyticsSchema::PERFORMANCE_DAY_TABLE)
            ->where('page_key = :page_key')->setParameter('page_key', AnalyticsIngestor::GLOBAL_KEY)
            ->execute()
            ->fetchAssoc();
        self::assertSame([
            'sample_count' => 1,
            'lcp_count'    => 1,
            'lcp_good'     => 1,
            'cls_count'    => 1,
            'cls_good'     => 1,
            'inp_count'    => 1,
            'inp_good'     => 1,
        ], $performance);

        $distribution = $dbLayer->select('metric', 'value', 'sample_count')
            ->from(AnalyticsSchema::PERFORMANCE_VALUE_TABLE)
            ->where('page_key = :page_key')->setParameter('page_key', AnalyticsIngestor::GLOBAL_KEY)
            ->orderBy('metric')
            ->execute()
            ->fetchAssocAll();
        self::assertSame([
            ['metric' => 'cls', 'value' => 80, 'sample_count' => 1],
            ['metric' => 'inp', 'value' => 180, 'sample_count' => 1],
            ['metric' => 'lcp', 'value' => 2100, 'sample_count' => 1],
        ], $distribution);
    }

    private function createLegacyStorage(DbLayerSqlite $dbLayer): void
    {
        $dbLayer->createTable('register_analytics_daily', static function (SchemaBuilderInterface $table): void {
            $table
                ->addString('day', 10)
                ->addString('channel', 64)
                ->addInteger('hits', true)
                ->addInteger('unique_count', true)
                ->setPrimaryKey(['day', 'channel']);
        });
        $dbLayer->createTable('register_analytics_visitor', static function (SchemaBuilderInterface $table): void {
            $table
                ->addString('day', 10)
                ->addString('channel', 64)
                ->addString('fingerprint', 64)
                ->setPrimaryKey(['day', 'channel', 'fingerprint']);
        });
    }

    private function pageView(
        string $id,
        string $sessionKey,
        string $pageKey,
        string $path,
        int $time,
        string $propertiesJson = '{}',
        ?string $pageViewId = null,
    ): AnalyticsEvent {
        return new AnalyticsEvent(
            $id,
            AnalyticsEvent::TYPE_PAGE_VIEW,
            $time,
            $time,
            str_repeat('f', 64),
            $sessionKey,
            $pageViewId ?? substr($id . $id, 0, 32),
            $pageKey,
            $path,
            ucfirst(ltrim($path, '/')),
            str_repeat('9', 64),
            'direct',
            '',
            '',
            '',
            '',
            '',
            0,
            0,
            $propertiesJson,
        );
    }

    private function derivedEvent(
        AnalyticsEvent $view,
        string $id,
        string $type,
        int $time,
        string $name = '',
        int $engagementSeconds = 0,
        int $scrollDepth = 0,
        string $propertiesJson = '{}',
    ): AnalyticsEvent {
        return new AnalyticsEvent(
            $id,
            $type,
            $time,
            $time,
            $view->visitorKey,
            $view->sessionKey,
            $view->pageViewId,
            $view->pageKey,
            $view->path,
            $view->title,
            $view->sourceKey,
            $view->sourceKind,
            $view->referrerHost,
            $view->utmSource,
            $view->utmMedium,
            $view->utmCampaign,
            $name,
            $engagementSeconds,
            $scrollDepth,
            $propertiesJson,
        );
    }
}
