<?php

declare(strict_types = 1);

namespace unit\Register\Http\Cache;

use PHPUnit\Framework\TestCase;
use Register\Content\ContentId;
use Register\Core\Http\Cache\EarlyPageCache;
use Register\Core\Pdo\PDO;
use Register\Module\Blog\Model\BlogPageCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

final class EarlyPageCacheInvalidationTest extends TestCase
{
    private string $directory = '';

    private ?EarlyPageCache $early = null;

    private ?BlogPageCache $blog = null;

    private ?PDO $pdo = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/register-early-transaction-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->early = $this->fresh();
        $this->pdo = new PDO('sqlite::memory:');
        $this->blog = new BlogPageCache(new ArrayAdapter(), pdo: $this->pdo, earlyPageCache: $this->early);
        self::assertTrue($this->publish($this->early()));
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    private function early(): EarlyPageCache
    {
        return $this->early ?? throw new \LogicException('The cache fixture has not been initialized.');
    }

    private function blog(): BlogPageCache
    {
        return $this->blog ?? throw new \LogicException('The blog-cache fixture has not been initialized.');
    }

    private function pdo(): PDO
    {
        return $this->pdo ?? throw new \LogicException('The PDO fixture has not been initialized.');
    }

    public function testCommentMutationAndRollbackRetireIntermediateSnapshots(): void
    {
        $this->pdo()->beginTransaction();
        $this->blog()->invalidateCommentChange(ContentId::post(1));
        self::assertNull($this->early()->lookup($this->request()));
        $intermediate = $this->fresh();
        self::assertTrue($this->publish($intermediate));
        $this->pdo()->rollBack();
        self::assertNull($intermediate->lookup($this->request()));
        self::assertFalse($this->publish($intermediate));
    }

    public function testCommitRetiresAnOlderConcurrentRender(): void
    {
        $this->pdo()->beginTransaction();
        $this->blog()->invalidateContentChange(ContentId::post(1));
        $intermediate = $this->fresh();
        self::assertTrue($this->publish($intermediate));
        $this->pdo()->commit();
        self::assertNull($intermediate->lookup($this->request()));
        self::assertFalse($this->publish($intermediate));
    }

    public function testImportedCommentsWaitForCommitAndDoNothingOnRollback(): void
    {
        $this->pdo()->beginTransaction();
        $this->blog()->invalidateCommentChange(ContentId::post(1), deferUntilCommit: true);
        self::assertNotNull($this->early()->lookup($this->request()));
        $this->pdo()->rollBack();
        self::assertNotNull($this->early()->lookup($this->request()));
        $this->pdo()->beginTransaction();
        $this->blog()->invalidateCommentChange(ContentId::post(1), deferUntilCommit: true);
        $this->pdo()->commit();
        self::assertNull($this->early()->lookup($this->request()));
    }

    public function testReactionsInvalidateOnlyListsThatShowTheItemIncludingOnAnInnerHit(): void
    {
        $blog = $this->blog();
        $post = ContentId::post(7);
        $render = static function () use ($blog, $post): Response {
            $blog->dependOnReactions([$post, ContentId::post(12)]);
            return new Response('list');
        };
        $variant = 'full_new_visitor';
        $blog->publicResponse($variant, '/list', $render);
        $initial = $blog->responseDependencies();
        self::assertCount(2, $initial);
        $blog->clearState();
        $blog->invalidateReactions(ContentId::page(7));
        $blog->invalidateReactions(ContentId::post(99));

        $hit = $blog->publicResponse($variant, '/list', static fn(): Response => new Response('unexpected'));
        self::assertSame('list', $hit->getContent());
        self::assertSame($initial, $blog->responseDependencies());

        $this->pdo()->beginTransaction();
        $blog->invalidateReactions($post, deferUntilCommit: true);
        self::assertTrue($this->early()->dependenciesMatch($initial));
        $this->pdo()->rollBack();
        self::assertTrue($this->early()->dependenciesMatch($initial));
        $this->pdo()->beginTransaction();
        $blog->invalidateReactions($post, deferUntilCommit: true);
        $this->pdo()->commit();
        self::assertFalse($this->early()->dependenciesMatch($initial));
        self::assertNotNull($this->early()->lookup($this->request()));
        $blog->clearState();
        $blog->publicResponse($variant, '/list', $render);
        self::assertNotSame($initial, $blog->responseDependencies());
    }

    public function testInnerCacheStillWorksWithEarlyCacheDisabled(): void
    {
        $disabled = new EarlyPageCache($this->directory . '/cache', $this->directory, disabled: true);
        $blog = new BlogPageCache(new ArrayAdapter(), earlyPageCache: $disabled);
        $post = ContentId::post(8);
        $blog->firstResponse('full_bot', static function () use ($blog, $post): Response {
            $blog->dependOnReactions([$post]);
            return new Response('before');
        });
        self::assertSame([], $blog->responseDependencies());
        $render = static fn(): Response => new Response('after');
        self::assertSame('before', $blog->firstResponse('full_bot', $render)->getContent());
        $blog->invalidateReactions($post);
        self::assertSame('after', $blog->firstResponse('full_bot', $render)->getContent());
    }

    public function testReactionChangingWhileRenderingCannotBeCached(): void
    {
        $blog = $this->blog();
        $post = ContentId::post(1);
        $blog->firstResponse('full_bot', static function () use ($blog, $post): Response {
            $blog->dependOnReactions([$post]);
            $blog->invalidateReactions($post);
            return new Response('obsolete');
        });
        self::assertFalse($this->early()->dependenciesMatch($blog->responseDependencies()));
        self::assertSame('new', $blog->firstResponse('full_bot', static fn(): Response => new Response('new'))->getContent());
    }

    public function testReactionRollbackRetiresIntermediateCountsAndLongListsStayBounded(): void
    {
        $blog = $this->blog();
        $posts = array_map(ContentId::post(...), range(1, 25));
        $render = static function () use ($blog, $posts): Response {
            $blog->dependOnReactions($posts);
            return new Response('long list');
        };
        $blog->firstResponse('full_bot', $render);
        $versions = $blog->responseDependencies();
        self::assertCount(1, $versions);
        $this->pdo()->beginTransaction();
        $blog->invalidateReactions(ContentId::post(25));
        self::assertFalse($this->early()->dependenciesMatch($versions));
        $blog->firstResponse('full_bot', $render);
        $intermediate = $blog->responseDependencies();
        self::assertTrue($this->early()->dependenciesMatch($intermediate));
        $this->pdo()->rollBack();
        self::assertFalse($this->early()->dependenciesMatch($intermediate));
        self::assertNotNull($this->early()->lookup($this->request()));
    }

    private function fresh(): EarlyPageCache
    {
        return new EarlyPageCache($this->directory . '/cache', $this->directory);
    }

    private function publish(EarlyPageCache $cache): bool
    {
        return $cache->store($this->request(), ['content-type' => ['text/html'], 'x-register-page-cache' => ['hit']], '<p>Public</p>');
    }

    /** @return array<string,string> */
    private function request(): array
    {
        return ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/example', 'HTTP_HOST' => 'example.test'];
    }
}
