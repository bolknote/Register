<?php

declare(strict_types = 1);

namespace unit\Register\Http\Cache;

use PHPUnit\Framework\TestCase;
use Register\Content\ContentViewSpool;
use Register\Core\Http\Cache\EarlyPageCache;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise the real bootstrap with a MySQL socket that cannot exist. */
final class DatabaseOutageEntrypointTest extends TestCase
{
    public function testExpiredPublicSnapshotOr503DuringConnectionFailure(): void
    {
        if (!in_array('mysql', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_mysql is not installed.');
        }

        $root = dirname(__DIR__, 5);
        $dir = sys_get_temp_dir() . '/register-db-outage-' . bin2hex(random_bytes(6));
        mkdir($dir . '/_include', 0700, true);
        $fixture = realpath($dir);
        self::assertIsString($fixture);
        $server = null;
        try {
            foreach (['index.php', '_include/common.php', '_include/setup.php', '_include/early-page-cache.php'] as $file) {
                copy($root . '/' . $file, $fixture . '/' . $file);
            }

            foreach (['_vendor', '_lang', '_include/src', '_include/views'] as $path) {
                symlink($root . '/' . $path, $fixture . '/' . $path);
            }

            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($socket);
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            self::assertIsString($address);
            $config = [
                'database' => ['type' => 'mysql', 'host' => 'localhost', 'user' => 'fixture', 'password' => '',
                    'name' => 'fixture', 'prefix' => ''],
                'http' => ['base_url' => 'http://' . $address, 'base_path' => '', 'url_prefix' => ''],
                'files' => ['cache_dir' => $fixture . '/_cache/'],
                'backups' => ['enabled' => false],
            ];
            file_put_contents($fixture . '/' . register_get_config_filename(), '<?php return ' . var_export($config, true) . ';');
            $cache = new EarlyPageCache($fixture . '/_cache', $fixture);
            $cache->publishLocation(EarlyPageCache::sourceStamp($fixture));
            self::assertTrue($cache->store(
                ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => $address, 'REQUEST_URI' => '/example'],
                ['content-type' => ['text/html'], 'x-register-page-cache' => ['hit'], 'x-register-offline-cache' => ['public']],
                'known public body', contentId: 'post:7', now: time() - 86_410,
            ));

            $environment = getenv();
            unset($environment['PHP_CLI_SERVER_WORKERS']);
            $server = proc_open([PHP_BINARY, '-d', 'pdo_mysql.default_socket=' . $fixture . '/absent.sock',
                '-S', $address, '-t', $fixture, $fixture . '/index.php'], [
                    0 => ['pipe', 'r'], 1 => ['file', $fixture . '/http.log', 'a'], 2 => ['file', $fixture . '/http.log', 'a'],
                ], $pipes, $fixture, $environment);
            self::assertIsResource($server);
            fclose($pipes[0]);
            for ($i = 0; $i < 100; ++$i) {
                $client = register_call_without_warnings(static fn() => stream_socket_client('tcp://' . $address, timeout: 0.02));
                if (is_resource($client)) {
                    fclose($client);
                    break;
                }

                usleep(20_000);
            }

            [$headers, $body] = $this->request($address);
            self::assertStringContainsString(' 200 ', $headers, $headers . $body . (string)file_get_contents($fixture . '/http.log'));
            self::assertStringContainsString('x-register-early-cache: fallback', $headers);
            self::assertStringContainsString('no-store', $headers);
            self::assertStringNotContainsString('x-register-offline-cache:', $headers);
            self::assertSame('known public body', $body);
            [$headers, $body] = $this->request($address, 'HEAD');
            self::assertStringContainsString(' 200 ', $headers);
            self::assertSame('', $body);

            foreach (['Cookie: session=private', 'Authorization: Bearer private', 'Cache-Control: no-cache', ''] as $header) {
                if ($header === '') {
                    $cache->invalidate();
                }

                [$headers, $body] = $this->request($address, 'GET', $header);
                self::assertStringContainsString(' 503 ', $headers, $headers . $body);
                self::assertStringContainsString('retry-after: 10', $headers);
                self::assertStringContainsString('no-store', $headers);
                self::assertStringContainsString('x-register-incident:', $headers);
                self::assertStringNotContainsString('known public body', $body);
                self::assertStringNotContainsString('SQLSTATE', $body);
            }

            [$headers, $body] = $this->request($address, 'HEAD');
            self::assertStringContainsString(' 503 ', $headers);
            self::assertSame('', $body);
            $spool = new ContentViewSpool($fixture . '/_cache/content-view-spool', minimumSegmentAge: 0);
            self::assertSame(1, $spool->sealDue(time() + 1));
            $views = $spool->readSegment($spool->sealedSegments()[0])['increments'];
            self::assertCount(1, $views);
            self::assertSame(1, $views[0]->views);
            self::assertSame('post:7', (string)$views[0]->contentId);
        } finally {
            if (is_resource($server)) {
                proc_terminate($server);
                proc_close($server);
            }

            (new Filesystem())->remove($fixture);
        }
    }

    /** @return array{string,string} */
    private function request(string $address, string $method = 'GET', string $header = ''): array
    {
        $stream = fopen('http://' . $address . '/example', 'rb', false, stream_context_create(['http' => [
            'method' => $method, 'header' => $header, 'ignore_errors' => true, 'timeout' => 5, 'follow_location' => 0,
        ]]));
        self::assertIsResource($stream);
        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $content = stream_get_contents($stream);
        fclose($stream);
        self::assertIsString($content);
        return [strtolower(implode("\n", $headers)), $content];
    }
}
