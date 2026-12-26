<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace integration;

use Register\Content\ContentIdAllocator;
use Register\Comment\CommentRepository;
use Register\Content\ContentId;
use Register\Content\ContentChangeDispatcher;
use Register\Content\ContentSchema;
use Register\Content\ContentType;
use Register\Module\Blog\Model\BlogPlaceholderProvider;
use Register\Core\Pdo\DbLayer;
use Register\Core\Pdo\PDO;
use Register\Core\Config\DynamicConfigProvider;
use Register\Core\Queue\ShutdownWorkCoordinator;
use Register\Core\Queue\QueueExecutionBudget;
use Register\Module\Analytics\AnalyticsMaintenanceTask;
use Register\Module\Analytics\AnalyticsSpool;
use Symfony\Component\Filesystem\Filesystem;
use Register\Schema\SchemaManager;
use Symfony\Component\HttpFoundation\Request;

final class BlogPageResponseCacheCest
{
    public function guestReturnQueryCannotBecomeAnotherReadersLoginTarget(\IntegrationTester $I): void
    {
        $this->insertPost($I->grabService(DbLayer::class), 'Return target', 'return-target');
        $headers = ['User-Agent' => 'Mozilla/5.0 integration browser'];
        foreach (['/return-target?return=%2Fprivate-marker%3Fid%3D9' => 'miss', '/return-target' => 'hit'] as $url => $status) {
            $I->sendRequestWithHeaders($url, $headers);
            $I->seeHttpHeader('X-Register-Page-Cache', $status);
            $I->assertStringNotContainsString('private-marker', $I->grabResponse());
            $I->seeElement('#public-auth-dialog input[name="return_path"][value="/return-target"]');
            $I->seeElement('[data-public-auth-open][href="/auth?return=%2Freturn-target"]');
        }

        $I->amOnPage('/auth?return=%2Fintended-target');
        $I->seeElement('input[name="return_path"][value="/intended-target"]');
    }

    public function archivesUseRealLocalCalendarDays(\IntegrationTester $I): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        try {
            $db = $I->grabService(DbLayer::class);
            foreach ([
                'spring-day' => '2024-03-31 12:00',
                'spring-next' => '2024-04-01 00:30',
                'autumn-night' => '2024-10-27 23:30',
                'leap-day' => '2024-02-29 12:00',
                'march-first' => '2023-03-01 12:00',
            ] as $slug => $date) {
                $id = $this->insertPost($db, 'Entry ' . $slug, $slug);
                $db->update(ContentSchema::TABLE_NAME)->set('published_at', ':stamp')->setParameter('stamp', strtotime($date))
                    ->where('id = :id')->setParameter('id', $id)->execute();
            }

            $I->amOnPage('/archive/2024/03/31/');
            $I->seeResponseCodeIs(200);
            $I->see('Entry spring-day');
            $I->dontSee('Entry spring-next');
            $I->see('31', 'title');
            $I->amOnPage('/archive/2024/04/01/');
            $I->see('Entry spring-next');
            $I->amOnPage('/archive/2024/10/27/');
            $I->see('Entry autumn-night');
            $I->amOnPage('/archive/2024/10/28/');
            $I->dontSee('Entry autumn-night');
            $I->amOnPage('/archive/2024/02/29/');
            $I->see('Entry leap-day');
            $I->amOnPage('/archive/2023/02/29/');
            $I->seeResponseCodeIs(404);
            $I->dontSee('Entry march-first');
            $calendar = $I->grabService(\Register\Module\Blog\CalendarBuilder::class);
            $I->assertStringContainsString('autumn-night">27</a>', $calendar->calendar(2024, 10));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function futurePostFlagsCannotExposeTitlesOrBodiesInPublicCollections(\IntegrationTester $I): void
    {
        $db = $I->grabService(DbLayer::class);
        $id = $this->insertPost($db, 'Unreleased post', 'unreleased');
        $future = time() + 86400;
        $db->update(ContentSchema::TABLE_NAME)->set('published_at', ':stamp')->setParameter('stamp', $future)
            ->set('featured', '1')->where('id = :id')->setParameter('id', $id)->execute();
        $tags = $I->grabService(\Register\Content\TagRepository::class);
        $tagIds = $tags->findOrCreateIdsByNames(['upcoming']);
        $tags->replace(ContentId::post($id), $tagIds);
        $I->assertSame([], $tags->findPublishedContentIds($tagIds[0], ContentType::POST));
        foreach (['/unreleased', '/archive/' . date('Y/m/d/', $future), '/archive/' . date('Y/m/', $future),
            '/archive/' . date('Y/', $future), '/tags/upcoming/', '/favorite/', '/all/', '/rss/', '/feed.json'] as $path) {
            $I->amOnPage($path);
            $I->assertStringNotContainsString('Unreleased post', $I->grabResponse());
            $I->assertStringNotContainsString('/all/unreleased', $I->grabResponse());
        }
    }

    public function cachesPublicArchivesFavoritesAndFeedsAndRefreshesThemAfterAnEdit(\IntegrationTester $I): void
    {
        /** @var DbLayer $db */
        $db = $I->grabService(DbLayer::class);
        $id = $this->insertPost($db, 'Public collection before edit', 'collection-entry');
        $db->update(ContentSchema::TABLE_NAME)->set('featured', '1')->where('id = :id')->setParameter('id', $id)->execute();
        $paths = ['/archive/2023/11/', '/archive/2023/11/14/', '/favorite/', '/rss/', '/feed.json'];
        foreach ($paths as $path) {
            $I->sendRequestWithHeaders($path, ['User-Agent' => 'SyntheticTestBot/1.0']);
            $I->seeResponseCodeIs(200);
            $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
            $I->assertStringContainsString('Public collection before edit', $I->grabResponse());
            $I->sendRequestWithHeaders($path, ['User-Agent' => 'SyntheticTestBot/1.0']);
            $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
            /** @var PDO $pdo */
            $pdo = $I->grabService(\PDO::class);
            $I->assertSame([], $pdo->getQueryLog());
        }

        $db->update(ContentSchema::TABLE_NAME)->set('title', ':title')->setParameter('title', 'Public collection after edit')
            ->where('id = :id')->setParameter('id', $id)->execute();
        /** @var ContentChangeDispatcher $changes */
        $changes = $I->grabService(ContentChangeDispatcher::class);
        $changes->dispatch(ContentId::post($id));
        foreach ($paths as $path) {
            $I->sendRequestWithHeaders($path, ['User-Agent' => 'SyntheticTestBot/1.0']);
            $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
            $I->assertStringContainsString('Public collection after edit', $I->grabResponse());
            $I->assertStringNotContainsString('Public collection before edit', $I->grabResponse());
        }
    }

    public function cachesYearCalendarsWithoutRepeatingDatabaseQueries(\IntegrationTester $I): void
    {
        /** @var DbLayer $db */
        $db = $I->grabService(DbLayer::class);
        $this->insertPost($db, 'Calendar article', 'calendar-article');
        $I->sendRequestWithHeaders('/archive/2023/', ['User-Agent' => 'SyntheticTestBot/1.0']);
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
        $I->sendRequestWithHeaders('/archive/2023/', ['User-Agent' => 'SyntheticTestBot/1.0']);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        /** @var PDO $pdo */
        $pdo = $I->grabService(\PDO::class);
        $I->assertSame([], $pdo->getQueryLog());
        $I->assertStringContainsString('/all/calendar-article', $I->grabResponse());
    }

    public function keepsTagPagesAndFeedsSeparateAndIgnoresNeitherPaginationNorPrivateRequests(\IntegrationTester $I): void
    {
        $I->setConfigValue('REGISTER_MAX_ITEMS', '1');
        /** @var DbLayer $db */
        $db = $I->grabService(DbLayer::class);
        /** @var \Register\Content\TagRepository $tags */
        $tags = $I->grabService(\Register\Content\TagRepository::class);
        $tagIds = $tags->findOrCreateIdsByNames(['cache-topic']);
        foreach ([1, 2] as $number) {
            $id = $this->insertPost($db, 'Tagged entry ' . $number, 'tagged-entry-' . $number);
            $db->update(ContentSchema::TABLE_NAME)->set('published_at', (string)(1_700_000_001 + $number))
                ->where('id = :id')->setParameter('id', $id)->execute();
            $tags->replace(ContentId::post($id), $tagIds);
        }

        $headers = ['User-Agent' => 'SyntheticTestBot/1.0'];
        foreach (['/tags/cache-topic/' => 'Tagged entry 2', '/tags/cache-topic/?p=2' => 'Tagged entry 1',
            '/tags/cache-topic/rss' => 'Tagged entry', '/tags/cache-topic/feed.json' => 'Tagged entry'] as $path => $title) {
            $I->sendRequestWithHeaders($path, $headers);
            $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
            $I->sendRequestWithHeaders($path, $headers);
            $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
            $I->assertStringContainsString($title, $I->grabResponse());
            /** @var PDO $pdo */
            $pdo = $I->grabService(\PDO::class);
            $I->assertSame([], $pdo->getQueryLog());
        }

        $I->sendRequestWithHeaders('/tags/cache-topic/?p=2&other=1', $headers);
        $I->assertNull($I->grabHttpHeader('X-Register-Page-Cache'));
        $I->sendRequestWithHeaders('/rss/', $headers + ['Authorization' => 'Bearer private']);
        $I->assertNull($I->grabHttpHeader('X-Register-Page-Cache'));
    }

    public function cachesTheFullFeedBehindConditionalRequests(\IntegrationTester $I): void
    {
        /** @var DbLayer $db */
        $db = $I->grabService(DbLayer::class);
        $this->insertPost($db, 'Conditional feed entry', 'conditional-entry');
        foreach (['/rss/', '/feed.json'] as $path) {
            $I->sendRequestWithHeaders($path, ['If-None-Match' => '*']);
            $I->seeResponseCodeIs(304);
            $I->sendRequestWithHeaders($path, ['User-Agent' => 'Mozilla/5.0 test reader']);
            $I->seeResponseCodeIs(200);
            $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
            $I->assertStringContainsString('Conditional feed entry', $I->grabResponse());
            $etag = (string)$I->grabHttpHeader('ETag');
            $I->sendRequestWithHeaders($path, ['If-None-Match' => $etag]);
            $I->seeResponseCodeIs(304);
            $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
            $I->assertSame('', $I->grabResponse());
        }
    }

    public function cachedFeedsStillCountDifferentReadersOncePerDay(\IntegrationTester $I): void
    {
        /** @var AnalyticsSpool $spool */
        $spool = $I->grabService(AnalyticsSpool::class);
        (new Filesystem())->remove($spool->directory());
        /** @var DbLayer $db */
        $db = $I->grabService(DbLayer::class);
        $this->insertPost($db, 'Feed readership fixture', 'feed-readership');
        foreach (['First feed reader', 'First feed reader', 'Second feed reader'] as $reader) {
            $I->sendRequestWithHeaders('/rss/', ['User-Agent' => $reader]);
            $I->seeResponseCodeIs(200);
        }

        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->assertFalse($db->select('hits')->from('register_analytics_daily')
            ->where("channel = 'feed:blog'")->execute()->fetchAssoc());
        /** @var AnalyticsMaintenanceTask $maintenance */
        $maintenance = $I->grabService(AnalyticsMaintenanceTask::class);
        $I->assertTrue($maintenance->runIfDue(time() + 60, new QueueExecutionBudget(2.0)));
        $row = $db->select('hits, unique_count')->from('register_analytics_daily')
            ->where("channel = 'feed:blog'")->execute()->fetchAssoc();
        $I->assertNotFalse($row);
        $I->assertSame(2, (int)$row['hits']);
        $I->assertSame(2, (int)$row['unique_count']);
    }

    public function aWarmRequestBootstrapsAndServesContentWithoutOpeningADatabaseConnection(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertPost($dbLayer, 'Disconnected cached post', 'disconnected-cached-post');
        $headers = ['User-Agent' => 'SyntheticTestBot/1.0'];
        $I->sendRequestWithHeaders('/disconnected-cached-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');

        $application = $I->createApplication();
        $pdo = new PDO('sqlite:/nonexistent-register-test-directory/database.sqlite', lazy: true);
        $application->container->decorate(\PDO::class, static fn(): PDO => $pdo);
        /** @var SchemaManager $schema */
        $schema = $application->container->get(SchemaManager::class);
        $I->assertFalse($schema->ensureCurrent($application->container->get(DynamicConfigProvider::class)));
        $application->container->get(ShutdownWorkCoordinator::class);

        $request = Request::create('/disconnected-cached-post');
        $request->headers->set('User-Agent', 'SyntheticTestBot/1.0');

        $response = $application->handle($request);
        $I->assertSame(200, $response->getStatusCode());
        $I->assertSame('hit', $response->headers->get('X-Register-Page-Cache'));
        $I->assertStringContainsString('Disconnected cached post', (string)$response->getContent());
        $I->assertFalse($pdo->isConnected());
        $I->assertSame([], $pdo->getQueryLog());

        $response = $application->handle(Request::create('/disconnected-cached-post?reply_to=42'));
        $I->assertSame(404, $response->getStatusCode());
        $I->assertFalse($pdo->isConnected());
    }

    public function servesTheAnonymousFirstPageHitWithoutDatabaseQueries(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertPost($dbLayer, 'Cached first page', 'cached-first-page');

        $I->amOnPage('/');
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
        $I->see('Cached first page');

        $I->amOnPage('/?utm_source=integration-test');
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->see('Cached first page');

        /** @var PDO $pdo */
        $pdo = $I->grabService(\PDO::class);
        $I->assertSame([], $pdo->getQueryLog());
    }

    public function servesTheAnonymousAllPostsHitWithoutDatabaseQueries(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertPost($dbLayer, 'Cached archive', 'cached-archive');

        $I->amOnPage('/all/');
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
        $I->see('Cached archive');

        $I->amOnPage('/all/?unused=1');
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->see('Cached archive');

        /** @var PDO $pdo */
        $pdo = $I->grabService(\PDO::class);
        $I->assertSame([], $pdo->getQueryLog());
    }

    public function servesRepeatedCrawlerContentWithoutDatabaseQueries(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertPost($dbLayer, 'Cached crawler post', 'cached-crawler-post');

        $headers = ['User-Agent' => 'Mozilla/5.0 (compatible; YandexBot/3.0)'];
        $I->sendRequestWithHeaders('/cached-crawler-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
        $I->see('Cached crawler post');
        $I->dontSeeElement('#add-comment');
        $I->dontSeeElement('meta[name="register-analytics"]');
        $I->dontSeeElement('meta[name="register-visitor"]');
        $I->dontSeeElement('meta[name="register-live-updates"]');
        foreach (['analytics/collector.js', 'visitor/identity.js', 'reactions/reactions.js', 'live-updates.js'] as $script) {
            $I->assertStringNotContainsString($script, $I->grabResponse());
        }

        $I->assertStringContainsString('reactions/reactions.css', $I->grabResponse());

        $I->sendRequestWithHeaders('/cached-crawler-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->see('Cached crawler post');

        $I->sendRequestWithHeaders('/cached-crawler-post', [
            'User-Agent' => 'Mozilla/5.0 integration browser',
            'Purpose' => 'prefetch',
        ]);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->dontSeeElement('meta[name="register-visitor"]');
        $I->assertStringNotContainsString('live-updates.js', $I->grabResponse());

        /** @var PDO $pdo */
        $pdo = $I->grabService(\PDO::class);
        $I->assertSame([], $pdo->getQueryLog());

        $I->sendRequestWithHeaders('/cached-crawler-post', ['User-Agent' => 'Mozilla/5.0 integration browser']);
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
        $I->seeElement('#add-comment');
        $I->seeElement('meta[name="register-analytics"]');
        $I->seeElement('meta[name="register-visitor"]');
        $I->seeElement('meta[name="register-live-updates"]');
        foreach (['analytics/collector.js', 'visitor/identity.js', 'reactions/reactions.js', 'live-updates.js'] as $script) {
            $I->assertStringContainsString($script, $I->grabResponse());
        }
    }

    public function servesRepeatedBrowserPrefetchWithoutDatabaseQueries(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertPost($dbLayer, 'Cached prefetched post', 'cached-prefetched-post');

        $headers = [
            'User-Agent' => 'Mozilla/5.0 integration browser',
            'Purpose' => 'prefetch',
        ];
        $I->sendRequestWithHeaders('/cached-prefetched-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
        $I->see('Cached prefetched post');
        $I->dontSeeElement('#add-comment');
        $I->dontSeeElement('meta[name="register-analytics"]');
        $I->dontSeeElement('meta[name="register-visitor"]');
        $I->dontSeeElement('meta[name="register-live-updates"]');
        foreach (['analytics/collector.js', 'visitor/identity.js', 'reactions/reactions.js', 'live-updates.js'] as $script) {
            $I->assertStringNotContainsString($script, $I->grabResponse());
        }

        $I->sendRequestWithHeaders('/cached-prefetched-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');

        /** @var PDO $pdo */
        $pdo = $I->grabService(\PDO::class);
        $I->assertSame([], $pdo->getQueryLog());
    }

    public function hydratesAFreshFormAfterReusingTheBrowserContentShell(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertPost($dbLayer, 'Cached browser post', 'cached-browser-post');

        $headers = ['User-Agent' => 'Mozilla/5.0 integration browser'];
        $I->sendRequestWithHeaders('/cached-browser-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
        $I->seeElement('#comment-form');
        $I->see('0', '.post-foot-views-count');

        $firstTextField = (string)$I->grabAttributeFrom('#comment-text', 'name');
        $I->assertStringNotContainsString('register-deferred-comment-form', $I->grabResponse());

        $I->sendRequestWithHeaders(
            '/cached-browser-post?utm_source=test',
            $headers,
        );
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->seeElement('#comment-form');
        $I->see('0', '.post-foot-views-count');
        $I->assertSame('', $I->grabAttributeFrom('.comment-parent-id', 'value'));
        $I->assertSame('0', $I->grabAttributeFrom('.comment-reply-number', 'value'));
        $I->assertSame('', $I->grabAttributeFrom('.comment-reply-name', 'value'));
        $I->assertNotSame($firstTextField, (string)$I->grabAttributeFrom('#comment-text', 'name'));
        $I->assertStringNotContainsString('register-deferred-comment-form', $I->grabResponse());
        $I->assertStringNotContainsString('register-deferred-view-count', $I->grabResponse());

        /** @var PDO $pdo */
        $pdo = $I->grabService(\PDO::class);
        $I->assertSame([], $pdo->getQueryLog());
    }

    public function hydratesAValidFormInCachedPartialNavigation(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertPost($dbLayer, 'Cached partial post', 'cached-partial-post');

        $headers = [
            'User-Agent' => 'Mozilla/5.0 integration browser',
            'X-Register-Navigation' => 'partial',
        ];
        $I->sendRequestWithHeaders('/cached-partial-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');

        $I->sendRequestWithHeaders('/cached-partial-post?utm_source=test', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');

        $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertIsArray($payload);
        $fragment = $payload['fragment'] ?? null;
        $I->assertIsString($fragment);
        $I->assertStringContainsString('id="comment-form"', $fragment);
        $I->assertStringContainsString('class="comment-parent-id"', $fragment);
        $I->assertStringContainsString('class="comment-parent-id"', $fragment);
        $I->assertStringNotContainsString('register-deferred-comment-form', $fragment);
    }

    public function rejectsObsoleteReplyUrlsBeforeRenderingOrRedirecting(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $this->insertPost($dbLayer, 'Reply URL test', 'reply-url-test');
        $I->amOnPage('/reply-url-test');

        foreach (['Mozilla/5.0 integration browser', 'SyntheticCrawlerBot/1.0'] as $agent) {
            foreach (['reply_to=42', 'reply_number=7', 'reply_name=Reader', 'reply_to[]=', 'reply_to='] as $query) {
                foreach (['/reply-url-test', '/reply-url-test/', '/', '/all/'] as $path) {
                    $I->sendRequestWithHeaders($path . '?' . $query, ['User-Agent' => $agent]);
                    $I->seeResponseCodeIs(404);
                    $I->dontSeeElement('#comment-form');
                    /** @var PDO $pdo */
                    $pdo = $I->grabService(\PDO::class);
                    $I->assertSame([], $pdo->getQueryLog());
                }
            }
        }

        $I->sendRequestWithMethod('HEAD', '/reply-url-test?reply_to=42');
        $I->seeResponseCodeIs(404);
    }

    public function rootPageRenameRefreshesWarmBlogBreadcrumbs(\IntegrationTester $I): void
    {
        /** @var DbLayer $db */
        $db = $I->grabService(DbLayer::class);
        $this->insertPost($db, 'Post with breadcrumbs', 'with-breadcrumbs');
        $headers = ['User-Agent' => 'Mozilla/5.0 (compatible; YandexBot/3.0)'];
        $urls = ['/', '/with-breadcrumbs'];
        foreach ($urls as $url) {
            $I->sendRequestWithHeaders($url, $headers);
            $I->sendRequestWithHeaders($url, $headers);
            $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
            $I->see('Main page');
        }

        $I->login('admin', 'admin');
        $editUrl = 'https://localhost/_admin/index.php?entity=Article&action=edit&id=1';
        $I->amOnPage($editUrl);
        $I->sendAjaxPostRequest($editUrl, [
            ...$I->grabFormValues('form[name="article-form"]'),
            'title' => 'Updated root title', 'body' => '<p>Updated</p>', 'meta_description' => 'Updated',
            '_publication_state' => 'published', 'published' => '1', 'scheduled_at' => '',
        ]);
        $I->seeResponseCodeIs(200);
        $I->logout();
        foreach ($urls as $url) {
            $I->sendRequestWithHeaders($url, $headers);
            $I->see('Updated root title');
        }
    }

    public function hidingAPageCommentRefreshesOtherPageSidebars(\IntegrationTester $I): void
    {
        /** @var DbLayer $db */
        $db = $I->grabService(DbLayer::class);
        /** @var CommentRepository $comments */
        $comments = $I->grabService(CommentRepository::class);
        $this->insertSidebarPage($db);
        $pageId = ContentIdAllocator::allocate($db);
        $db->insert(ContentSchema::TABLE_NAME)->values([
            'id' => ':id', 'content_type' => "'page'", 'parent_id' => '1', 'slug_scope' => "'root'",
            'title' => "'Discussion page'", 'slug' => "'discussion-page'", 'body' => "'<p>Discussion</p>'",
            'excerpt' => "''", 'published' => '1', 'comments_enabled' => '1', 'template' => "'site.php'",
            'created_at' => '1700000000', 'published_at' => '1700000000', 'updated_at' => '1700000000',
        ])->execute(['id' => $pageId]);
        $id = $comments->save(ContentId::page($pageId), 'Page reader', '', false, 'Page comment', '', null);
        $comments->publish($id, ContentType::PAGE);
        $headers = ['User-Agent' => 'Mozilla/5.0 (compatible; YandexBot/3.0)'];
        $I->sendRequestWithHeaders('/sidebar-cache-page', $headers);
        $I->sendRequestWithHeaders('/sidebar-cache-page', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->see('Page reader');
        $I->see('/discussion-page#comment-' . $id);

        $I->assertTrue($comments->hide($id, ContentType::PAGE));
        $I->sendRequestWithHeaders('/sidebar-cache-page', $headers);
        $I->dontSee('Page reader');
        $I->dontSee('/discussion-page#comment-' . $id);
    }

    public function commentLinksKeepTheirTargetsAfterTiesAndModeration(\IntegrationTester $I): void
    {
        /** @var DbLayer $db */
        $db = $I->grabService(DbLayer::class);
        /** @var CommentRepository $comments */
        $comments = $I->grabService(CommentRepository::class);
        /** @var BlogPlaceholderProvider $sidebar */
        $sidebar = $I->grabService(BlogPlaceholderProvider::class);
        $post = ContentId::post($this->insertPost($db, 'Replies', 'replies'));
        $now = time() - 10;
        $first = $comments->save($post, 'First', '', false, 'Root comment', '', null, time: $now);
        $comments->publish($first, ContentType::POST);
        $second = $comments->save($post, 'Second', '', false, 'Reply', '', $first, time: $now);
        $third = $comments->save($post, 'Third', '', false, 'Next comment', '', null, time: $now + 1);
        foreach ([$second, $third] as $id) {
            $comments->publish($id, ContentType::POST);
        }

        $links = array_column($sidebar->getRecentComments(), 'link', 'author');
        $I->assertSame('/all/replies#comment-' . $first, $links['First']);
        $I->assertSame('/all/replies#comment-' . $second, $links['Second']);
        $I->assertTrue($comments->hide($first, ContentType::POST));

        $links = array_column($sidebar->getRecentComments(), 'link', 'author');
        $I->assertSame('/all/replies#comment-' . $third, $links['Third']);
        $I->amOnPage('/replies');
        $I->seeElement('article[id="3"] > #comment-' . $third);
        $I->seeElement('article[id="3"] .comment-permalink[href="#comment-' . $third . '"]');
    }

    public function updatesCommentSidebarsWithoutCoolingAnUnrelatedCachedPage(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        /** @var CommentRepository $comments */
        $comments = $I->grabService(CommentRepository::class);
        $postId = $this->insertPost($dbLayer, 'Sidebar target post', 'sidebar-target-post');
        $this->insertSidebarPage($dbLayer);

        $firstCommentId = $comments->save(
            ContentId::post($postId),
            'First sidebar author',
            '',
            false,
            'First sidebar comment',
            '',
            null,
        );
        $comments->publish($firstCommentId, ContentType::POST);

        $headers = ['User-Agent' => 'Mozilla/5.0 (compatible; YandexBot/3.0)'];
        $I->sendRequestWithHeaders('/sidebar-cache-page', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
        $I->see('First sidebar author');
        $I->assertStringNotContainsString('register-deferred-blog-sidebar', $I->grabResponse());

        $I->sendRequestWithHeaders('/sidebar-cache-page', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->see('First sidebar author');
        /** @var PDO $pdo */
        $pdo = $I->grabService(\PDO::class);
        $I->assertSame([], $pdo->getQueryLog());

        $secondCommentId = $comments->save(
            ContentId::post($postId),
            'Second sidebar author',
            '',
            false,
            'Second sidebar comment',
            '',
            null,
        );
        $comments->publish($secondCommentId, ContentType::POST);

        $I->sendRequestWithHeaders('/sidebar-cache-page', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->see('Second sidebar author');
        $I->assertStringNotContainsString('register-deferred-blog-sidebar', $I->grabResponse());
    }

    public function updatesCrossPostFragmentsWithoutCoolingAnUnrelatedPost(\IntegrationTester $I): void
    {
        /** @var DbLayer $dbLayer */
        $dbLayer = $I->grabService(DbLayer::class);
        $firstPostId = $this->insertPost(
            $dbLayer,
            'First relation title',
            'first-relation-post',
            'Cache relation series',
        );
        $this->insertPost(
            $dbLayer,
            'Second relation title',
            'second-relation-post',
            'Cache relation series',
        );

        $headers = ['User-Agent' => 'Mozilla/5.0 (compatible; YandexBot/3.0)'];
        $I->sendRequestWithHeaders('/second-relation-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'miss');
        $I->see('First relation title');
        $I->assertSame('', $I->grabAttributeFrom('article.post-card', 'data-analytics-author'));
        $I->assertSame('', $I->grabAttributeFrom('article.post-card', 'data-analytics-section'));
        $I->assertSame('1700000001', $I->grabAttributeFrom('article.post-card', 'data-analytics-published-at'));
        $I->assertStringNotContainsString('<nobr>data-analytics-', $I->grabResponse());
        $I->assertStringNotContainsString('data-analytics-section=»', $I->grabResponse());

        $I->sendRequestWithHeaders('/second-relation-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');

        $dbLayer->update(ContentSchema::TABLE_NAME)
            ->set('title', ':title')->setParameter('title', 'Revised relation title')
            ->where('id = :id')->setParameter('id', $firstPostId)
            ->execute()
        ;
        /** @var ContentChangeDispatcher $changeDispatcher */
        $changeDispatcher = $I->grabService(ContentChangeDispatcher::class);
        $changeDispatcher->dispatch(ContentId::post($firstPostId));

        $I->sendRequestWithHeaders('/second-relation-post', $headers);
        $I->seeHttpHeader('X-Register-Page-Cache', 'hit');
        $I->see('Revised relation title');
        $I->dontSee('First relation title');
        $I->assertStringNotContainsString('register-deferred-post-context', $I->grabResponse());
        $I->assertStringNotContainsString('register-deferred-recommendations', $I->grabResponse());
    }

    public function inlineImportantTagChangeRefreshesNavigation(\IntegrationTester $I): void
    {
        $repository = $I->grabService(\Register\Content\TagRepository::class);
        $tag = $repository->findOrCreateIdsByNames(['FeaturedTopic'])[0];
        $post = $this->insertPost($I->grabService(DbLayer::class), 'Post', 'article');
        $repository->replace(ContentId::post($post), [$tag]);
        $provider = $I->grabService(BlogPlaceholderProvider::class);
        $I->grabService(\Register\Module\Blog\Model\BlogPageCache::class)->invalidateAll();
        $I->assertSame([], $provider->getBlogNavigationData()['tags']);
        $I->login('admin', 'admin');
        $I->amOnPage('https://localhost/_admin/index.php?entity=Tag&action=list');
        $I->submitForm('form[action="?entity=Tag&action=patch&field=register_blog_important&id=' . $tag . '"]',
            ['register_blog_important' => '1']);
        $I->seeResponseCodeIs(200);
        $I->assertSame(['FeaturedTopic'], array_column($provider->getBlogNavigationData()['tags'], 'title'));
    }

    public function adjacentPostsUseIdToResolveEqualPublicationTimes(\IntegrationTester $I): void
    {
        $db = $I->grabService(DbLayer::class);
        $ids = [];
        foreach (['one' => 0, 'two' => 1, 'three' => 1, 'four' => 2] as $slug => $offset) {
            $id = $this->insertPost($db, $slug, $slug);
            $ids[$slug] = $id;
            $db->update(ContentSchema::TABLE_NAME)->set('published_at', ':time')->setParameter('time', 1_700_000_001 + $offset)
                ->where('id = :id')->setParameter('id', $id)->execute();
        }

        $I->grabService(\Register\Module\Blog\Model\BlogPageCache::class)->invalidateAll();
        $context = $I->grabService(\Register\Module\Blog\Model\PostPageContextProvider::class);
        $I->assertSame('/all/three', $context->forPost($ids['two'])?->forward['link']);
        $I->assertSame('/all/two', $context->forPost($ids['three'])?->back['link']);
    }

    private function insertPost(DbLayer $dbLayer, string $title, string $slug, string $series = ''): int
    {
        $dbLayer
            ->insert(ContentSchema::TABLE_NAME)
            ->setValue('content_type', ':content_type')->setParameter('content_type', ContentType::POST->value)
            ->setValue('slug_scope', "'root'")
            ->setValue('created_at', ':time')->setParameter('time', 1_700_000_001)
            ->setValue('published_at', ':time')
            ->setValue('updated_at', ':time')
            ->setValue('revision', '1')
            ->setValue('title', ':title')->setParameter('title', $title)
            ->setValue('excerpt', "''")
            ->setValue('body', "'<p>Text</p>'")
            ->setValue('published', '1')
            ->setValue('featured', '0')
            ->setValue('comments_enabled', '1')
            ->setValue('series', ':series')->setParameter('series', $series)
            ->setValue('slug', ':slug')->setParameter('slug', $slug)
            ->setValue('author_id', 'NULL')
            ->setValue('id', (string)ContentIdAllocator::allocate($dbLayer))
            ->execute()
        ;

        return (int)$dbLayer->insertId();
    }

    private function insertSidebarPage(DbLayer $dbLayer): int
    {
        $dbLayer
            ->insert(ContentSchema::TABLE_NAME)
            ->setValue('content_type', ':content_type')->setParameter('content_type', ContentType::PAGE->value)
            ->setValue('parent_id', '1')
            ->setValue('slug_scope', "'root'")
            ->setValue('created_at', '1700000001')
            ->setValue('published_at', '1700000001')
            ->setValue('updated_at', '1700000001')
            ->setValue('revision', '1')
            ->setValue('title', "'Sidebar cache page'")
            ->setValue('excerpt', "''")
            ->setValue('body', "'<p>Sidebar cache body</p>'")
            ->setValue('published', '1')
            ->setValue('featured', '0')
            ->setValue('comments_enabled', '0')
            ->setValue('sort_order', '0')
            ->setValue('slug', "'sidebar-cache-page'")
            ->setValue('template', "'mainpage.php'")
            ->setValue('id', (string)ContentIdAllocator::allocate($dbLayer))
            ->execute()
        ;

        return (int)$dbLayer->insertId();
    }
}
