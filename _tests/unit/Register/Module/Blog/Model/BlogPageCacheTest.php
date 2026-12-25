<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace unit\Register\Module\Blog\Model;

use PHPUnit\Framework\TestCase;
use Register\Content\ContentId;
use Register\Core\Http\Cache\EarlyPageCache;
use Register\Core\Http\Cache\PageCacheHeaders;
use Register\Core\Http\ResponseCompressionCache;
use Register\Core\Pdo\PDO;
use Register\Module\Blog\Model\AllPostsPage;
use Register\Module\Blog\Model\BlogPageCache;
use Register\Module\Blog\Model\BlogSidebarFeed;
use Register\Module\Blog\Model\CachedBlogResponse;
use Register\Module\Blog\Model\ContentViewResponseProcessor;
use Register\Module\Blog\Model\PostFeed;
use Register\Module\Blog\Model\PostPageContext;
use Register\Module\Blog\Model\PostPageContextIndex;
use Register\Update\BuildInfo;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\HttpFoundation\Response;

final class BlogPageCacheTest extends TestCase
{
    public function testPublicSnapshotsSurviveSparseFeedPollingUntilTheContentChanges(): void
    {
        $clock = new BlogPageCacheTestClock(1_000);
        $cache = new BlogPageCache(new ArrayAdapter(), clock: $clock(...));
        $builds = 0;
        $factory = static function () use (&$builds): Response {
            return new Response('feed-' . ++$builds);
        };
        $cache->publicResponse('full_bot', '/rss', $factory);
        $clock->now += 1800;
        $response = $cache->publicResponse('full_bot', '/rss', $factory);
        self::assertSame('hit', $response->headers->get(PageCacheHeaders::STATUS));
        self::assertSame('feed-1', $response->getContent());
        self::assertSame(1, $builds);
        $cache->invalidateContentChange(ContentId::post(1));
        self::assertSame('feed-2', $cache->publicResponse('full_bot', '/rss', $factory)->getContent());
    }

    public function testPublicCollectionsRespectTimeContentAndCommentInvalidation(): void
    {
        $clock = new BlogPageCacheTestClock(1_000);
        $cache = new BlogPageCache(new ArrayAdapter(), clock: $clock(...));
        $builds = 0;
        $factory = static function () use (&$builds): Response {
            return new Response('collection-' . ++$builds);
        };
        self::assertSame('collection-1', $cache->publicResponse('full_bot', '/archive/2023/11/', $factory)->getContent());
        $clock->now = 87_399;
        self::assertSame('collection-1', $cache->publicResponse('full_bot', '/archive/2023/11/', $factory)->getContent());
        $clock->now = 87_400;
        self::assertSame('collection-2', $cache->publicResponse('full_bot', '/archive/2023/11/', $factory)->getContent());
        $cache->invalidateContentChange(ContentId::post(1));
        self::assertSame('collection-3', $cache->publicResponse('full_bot', '/archive/2023/11/', $factory)->getContent());
        $cache->invalidateCommentChange(ContentId::post(1));
        self::assertSame('collection-4', $cache->publicResponse('full_bot', '/archive/2023/11/', $factory)->getContent());
        $factory = static fn(): Response => new Response('not shared', headers: ['Cache-Control' => 'no-store']);
        $cache->publicResponse('full_bot', '/private-feed', $factory);
        $response = $cache->publicResponse('full_bot', '/private-feed', $factory);
        self::assertSame('miss', $response->headers->get('X-Register-Page-Cache'));
    }

    public function testWarmPublicResponseKeepsStorageAndPublicationDeadlinesSeparate(): void
    {
        $clock = new BlogPageCacheTestClock(1_000);
        $cache = new BlogPageCache(new ArrayAdapter(), clock: $clock(...));
        $render = static function () use ($cache): Response {
            $cache->invalidateCurrentResponseAt(87_450);
            return new Response('collection');
        };
        $cache->publicResponse('full_bot', '/archive/', $render);
        self::assertSame(87_400, $cache->refreshAt());
        self::assertSame(87_450, $cache->responseDeadline());
        $cache->clearState();
        $clock->now += 60;
        $hit = $cache->publicResponse('full_bot', '/archive/', static fn() => self::fail('Unexpected refresh.'));
        self::assertSame(87_400, $cache->refreshAt());
        self::assertSame('87450', $hit->headers->get(\Register\Core\Http\Cache\EarlyPageCache::DEADLINE_HEADER));
    }

    public function testPublicHeaderCanRenewWithoutRebuildingThePostOrExtendingTheCommentDeadline(): void
    {
        $pool = new ArrayAdapter();
        $clock = new BlogPageCacheTestClock(1_800_000_000);
        $issue = static fn(): array => ['token' => $clock->now . '.' . str_repeat('a', 64), 'expires' => $clock->now + 86_400];
        $cache = new BlogPageCache($pool, clock: $clock(...), issueHeaderToken: $issue);
        $deadline = $clock->now + 3 * 86_400;
        $old = $issue();
        $cache->contentResponse('full_new_visitor', '/post', static function () use ($cache, $deadline, $old): Response {
            $cache->registerHeaderToken($old['expires'], $old['token']);
            $cache->invalidateCurrentResponseAt($deadline);
            return new Response('login ' . $old['token'], headers: ['ETag' => '"old"', 'Last-Modified' => 'Mon, 01 Jan 2024 00:00:00 GMT']);
        });
        $refresh = $cache->refreshAt();
        self::assertSame($clock->now + 7 * 86_400, $refresh);
        $cache->clearState();
        self::assertNull($cache->headerToken());

        $clock->now += 2 * 86_400;
        $reader = new BlogPageCache($pool, clock: $clock(...), issueHeaderToken: $issue);
        $response = $reader->contentResponse('full_new_visitor', '/post', static fn() => self::fail('Unexpected render.'));
        $renewed = $reader->headerToken();
        self::assertSame($issue(), $renewed);
        self::assertSame('login ' . $renewed['token'], $response->getContent());
        self::assertSame('hit', $response->headers->get(PageCacheHeaders::STATUS));
        self::assertNotSame('"old"', $response->getEtag());
        self::assertNull($response->getLastModified());
        self::assertSame($refresh, $reader->refreshAt());
        self::assertSame((string)$deadline, $response->headers->get(\Register\Core\Http\Cache\EarlyPageCache::DEADLINE_HEADER));
        $clock->now = $deadline;
        $closed = $reader->contentResponse('full_new_visitor', '/post', static fn(): Response => new Response('closed'));
        self::assertSame('closed', $closed->getContent());
        self::assertNull($reader->headerToken());
    }

    public function testRenewableHtmlExpiresWhenTheFooterYearChanges(): void
    {
        $newYear = (new \DateTimeImmutable('2027-01-01 00:00:00'))->getTimestamp();
        $clock = new BlogPageCacheTestClock($newYear - 2 * 86_400);
        $issue = static fn(): array => ['token' => $clock->now . '.' . str_repeat('a', 64), 'expires' => $clock->now + 86_400];
        $cache = new BlogPageCache(new ArrayAdapter(), clock: $clock(...), issueHeaderToken: $issue);
        $render = static function () use ($cache, $clock, $issue): Response {
            $token = $issue();
            $cache->registerHeaderToken($token['expires'], $token['token']);
            return new Response(date('Y', $clock->now));
        };
        $page = $cache->contentResponse('full_new_visitor', '/post', $render);
        self::assertSame('2026', $page->getContent());
        self::assertSame($newYear, $cache->responseDeadline());
        $cache->clearState();
        $clock->now = $newYear;
        $updated = $cache->contentResponse('full_new_visitor', '/post', $render);
        self::assertSame('2027', $updated->getContent());
        self::assertSame('miss', $updated->headers->get(PageCacheHeaders::STATUS));
    }

    public function testBoundedPublicResponseSlotsNeverMixDifferentPaginationUris(): void
    {
        $seen = [];
        $first = null;
        $second = null;
        for ($page = 1; $page <= 4097; ++$page) {
            $uri = '/tags/example/?p=' . $page;
            $slot = substr(hash('sha256', $uri), 0, 3);
            if (isset($seen[$slot])) {
                $first = $seen[$slot];
                $second = $uri;
                break;
            }

            $seen[$slot] = $uri;
        }

        self::assertIsString($first);
        self::assertIsString($second);
        $cache = new BlogPageCache(new ArrayAdapter());
        $encodedPool = new ArrayAdapter();
        $encoder = new ResponseCompressionCache($encodedPool);
        $identities = [];
        foreach ([$first, $second, $first] as $uri) {
            $response = $cache->publicResponse('full_bot', $uri, static fn(): Response => new Response($uri));
            self::assertSame($uri, $response->getContent());
            self::assertSame('miss', $response->headers->get('X-Register-Page-Cache'));
            $identities[] = $response->headers->get(PageCacheHeaders::IDENTITY);
            $response->setEtag(md5($uri));
            $encoded = $encoder->encode($response, 'gzip', $uri, static fn(string $body): string|false => gzencode($body));
            self::assertNotNull($encoded);
            self::assertSame($uri, gzdecode($encoded['content']));
        }

        self::assertSame($identities[0], $identities[2]);
        self::assertSame($identities[0], $identities[1]);
        self::assertCount(1, $encodedPool->getValues(), 'Encoded responses must reuse the bounded slot and validate their body signature.');
    }

    public function testConcurrentArchiveRefillCannotServeAnotherDate(): void
    {
        $pool = new class extends ArrayAdapter {
            public ?\Closure $afterDelete = null;

            #[\Override]
            public function delete(string $key): bool
            {
                $deleted = parent::delete($key);
                $after = $this->afterDelete;
                $this->afterDelete = null;
                $after?->__invoke();

                return $deleted;
            }
        };
        $cache = new BlogPageCache($pool);
        // All three URI hashes start with df1.
        $get = static fn(string $uri): Response => $cache->publicResponse('full_bot', $uri, static fn(): Response => new Response($uri));
        $get('/archive/2025/11/19/');
        $pool->afterDelete = static fn(): Response => $get('/archive/2025/04/22/');
        $second = $get('/archive/2025/09/07/');
        self::assertSame('/archive/2025/09/07/', $second->getContent());
        self::assertSame('miss', $second->headers->get(PageCacheHeaders::STATUS));
        self::assertSame('hit', $get('/archive/2025/04/22/')->headers->get(PageCacheHeaders::STATUS));
    }

    public function testLateBackendWritesCannotReviveAnInvalidatedFeedOrPage(): void
    {
        $pool = new class extends ArrayAdapter {
            public ?\Closure $beforeSave = null;

            #[\Override]
            public function save(\Psr\Cache\CacheItemInterface $item): bool
            {
                if (\in_array($item->getKey(), ['register_blog_first_page_v2', 'register_blog_first_response_v14_full_new_visitor'], true)) {
                    $before = $this->beforeSave;
                    $this->beforeSave = null;
                    $before?->__invoke();
                }

                return parent::save($item);
            }
        };
        $reader = new BlogPageCache($pool);
        $writer = new BlogPageCache($pool);
        $title = 'before';
        $invalidate = static function () use ($writer, &$title): void {
            $title = 'after';
            $writer->invalidateFirstPage();
        };
        $pool->beforeSave = $invalidate;
        $feed = $reader->firstPage(static function () use (&$title): PostFeed {
            return new PostFeed($title, null, null);
        });
        self::assertSame('after', $feed->html);
        self::assertSame('after', $reader->firstPage(static fn(): PostFeed => new PostFeed('after', null, null))->html);

        $title = 'before';
        $pool->beforeSave = $invalidate;
        $response = $reader->firstResponse('full_new_visitor', static function () use (&$title): Response {
            return new Response($title);
        });
        self::assertSame('after', $response->getContent());
        self::assertSame('after', $reader->firstResponse('full_new_visitor', static fn(): Response => new Response('after'))->getContent());
    }

    public function testUnpublishDuringColdRenderCannotRefillContentOrFeedAfterCommit(): void
    {
        $pool = new ArrayAdapter();
        $reader = new BlogPageCache($pool);
        $pdo = new PDO('sqlite::memory:');
        $writer = new BlogPageCache($pool, pdo: $pdo);
        $id = ContentId::post(17);
        $neighbor = static fn(): Response => new Response('neighbor', headers: [ContentViewResponseProcessor::CONTENT_ID_HEADER => 'post:18']);
        $reader->contentResponse('full_bot', '/neighbor', $neighbor);
        $reader->contentResponse('full_bot', '/old', static function () use ($reader, $writer, $pdo, $id): Response {
            $reader->firstPage(static function () use ($writer, $pdo, $id): PostFeed {
                static $unpublished = false;
                if ($unpublished) {
                    return new PostFeed('fresh', null, null);
                }

                $unpublished = true;
                $pdo->beginTransaction();
                $writer->invalidateContentChange($id, true);
                $pdo->commit();

                return new PostFeed('old', null, null);
            });
            $reader->rememberContentPath($id, '/old');

            return new Response('old', headers: [ContentViewResponseProcessor::CONTENT_ID_HEADER => (string)$id]);
        });

        $fresh = $reader->contentResponse('full_bot', '/old', static fn(): Response => new Response('', 404));
        self::assertSame(404, $fresh->getStatusCode());
        self::assertSame('fresh', $reader->firstPage(static fn(): PostFeed => new PostFeed('fresh', null, null))->html);
        self::assertSame('hit', $reader->contentResponse('full_bot', '/neighbor', $neighbor)->headers->get(PageCacheHeaders::STATUS));

        // Invalidation must also catch a late write whose path mapping was lost.
        $reader->contentResponse('full_bot', '/alias', $neighbor);
        $writer->invalidateContent(ContentId::post(18));
        self::assertSame(404, $reader->contentResponse('full_bot', '/alias', static fn(): Response => new Response('', 404))->getStatusCode());
    }

    public function testInstallingAReleaseRefreshesHtmlAssetUrlsButKeepsContentWarm(): void
    {
        $root = sys_get_temp_dir() . '/register-response-build-' . bin2hex(random_bytes(8));
        mkdir($root);
        $pool = new ArrayAdapter();
        $variants = ['full_new_visitor', 'full_known_visitor', 'partial_new_visitor', 'partial_known_visitor', 'full_bot', 'partial_bot'];
        $cache = new BlogPageCache($pool);
        $cache->firstPage(static fn(): PostFeed => new PostFeed('warm feed', null, null));
        $cache->allPosts(static fn(): AllPostsPage => new AllPostsPage('All', 'warm index'));
        try {
            foreach (['legacy', 'first', 'second', 'second'] as $release) {
                if ($release !== 'legacy') {
                    file_put_contents($root . '/' . BuildInfo::FILENAME, BuildInfo::toJson(
                        $release, $release, '2026-01-01T00:00:00+00:00', hash('sha1', $release),
                    ));
                    $cache = new BlogPageCache($pool, earlyPageCache: new EarlyPageCache($root, $root, true));
                }

                $html = '<script src="/account.js?v=' . $release . '"></script>';
                foreach ($variants as $variant) {
                    self::assertSame($html, $cache->firstResponse($variant, static fn(): Response => new Response($html))->getContent());
                    self::assertSame($html, $cache->allResponse($variant, static fn(): Response => new Response($html))->getContent());
                    self::assertSame($html, $cache->contentResponse($variant, '/sample', static fn(): Response => new Response($html))->getContent());
                }

                self::assertSame('hit', $cache->firstResponse('full_new_visitor', static function (): Response {
                    self::fail('The same installed build must reuse its HTML.');
                })->headers->get('X-Register-Page-Cache'));
                self::assertSame('warm feed', $cache->firstPage(static function (): PostFeed {
                    self::fail('A release must retain compatible feed fragments.');
                })->html);
                self::assertSame('warm index', $cache->allPosts(static function (): AllPostsPage {
                    self::fail('A release must retain compatible index fragments.');
                })->html);
                self::assertCount(6, $this->contentResponseKeys($pool));
            }
        } finally {
            if (is_file($root . '/' . BuildInfo::FILENAME)) {
                unlink($root . '/' . BuildInfo::FILENAME);
            }

            rmdir($root);
        }
    }

    public function testHeaderLayoutRefreshesHtmlAndStylesheetUrlsWithoutCoolingContentFragments(): void
    {
        $pool = new ArrayAdapter();
        $oldHtml = '<link rel="stylesheet" href="/site.css?v=narrow-column">';
        $newHtml = '<link rel="stylesheet" href="/site.css?v=established-column">';
        $oldResponse = CachedBlogResponse::fromResponse(new Response($oldHtml));
        self::assertNotNull($oldResponse);
        $generation = str_repeat('a', 16);
        $pool->get('register_content_response_generation_v1', static fn(): string => $generation);
        $oldContent = CachedBlogResponse::fromResponse(new Response($oldHtml), $generation);
        self::assertNotNull($oldContent);
        $variants = ['full_new_visitor', 'full_known_visitor', 'partial_new_visitor', 'partial_known_visitor', 'full_bot', 'partial_bot'];
        foreach ($variants as $variant) {
            $suffix = str_ends_with($variant, '_bot') ? $variant . '_noninteractive_v2' : $variant;
            foreach ([9, 10, 11, 12, 13] as $version) {
                // v10 responses also lack the sign-in form's expiry deadline.
                // v13 still embeds the old email-first account dialog and assets.
                $pool->get('register_blog_first_response_v' . $version . '_' . $suffix, static fn(): CachedBlogResponse => $oldResponse);
                $pool->get('register_blog_all_response_v' . $version . '_' . $suffix, static fn(): CachedBlogResponse => $oldResponse);
                $pool->get('register_content_response_v' . $version . '_' . hash('sha256', '/sample') . '_' . $suffix, static fn(): CachedBlogResponse => $oldContent);
            }
        }

        $cache = new BlogPageCache($pool);
        $cache->firstPage(static fn(): PostFeed => new PostFeed('warm feed', null, null));
        $cache->allPosts(static fn(): AllPostsPage => new AllPostsPage('All', 'warm index'));

        foreach ($variants as $variant) {
            self::assertSame($newHtml, $cache->firstResponse($variant, static fn(): Response => new Response($newHtml))->getContent());
            self::assertSame($newHtml, $cache->allResponse($variant, static fn(): Response => new Response($newHtml))->getContent());
            self::assertSame($newHtml, $cache->contentResponse($variant, '/sample', static fn(): Response => new Response($newHtml))->getContent());
        }

        self::assertSame('warm feed', $cache->firstPage(static function (): PostFeed {
            self::fail('A stylesheet update must not rebuild the post feed.');
        })->html);
        self::assertSame('warm index', $cache->allPosts(static function (): AllPostsPage {
            self::fail('A stylesheet update must not rebuild the post index.');
        })->html);
    }

    public function testOnlyOldCrawlerHtmlIsDiscardedAfterAnInteractiveAssetChange(): void
    {
        $pool = new ArrayAdapter();
        $oldCrawler = CachedBlogResponse::fromResponse(new Response('old crawler HTML'));
        self::assertNotNull($oldCrawler);
        $pool->get('register_blog_first_response_v14_full_bot', static fn(): CachedBlogResponse => $oldCrawler);

        $cache = new BlogPageCache($pool);
        $cache->firstResponse('full_new_visitor', static fn(): Response => new Response('warm reader HTML'));
        self::assertSame('new crawler HTML', $cache->firstResponse('full_bot', static fn(): Response => new Response('new crawler HTML'))->getContent());
        self::assertSame('warm reader HTML', $cache->firstResponse('full_new_visitor', static fn(): Response => new Response('cold reader HTML'))->getContent());

        $cache->invalidateFirstPage();
        self::assertSame('fresh crawler HTML', $cache->firstResponse('full_bot', static fn(): Response => new Response('fresh crawler HTML'))->getContent());
    }

    public function testFragmentsAreReusedUntilTheirRelevantInvalidation(): void
    {
        $cache = new BlogPageCache(new ArrayAdapter());
        $firstPageBuilds = 0;
        $allPostsBuilds  = 0;
        $navigationBuilds = 0;

        $firstFactory = static function () use (&$firstPageBuilds): PostFeed {
            ++$firstPageBuilds;

            return new PostFeed('feed-' . $firstPageBuilds, null, '/skip/20');
        };
        $allFactory = static function () use (&$allPostsBuilds): AllPostsPage {
            ++$allPostsBuilds;

            return new AllPostsPage('All ' . $allPostsBuilds, 'index-' . $allPostsBuilds);
        };
        $navigationFactory = static function () use (&$navigationBuilds): array {
            ++$navigationBuilds;

            return ['build' => $navigationBuilds];
        };

        self::assertSame('feed-1', $cache->firstPage($firstFactory)->html);
        self::assertSame('feed-1', $cache->firstPage($firstFactory)->html);
        self::assertSame('index-1', $cache->allPosts($allFactory)->html);
        self::assertSame('index-1', $cache->allPosts($allFactory)->html);
        self::assertSame(['build' => 1], $cache->navigation($navigationFactory));
        self::assertSame(['build' => 1], $cache->navigation($navigationFactory));
        self::assertSame(1, $firstPageBuilds);
        self::assertSame(1, $allPostsBuilds);

        $cache->invalidateFirstPage();
        self::assertSame('feed-2', $cache->firstPage($firstFactory)->html);
        self::assertSame('index-1', $cache->allPosts($allFactory)->html);

        $cache->invalidateAll();
        self::assertSame('feed-3', $cache->firstPage($firstFactory)->html);
        self::assertSame('index-2', $cache->allPosts($allFactory)->html);
        self::assertSame(['build' => 2], $cache->navigation($navigationFactory));
    }

    public function testCommentSidebarFragmentsHaveIndependentEventAndClockInvalidation(): void
    {
        $clock = new BlogPageCacheTestClock(1_000);
        $cache = new BlogPageCache(new ArrayAdapter(), clock: $clock(...));
        $commentBuilds = 0;
        $discussionBuilds = 0;
        $comments = static function () use (&$commentBuilds): BlogSidebarFeed {
            ++$commentBuilds;

            return new BlogSidebarFeed([['build' => $commentBuilds]]);
        };
        $discussions = static function () use (&$discussionBuilds): BlogSidebarFeed {
            ++$discussionBuilds;

            return new BlogSidebarFeed(
                [['build' => $discussionBuilds]],
                1_000 + $discussionBuilds * 100,
            );
        };

        self::assertSame([['build' => 1]], $cache->recentComments($comments));
        self::assertSame([['build' => 1]], $cache->recentComments($comments));
        self::assertSame([['build' => 1]], $cache->recentDiscussions($discussions));

        $clock->now = 1_099;
        self::assertSame([['build' => 1]], $cache->recentDiscussions($discussions));
        $clock->now = 1_100;
        self::assertSame([['build' => 2]], $cache->recentDiscussions($discussions));
        self::assertSame([['build' => 1]], $cache->recentComments($comments));

        $cache->invalidateCommentFragments();
        self::assertSame([['build' => 2]], $cache->recentComments($comments));
        self::assertSame([['build' => 3]], $cache->recentDiscussions($discussions));
    }

    public function testPostContextsAreCachedSeparatelyAndRotateAfterPostChanges(): void
    {
        $pool = new ArrayAdapter();
        $cache = new BlogPageCache($pool);
        $builds = [1 => 0, 2 => 0];
        $context = static function (int $postId) use (&$builds): PostPageContext {
            ++$builds[$postId];

            return new PostPageContext(
                'Author ' . $builds[$postId],
                [],
                null,
                null,
                2026,
                9,
                21,
                'post-' . $postId,
                [],
            );
        };

        $this->assertPostContextAuthor('Author 1', $cache->postPageContext(1, static fn(): PostPageContext => $context(1)));
        $this->assertPostContextAuthor('Author 1', $cache->postPageContext(2, static fn(): PostPageContext => $context(2)));
        $this->assertPostContextAuthor('Author 1', $cache->postPageContext(1, static fn(): PostPageContext => $context(1)));

        $cache->invalidateCommentChange(ContentId::post(1));
        $this->assertPostContextAuthor('Author 1', $cache->postPageContext(1, static fn(): PostPageContext => $context(1)));

        $cache->invalidateContentChange(ContentId::post(1));
        $this->assertPostContextAuthor('Author 2', $cache->postPageContext(1, static fn(): PostPageContext => $context(1)));
        $this->assertPostContextAuthor('Author 2', $cache->postPageContext(2, static fn(): PostPageContext => $context(2)));
        self::assertSame([1 => 2, 2 => 2], $builds);

        $keys = array_filter(
            array_keys($pool->getValues()),
            static fn(string $key): bool => str_starts_with($key, 'register_blog_post_page_context_entry_v1_'),
        );
        self::assertCount(2, $keys);
    }

    public function testColdPostsReuseTheSameIndexBlockUntilPostDataChanges(): void
    {
        $pool = new ArrayAdapter();
        $cache = new BlogPageCache($pool);
        $builds = 0;
        $factory = static function () use (&$builds): PostPageContextIndex {
            $author = 'Author ' . ++$builds;
            $posts = [];
            foreach ([1, 2, 64, 130] as $id) {
                $posts[$id] = ['Title ' . $id, '/post-' . $id, $author, '', 1_700_000_000, 'post-' . $id];
            }

            return new PostPageContextIndex($posts, [], [64 => 2], [2 => 64], [], true);
        };

        $this->assertPostContextAuthor('Author 1', $cache->indexedPostContext(1, $factory));
        // A fresh worker can read an adjacent post even if the full index was evicted.
        $pool->delete('register_blog_post_page_context_v2');
        $reader = new BlogPageCache($pool);
        $second = $reader->indexedPostContext(2, $factory);
        $this->assertPostContextAuthor('Author 1', $second);
        self::assertSame('/post-64', $second?->forward['link'] ?? null);
        self::assertNull($reader->indexedPostContext(3, $factory));
        $cache->invalidateCommentChange(ContentId::post(1));
        $this->assertPostContextAuthor('Author 1', $reader->indexedPostContext(1, $factory));

        $cache->invalidateContentChange(ContentId::post(1));
        $this->assertPostContextAuthor('Author 2', $reader->indexedPostContext(1, $factory));
        $this->assertPostContextAuthor('Author 2', $reader->indexedPostContext(2, $factory));
        self::assertSame('/post-2', $reader->indexedPostContext(64, $factory)?->back['link'] ?? null);
        self::assertSame(2, $builds);
    }

    public function testCommentChangeInvalidatesOnlyTheAffectedPostAndCommentDependencies(): void
    {
        $pool = new ArrayAdapter();
        $cache = new BlogPageCache($pool);
        $firstBuilds = 0;
        $allBuilds = 0;
        $firstContentBuilds = 0;
        $secondContentBuilds = 0;
        $sidebarBuilds = 0;

        $firstPage = static function () use (&$firstBuilds): PostFeed {
            return new PostFeed('first-' . ++$firstBuilds, null, null);
        };
        $allPosts = static function () use (&$allBuilds): AllPostsPage {
            return new AllPostsPage('all', 'all-' . ++$allBuilds);
        };
        $firstContent = static function () use (&$firstContentBuilds): Response {
            return new Response('content-one-' . ++$firstContentBuilds);
        };
        $secondContent = static function () use (&$secondContentBuilds): Response {
            return new Response('content-two-' . ++$secondContentBuilds);
        };
        $sidebar = static function () use (&$sidebarBuilds): BlogSidebarFeed {
            return new BlogSidebarFeed([['build' => ++$sidebarBuilds]]);
        };

        self::assertSame('first-1', $cache->firstPage($firstPage)->html);
        self::assertSame('all-1', $cache->allPosts($allPosts)->html);
        self::assertSame('content-one-1', $cache->contentResponse('full_bot', '/one', $firstContent)->getContent());
        $cache->rememberContentPath(ContentId::post(1), '/one');
        self::assertSame('content-two-1', $cache->contentResponse('full_bot', '/two', $secondContent)->getContent());
        $cache->rememberContentPath(ContentId::post(2), '/two');
        self::assertSame([['build' => 1]], $cache->recentComments($sidebar));

        $cache->invalidateCommentChange(ContentId::post(1));

        self::assertSame('first-2', $cache->firstPage($firstPage)->html);
        self::assertSame('all-1', $cache->allPosts($allPosts)->html);
        self::assertSame('content-one-2', $cache->contentResponse('full_bot', '/one', $firstContent)->getContent());
        self::assertSame('content-two-1', $cache->contentResponse('full_bot', '/two', $secondContent)->getContent());
        self::assertSame([['build' => 2]], $cache->recentComments($sidebar));
    }

    public function testImportedCommentInvalidationIsCoalescedUntilCommit(): void
    {
        $pool = new ArrayAdapter();
        $pdo = new PDO('sqlite::memory:');
        $cache = new BlogPageCache($pool, pdo: $pdo);
        $firstBuilds = 0;
        $sidebarBuilds = 0;
        $firstPage = static function () use (&$firstBuilds): PostFeed {
            return new PostFeed('first-' . ++$firstBuilds, null, null);
        };
        $sidebar = static function () use (&$sidebarBuilds): BlogSidebarFeed {
            return new BlogSidebarFeed([['build' => ++$sidebarBuilds]]);
        };

        self::assertSame('first-1', $cache->firstPage($firstPage)->html);
        self::assertSame([['build' => 1]], $cache->recentComments($sidebar));

        $pdo->beginTransaction();
        $cache->invalidateCommentChange(ContentId::post(1), deferUntilCommit: true);
        $cache->invalidateCommentChange(ContentId::post(1), deferUntilCommit: true);
        self::assertSame('first-1', $cache->firstPage($firstPage)->html);
        self::assertSame([['build' => 1]], $cache->recentComments($sidebar));
        $pdo->commit();

        self::assertSame('first-2', $cache->firstPage($firstPage)->html);
        self::assertSame([['build' => 2]], $cache->recentComments($sidebar));
    }

    public function testRolledBackImportLeavesCommentCachesWarm(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $cache = new BlogPageCache(new ArrayAdapter(), pdo: $pdo);
        $firstBuilds = 0;
        $sidebarBuilds = 0;
        $firstPage = static function () use (&$firstBuilds): PostFeed {
            return new PostFeed('first-' . ++$firstBuilds, null, null);
        };
        $sidebar = static function () use (&$sidebarBuilds): BlogSidebarFeed {
            return new BlogSidebarFeed([['build' => ++$sidebarBuilds]]);
        };

        self::assertSame('first-1', $cache->firstPage($firstPage)->html);
        self::assertSame([['build' => 1]], $cache->recentComments($sidebar));

        $pdo->beginTransaction();
        $cache->invalidateCommentChange(ContentId::post(1), deferUntilCommit: true);
        $pdo->rollBack();

        self::assertSame('first-1', $cache->firstPage($firstPage)->html);
        self::assertSame([['build' => 1]], $cache->recentComments($sidebar));
        self::assertSame(1, $firstBuilds);
        self::assertSame(1, $sidebarBuilds);
    }

    public function testCompleteResponsesAreReusedAndInvalidatedWithTheirPage(): void
    {
        $cache = new BlogPageCache(new ArrayAdapter());
        $firstBuilds = 0;
        $allBuilds = 0;

        $firstFactory = static function () use (&$firstBuilds): Response {
            ++$firstBuilds;

            return new Response('first-' . $firstBuilds, headers: ['ETag' => 'first-etag']);
        };
        $allFactory = static function () use (&$allBuilds): Response {
            ++$allBuilds;

            return new Response('all-' . $allBuilds);
        };

        $firstMiss = $cache->firstResponse('full_new_visitor', $firstFactory);
        self::assertSame('first-1', $firstMiss->getContent());
        self::assertSame('miss', $firstMiss->headers->get('X-Register-Page-Cache'));
        self::assertSame('first-etag', $firstMiss->headers->get('ETag'));

        $firstHit = $cache->firstResponse('full_new_visitor', $firstFactory);
        self::assertSame('first-1', $firstHit->getContent());
        self::assertSame('hit', $firstHit->headers->get('X-Register-Page-Cache'));
        self::assertSame(1, $firstBuilds);

        self::assertSame('all-1', $cache->allResponse('full_new_visitor', $allFactory)->getContent());
        self::assertSame('all-1', $cache->allResponse('full_new_visitor', $allFactory)->getContent());
        self::assertSame(1, $allBuilds);

        $cache->invalidateFirstPage();
        self::assertSame('first-2', $cache->firstResponse('full_new_visitor', $firstFactory)->getContent());
        self::assertSame('all-1', $cache->allResponse('full_new_visitor', $allFactory)->getContent());

        $cache->invalidateAll();
        self::assertSame('all-2', $cache->allResponse('full_new_visitor', $allFactory)->getContent());
    }

    public function testClockDependentResponseChangesOnlyAtItsSemanticBoundary(): void
    {
        $clock = new BlogPageCacheTestClock(1_000);
        $cache = new BlogPageCache(
            new ArrayAdapter(),
            clock: $clock(...),
        );
        $builds = 0;
        $factory = function () use ($cache, &$builds): Response {
            ++$builds;
            $cache->invalidateCurrentResponseAt(1_100);

            return new Response('semantic-' . $builds);
        };

        self::assertSame('semantic-1', $cache->firstResponse('full_bot', $factory)->getContent());
        $clock->now = 1_099;
        self::assertSame('semantic-1', $cache->firstResponse('full_bot', $factory)->getContent());
        $clock->now = 1_100;
        self::assertSame('semantic-2', $cache->firstResponse('full_bot', $factory)->getContent());
        self::assertSame(2, $builds);
    }

    public function testPublishedAuthorMultiplicityIsReusedUntilContentInvalidation(): void
    {
        $cache = new BlogPageCache(new ArrayAdapter());
        $lookups = 0;
        $factory = static function () use (&$lookups): bool {
            ++$lookups;

            return $lookups > 1;
        };

        self::assertFalse($cache->multiplePublishedAuthors($factory));
        self::assertFalse($cache->multiplePublishedAuthors($factory));

        $cache->invalidateFirstPage();
        self::assertFalse($cache->multiplePublishedAuthors($factory));

        $cache->invalidateAll();
        self::assertTrue($cache->multiplePublishedAuthors($factory));
    }

    public function testEarlySnapshotDeadlineIncludesPostProcessedAndWarmSidebarBoundaries(): void
    {
        $cache = new BlogPageCache(new ArrayAdapter());
        $cache->recentDiscussions(static fn(): BlogSidebarFeed => new BlogSidebarFeed([], time() + 100));

        $deadline = $cache->responseDeadline();
        self::assertNotNull($deadline);
        $cache->invalidateCurrentResponseAt($deadline - 10);
        self::assertSame($deadline - 10, $cache->responseDeadline());
        $cache->clearState();
        self::assertNull($cache->responseDeadline());
        $cache->recentDiscussions(static function (): BlogSidebarFeed { self::fail('The warm sidebar must be reused.'); });
        self::assertSame($deadline, $cache->responseDeadline());
    }

    public function testContentResponsesUsePathMappingsForTargetedAndGlobalInvalidation(): void
    {
        $pool = new ArrayAdapter();
        $cache = new BlogPageCache($pool);
        $firstBuilds = 0;
        $secondBuilds = 0;
        $firstFactory = static function () use (&$firstBuilds): Response {
            ++$firstBuilds;

            return new Response('first-content-' . $firstBuilds);
        };
        $secondFactory = static function () use (&$secondBuilds): Response {
            ++$secondBuilds;

            return new Response('second-content-' . $secondBuilds);
        };

        self::assertSame('first-content-1', $cache->contentResponse('full_bot', '/one', $firstFactory)->getContent());
        $cache->rememberContentPath(ContentId::post(1), '/one');
        self::assertSame('first-content-1', $cache->contentResponse('full_bot', '/one', $firstFactory)->getContent());

        self::assertSame('second-content-1', $cache->contentResponse('full_bot', '/two', $secondFactory)->getContent());
        $cache->rememberContentPath(ContentId::post(2), '/two');
        self::assertSame('second-content-1', $cache->contentResponse('full_bot', '/two', $secondFactory)->getContent());
        self::assertCount(2, $this->contentResponseKeys($pool));

        $cache->invalidateContent(ContentId::post(1));
        self::assertSame('first-content-2', $cache->contentResponse('full_bot', '/one', $firstFactory)->getContent());
        self::assertSame('second-content-1', $cache->contentResponse('full_bot', '/two', $secondFactory)->getContent());

        $cache->invalidateContentResponses();
        self::assertSame('first-content-3', $cache->contentResponse('full_bot', '/one', $firstFactory)->getContent());
        self::assertSame('second-content-2', $cache->contentResponse('full_bot', '/two', $secondFactory)->getContent());
        self::assertCount(2, $this->contentResponseKeys($pool));
    }

    public function testPostChangeKeepsUnrelatedContentWarmAndInvalidatesSharedFragments(): void
    {
        $pool = new ArrayAdapter();
        $cache = new BlogPageCache($pool);
        $firstContentBuilds = 0;
        $secondContentBuilds = 0;
        $pageContentBuilds = 0;
        $firstPageBuilds = 0;
        $allPostsBuilds = 0;
        $navigationBuilds = 0;
        $lastPostBuilds = 0;
        $contextBuilds = 0;
        $sidebarBuilds = 0;

        $firstContent = static function () use (&$firstContentBuilds): Response {
            return new Response(
                'content-one-' . ++$firstContentBuilds,
                headers: [ContentViewResponseProcessor::CONTENT_ID_HEADER => 'post:1'],
            );
        };
        $secondContent = static function () use (&$secondContentBuilds): Response {
            return new Response(
                'content-two-' . ++$secondContentBuilds,
                headers: [ContentViewResponseProcessor::CONTENT_ID_HEADER => 'post:2'],
            );
        };
        $pageContent = static function () use (&$pageContentBuilds): Response {
            return new Response(
                'page-content-' . ++$pageContentBuilds,
                headers: [ContentViewResponseProcessor::CONTENT_ID_HEADER => 'page:3'],
            );
        };
        $firstPage = static function () use (&$firstPageBuilds): PostFeed {
            return new PostFeed('first-' . ++$firstPageBuilds, null, null);
        };
        $allPosts = static function () use (&$allPostsBuilds): AllPostsPage {
            return new AllPostsPage('all', 'all-' . ++$allPostsBuilds);
        };
        $navigation = static function () use (&$navigationBuilds): array {
            return ['build' => ++$navigationBuilds];
        };
        $lastPost = static function () use (&$lastPostBuilds): string {
            return 'last-' . ++$lastPostBuilds;
        };
        $context = static function () use (&$contextBuilds): PostPageContextIndex {
            ++$contextBuilds;

            return new PostPageContextIndex([], [], [], [], [], false);
        };
        $sidebar = static function () use (&$sidebarBuilds): BlogSidebarFeed {
            return new BlogSidebarFeed([['build' => ++$sidebarBuilds]]);
        };

        self::assertSame('content-one-1', $cache->contentResponse('full_bot', '/one', $firstContent)->getContent());
        $cache->rememberContentPath(ContentId::post(1), '/one');
        self::assertSame('content-two-1', $cache->contentResponse('full_bot', '/two', $secondContent)->getContent());
        $cache->rememberContentPath(ContentId::post(2), '/two');
        self::assertSame('page-content-1', $cache->contentResponse('full_bot', '/page', $pageContent)->getContent());
        self::assertSame('first-1', $cache->firstPage($firstPage)->html);
        self::assertSame('all-1', $cache->allPosts($allPosts)->html);
        self::assertSame(['build' => 1], $cache->navigation($navigation));
        self::assertSame('last-1', $cache->lastPost($lastPost));
        $cache->postPageContextIndex($context);
        self::assertSame([['build' => 1]], $cache->recentComments($sidebar));

        $cache->invalidateContentChange(ContentId::post(1));

        self::assertSame('content-one-2', $cache->contentResponse('full_bot', '/one', $firstContent)->getContent());
        self::assertSame('content-two-1', $cache->contentResponse('full_bot', '/two', $secondContent)->getContent());
        self::assertSame('page-content-2', $cache->contentResponse('full_bot', '/page', $pageContent)->getContent());
        self::assertSame('first-2', $cache->firstPage($firstPage)->html);
        self::assertSame('all-2', $cache->allPosts($allPosts)->html);
        self::assertSame(['build' => 2], $cache->navigation($navigation));
        self::assertSame('last-2', $cache->lastPost($lastPost));
        $cache->postPageContextIndex($context);
        self::assertSame([['build' => 2]], $cache->recentComments($sidebar));
        self::assertSame(2, $contextBuilds);
        self::assertSame(1, $secondContentBuilds);
        self::assertSame(2, $pageContentBuilds);
    }

    public function testPageHierarchyInvalidationDoesNotCoolPostResponses(): void
    {
        $cache = new BlogPageCache(new ArrayAdapter());
        $postBuilds = 0;
        $pageBuilds = 0;
        $post = static function () use (&$postBuilds): Response {
            return new Response(
                'post-' . ++$postBuilds,
                headers: [ContentViewResponseProcessor::CONTENT_ID_HEADER => 'post:1'],
            );
        };
        $page = static function () use (&$pageBuilds): Response {
            return new Response(
                'page-' . ++$pageBuilds,
                headers: [ContentViewResponseProcessor::CONTENT_ID_HEADER => 'page:2'],
            );
        };

        self::assertSame('post-1', $cache->contentResponse('full_bot', '/post', $post)->getContent());
        self::assertSame('page-1', $cache->contentResponse('full_bot', '/page', $page)->getContent());

        $cache->invalidateContentChange(ContentId::page(3));

        self::assertSame('post-1', $cache->contentResponse('full_bot', '/post', $post)->getContent());
        self::assertSame('page-2', $cache->contentResponse('full_bot', '/page', $page)->getContent());
        self::assertSame(1, $postBuilds);
        self::assertSame(2, $pageBuilds);
    }

    public function testDisabledCacheAlwaysBuildsFreshFragments(): void
    {
        $cache  = new BlogPageCache(new ArrayAdapter(), true);
        $builds = 0;
        $factory = static function () use (&$builds): PostFeed {
            ++$builds;

            return new PostFeed('feed-' . $builds, null, null);
        };

        self::assertSame('feed-1', $cache->firstPage($factory)->html);
        self::assertSame('feed-2', $cache->firstPage($factory)->html);
        self::assertSame(2, $builds);
    }

    public function testPublicationFromAWorkerWithoutSharedMemoryInvalidatesWarmHtmlAndFragments(): void
    {
        $filesystem = new ArrayAdapter();
        $reader = new BlogPageCache($filesystem, hotCache: new ChainAdapter([new ArrayAdapter(), $filesystem]));
        $worker = new BlogPageCache($filesystem);
        $feed = static fn(string $title): PostFeed => $reader->firstPage(static fn(): PostFeed => new PostFeed($title, null, null));
        $home = static fn(string $title): Response => $reader->firstResponse(
            'full_new_visitor',
            static fn(): Response => new Response($feed($title)->html),
        );
        self::assertSame('before', $home('before')->getContent());
        $worker->invalidateContentChange(ContentId::post(17));
        self::assertSame('after', $home('after')->getContent());
        self::assertSame('after', $feed('unexpected rebuild')->html);

        $page = static fn(string $text): Response => $reader->contentResponse(
            'full_bot',
            '/page',
            static fn(): Response => new Response($text, headers: [ContentViewResponseProcessor::CONTENT_ID_HEADER => 'page:18']),
        );
        self::assertSame('after', $page('after')->getContent());
        $worker->invalidateContentChange(ContentId::post(17));
        self::assertSame('changed tags', $page('changed tags')->getContent());
        $worker->invalidateContentResponses();
        self::assertSame('changed layout', $page('changed layout')->getContent());
    }

    public function testOnlyBoundedHotEntriesReachTheMemoryTier(): void
    {
        $memory = new ArrayAdapter();
        $filesystem = new ArrayAdapter();
        $hot = new ChainAdapter([$memory, $filesystem]);
        $cache = new BlogPageCache($filesystem, false, $hot);

        $cache->firstPage(static fn(): PostFeed => new PostFeed('hot feed', null, null));
        self::assertTrue($memory->hasItem('register_blog_first_page_v2'));
        self::assertTrue($filesystem->hasItem('register_blog_first_page_v2'));

        $cache->contentResponse(
            'full_bot',
            '/cold-content',
            static fn(): Response => new Response('cold response'),
        );
        $memoryKeys = array_keys($memory->getValues());
        self::assertTrue($filesystem->hasItem('register_content_response_generation_v1'));
        self::assertNotContains('register_content_response_generation_v1', $memoryKeys);
        self::assertSame([], array_values(array_filter(
            $memoryKeys,
            static fn(string $key): bool => str_starts_with($key, 'register_content_response_v14_'),
        )));

        $cache->invalidateFirstPage();
        self::assertFalse($memory->hasItem('register_blog_first_page_v2'));
        self::assertFalse($filesystem->hasItem('register_blog_first_page_v2'));

        $cache->invalidateContentResponses();
        self::assertFalse($memory->hasItem('register_content_response_generation_v1'));
        self::assertFalse($filesystem->hasItem('register_content_response_generation_v1'));
    }

    public function testCommitDeletesAStaleValueRepopulatedDuringTheTransaction(): void
    {
        $pool = new ArrayAdapter();
        $pdo = new PDO('sqlite::memory:');
        $cache = new BlogPageCache($pool, false, null, $pdo);
        $builds = 0;
        $factory = static function () use (&$builds): PostFeed {
            ++$builds;

            return new PostFeed('feed-' . $builds, null, null);
        };

        self::assertSame('feed-1', $cache->firstPage($factory)->html);

        $pdo->beginTransaction();
        $cache->invalidateFirstPage();
        self::assertSame('feed-2', $cache->firstPage($factory)->html);
        $pdo->commit();

        self::assertSame('feed-3', $cache->firstPage($factory)->html);
    }

    public function testRepeatedInvalidationDeletesIntermediateValuesWithinOneTransaction(): void
    {
        $pool = new ArrayAdapter();
        $pdo = new PDO('sqlite::memory:');
        $cache = new BlogPageCache($pool, false, null, $pdo);
        $builds = 0;
        $factory = static function () use (&$builds): PostFeed {
            ++$builds;

            return new PostFeed('feed-' . $builds, null, null);
        };

        self::assertSame('feed-1', $cache->firstPage($factory)->html);

        $pdo->beginTransaction();
        $cache->invalidateFirstPage();
        self::assertSame('feed-2', $cache->firstPage($factory)->html);
        $cache->invalidateFirstPage();
        self::assertSame('feed-3', $cache->firstPage($factory)->html);
        $pdo->commit();

        self::assertSame('feed-4', $cache->firstPage($factory)->html);
    }

    public function testRollbackDeletesAValueBuiltFromUncommittedRows(): void
    {
        $pool = new ArrayAdapter();
        $pdo = new PDO('sqlite::memory:');
        $cache = new BlogPageCache($pool, false, null, $pdo);
        $builds = 0;
        $factory = static function () use (&$builds): PostFeed {
            ++$builds;

            return new PostFeed('feed-' . $builds, null, null);
        };

        self::assertSame('feed-1', $cache->firstPage($factory)->html);
        $pdo->beginTransaction();
        $cache->invalidateFirstPage();
        self::assertSame('feed-2', $cache->firstPage($factory)->html);
        $pdo->rollBack();

        self::assertSame('feed-3', $cache->firstPage($factory)->html);
    }

    /** @return list<string> */
    private function contentResponseKeys(ArrayAdapter $pool): array
    {
        $result = [];
        foreach (array_keys($pool->getValues()) as $key) {
            if (\is_string($key) && str_starts_with($key, 'register_content_response_v14_')) {
                $result[] = $key;
            }
        }

        return $result;
    }

    private function assertPostContextAuthor(string $expected, ?PostPageContext $context): void
    {
        self::assertNotNull($context);
        self::assertSame($expected, $context->author);
    }
}

final class BlogPageCacheTestClock
{
    public function __construct(public int $now)
    {
    }

    public function __invoke(): int
    {
        return $this->now;
    }
}
