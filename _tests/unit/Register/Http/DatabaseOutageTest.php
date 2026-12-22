<?php

declare(strict_types = 1);

namespace unit\Register\Http;

use PHPUnit\Framework\TestCase;
use Register\Content\ContentId;
use Register\Content\ContentViewRecorderInterface;
use Register\Content\ContentViewRepository;
use Register\Core\Http\Cache\EarlyPageCache;
use Register\Core\Pdo\ConnectionUnavailable;
use Register\Core\Pdo\DbLayer;
use Register\Live\LiveUpdateContext;
use Register\Live\LiveUpdateController;
use Register\Live\LiveUpdateRepository;
use Register\Module\Analytics\BotDetector;
use Register\Module\Blog\Model\ContentViewResponseProcessor;
use Register\Module\Blog\Model\DeferredViewCount;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DatabaseOutageTest extends TestCase
{
    public function testLivePollRetainsTheLastCursorAndSkipsPresenceAndPatches(): void
    {
        $repository = new LiveUpdateRepository($this->offlineDatabase());
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::never())->method('dispatch');
        $controller = new LiveUpdateController($repository, static fn() => self::fail('Unexpected patch'),
            $events, new BotDetector());
        $response = $controller->handle(Request::create('/_live?cursor=172&region[]=posts:0'));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('10', $response->headers->get('Retry-After'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertJsonStringEqualsJsonString('{"cursor":172}', (string)$response->getContent());

        $context = new LiveUpdateContext($repository);
        self::assertSame('site-account', $context->subscribeSiteAccount());
        self::assertNull($context->cursor());
    }

    public function testOnlyKnownViewTotalsAreShownWithoutPoisoningTheCache(): void
    {
        $directory = sys_get_temp_dir() . '/register-view-fallback-' . bin2hex(random_bytes(6));
        try {
            $cache = new EarlyPageCache($directory . '/cache', $directory);
            $cache->publishView('post:5', 321, '<span>321</span>');
            $processor = new ContentViewResponseProcessor(
                new ContentViewRepository($this->offlineDatabase()),
                self::createStub(ContentViewRecorderInterface::class), new BotDetector(),
                self::createStub(TranslatorInterface::class), $cache,
            );
            $html = 'Article ' . DeferredViewCount::placeholder(ContentId::post(5))
                . DeferredViewCount::placeholder(ContentId::post(6));
            $response = $processor->process(Request::create('/article'), new Response($html));
            self::assertStringContainsString('>321</span>', (string)$response->getContent());
            self::assertStringNotContainsString('post:6', (string)$response->getContent());
            self::assertFalse(DeferredViewCount::existsIn((string)$response->getContent()));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

            $cache->invalidate();
            $response = $processor->process(Request::create('/article'), new Response($html));
            self::assertSame('Article ', $response->getContent());
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    public function testQueryBugsRemainVisible(): void
    {
        $pdo = self::createStub(\PDO::class);
        $pdo->method('prepare')->willThrowException(new \PDOException('Invalid SQL'));
        $this->expectException(\PDOException::class);
        (new LiveUpdateContext(new LiveUpdateRepository(new DbLayer($pdo))))->start();
    }

    private function offlineDatabase(): DbLayer
    {
        $pdo = self::createStub(\PDO::class);
        $pdo->method('prepare')->willThrowException(new ConnectionUnavailable(new \PDOException('Busy', 2002), 2, 0.1));
        return new DbLayer($pdo);
    }
}
