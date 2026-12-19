<?php
/**
 * @copyright 2025 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace acceptance;

use AcceptanceTester;
use Codeception\Example;
use Register\Core\HttpClient\HttpClient;
use Register\Core\HttpClient\HttpClientException;

/**
 * @group http
 */
class HttpClientCest
{
    /**
     * @dataProvider requestConfigProvider
     * @throws HttpClientException
     */
    public function testRequest(AcceptanceTester $I, Example $example): void
    {
        $client = new HttpClient(preferredTransport: $example['transport']);

        if (isset($example['exception'])) {
            $I->expectThrowable(new HttpClientException($example['exception']), function () use ($client, $example): void {
                $client->request($example['method'], $example['file'], [], $example['request_body'] ?? null);
            });
        } else {
            $response = $client->request($example['method'], $example['file'], [], $example['request_body'] ?? null);
            $I->assertEquals($example['code'], $response->statusCode);
            $I->assertEquals($example['body'], $response->content);
            if (isset($example['error'])) {
                $I->assertEquals($example['error'], $response->error);
            }
        }
    }

    /** @return list<array<string, mixed>> */
    protected function requestConfigProvider(): array
    {
        $cases     = [];
        $urlPrefix = 'http://localhost:8881/_tests/_resources/http_client_mocks/';
        foreach ([HttpClient::TRANSPORT_CURL, HttpClient::TRANSPORT_FSOCKOPEN, HttpClient::TRANSPORT_FILE_GET_CONTENTS] as $transport) {
            foreach ([
                         ['method' => 'POST', 'code' => 200, 'file' => $urlPrefix . 'mirror.php', 'request_body' => 'some_input', 'body' => 'some_input',],
                         ['method' => 'HEAD', 'code' => 200, 'file' => $urlPrefix . '200.php', 'body' => '',],
                         ['method' => 'GET', 'code' => 200, 'file' => $urlPrefix . '200.php', 'body' => 'Success!',],
                         ['method' => 'GET', 'code' => 200, 'file' => $urlPrefix . '302.php', 'body' => 'Redirected!',],
                         ['method' => 'GET', 'code' => 200, 'file' => $urlPrefix . 'multiredirect.php?redirects=10', 'body' => 'Redirected!',],
                         ['method' => 'GET', 'code' => 0, 'file' => $urlPrefix . 'multiredirect.php?redirects=11', 'exception' => 'Too many redirects'],
                         ['method' => 'GET', 'code' => 404, 'file' => $urlPrefix . '404.php', 'body' => 'Not found!',],
                         ['method' => 'GET', 'code' => 500, 'file' => $urlPrefix . '500.php', 'body' => 'Internal Server Error!',],
                         ['method' => 'GET', 'code' => 0, 'file' => '/', 'exception' => 'Invalid URL: /',],
                     ] as $example) {
                $cases[] = ['transport' => $transport, ...$example];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider transportProvider
     * @throws HttpClientException
     * @throws \JsonException
     */
    public function testPost(AcceptanceTester $I, Example $example): void
    {
        $client   = new HttpClient(preferredTransport: $example['transport']);
        $data     = [
            'var1'     => 'val1',
            'var3'     => ['a', 'b', 'c'],
            'var5'     => ['a' => '1', 'b' => '2', 'c' => '3'],
            'var6'     => ['a' => ['a' => '1', 'b' => '2', 'c' => '3'], 'b' => ['a' => '1', 'b' => '2', 'c' => '3'], 'c' => ['a' => '1', 'b' => '2', 'c' => '3']],
            'int_var'  => 123,
            'bool_var' => true,
        ];
        $response = $client->postJson('http://localhost:8881/_tests/_resources/http_client_mocks/post_only.php', $data);
        $I->assertEquals(400, $response->statusCode);

        $response = $client->post('http://localhost:8881/_tests/_resources/http_client_mocks/post_only.php', $data);
        $I->assertEquals(200, $response->statusCode);
        $expected             = $data;
        $expected['bool_var'] = '1'; // boolean is converted to string during request
        $expected['int_var']  = (string)$expected['int_var']; // int is converted to string during request
        $I->assertEquals(json_encode($expected, JSON_THROW_ON_ERROR), $response->content);
    }

    /**
     * @dataProvider transportProvider
     * @throws HttpClientException
     * @throws \JsonException
     */
    public function testPostJson(AcceptanceTester $I, Example $example): void
    {
        $client   = new HttpClient(preferredTransport: $example['transport']);
        $data     = [
            'var1'     => 'val1',
            'var3'     => ['a', 'b', 'c'],
            'var4'     => ['a' => 1, 'b' => 2.718281828, 'c' => true],
            'var5'     => ['a' => '1', 'b' => '2', 'c' => '3'],
            'var6'     => ['a' => ['a' => '1', 'b' => '2', 'c' => '3'], 'b' => ['a' => '1', 'b' => '2', 'c' => '3'], 'c' => ['a' => '1', 'b' => '2', 'c' => '3']],
            'int_var'  => 123,
            'bool_var' => true,
        ];
        $response = $client->post('http://localhost:8881/_tests/_resources/http_client_mocks/json_only.php', $data);
        $I->assertEquals(400, $response->statusCode);

        $response = $client->postJson('http://localhost:8881/_tests/_resources/http_client_mocks/json_only.php', $data);
        $I->assertEquals(200, $response->statusCode);
        $I->assertEquals(json_encode($data, JSON_THROW_ON_ERROR), $response->content);
    }

    /**
     * @dataProvider transportProvider
     * @throws HttpClientException
     */
    public function testHeaders(AcceptanceTester $I, Example $example): void
    {
        $client = new HttpClient(preferredTransport: $example['transport']);

        $response = $client->request('GET', 'http://localhost:8881/_tests/_resources/http_client_mocks/200.php', [
            'X-Test' => 'Some test',
        ]);
        $I->assertEquals(200, $response->statusCode);
        $I->assertEquals('Some test', $response->getHeader('X-Test'));
        $I->assertEquals('Some test', $response->getHeader('x-test'));
        $I->assertEquals('Some test', $response->getHeader('X-TEST-2'));
    }

    /**
     * @dataProvider transportProvider
     * @throws HttpClientException
     */
    public function testRedirectsCanBeDisabled(AcceptanceTester $I, Example $example): void
    {
        $client = new HttpClient(preferredTransport: $example['transport']);

        $response = $client->request(
            'GET',
            'http://localhost:8881/_tests/_resources/http_client_mocks/302.php',
            options: [HttpClient::FOLLOW_REDIRECTS => false],
        );

        $I->assertEquals(302, $response->statusCode);
    }

    /**
     * @dataProvider transportProvider
     * @throws HttpClientException
     */
    public function testResponseBodyCanBeBounded(AcceptanceTester $I, Example $example): void
    {
        $client = new HttpClient(preferredTransport: $example['transport']);

        $response = $client->request(
            'GET',
            'http://localhost:8881/_tests/_resources/http_client_mocks/200.php',
            options: [HttpClient::MAX_RESPONSE_BYTES => 4],
        );

        $I->assertEquals(200, $response->statusCode);
        $I->assertEquals('Succ', $response->content);
    }

    /**
     * @dataProvider pinnedTransportProvider
     * @throws HttpClientException
     */
    public function testConnectsToAPinnedAddressWithoutChangingTheHttpHost(AcceptanceTester $I, Example $example): void
    {
        $client = new HttpClient(preferredTransport: $example['transport']);

        $response = $client->request(
            'GET',
            'http://pinning.invalid:8881/_tests/_resources/http_client_mocks/200.php',
            options: [
                HttpClient::FOLLOW_REDIRECTS => false,
                HttpClient::RESOLVE_IP       => '127.0.0.1',
            ],
        );

        $I->assertEquals(200, $response->statusCode);
        $I->assertEquals('Success!', $response->content);
    }

    public function testPinnedAddressRequiresRedirectsToBeDisabled(AcceptanceTester $I): void
    {
        $client = new HttpClient(preferredTransport: HttpClient::TRANSPORT_CURL);

        $I->expectThrowable(
            new \InvalidArgumentException('Pinned DNS resolution requires redirects to be disabled.'),
            static fn(): \Register\Core\HttpClient\HttpResponse => $client->request(
                'GET',
                'http://pinning.invalid/',
                options: [HttpClient::RESOLVE_IP => '127.0.0.1'],
            ),
        );
    }

    /**
     * @dataProvider transportProvider
     * @throws HttpClientException
     */
    public function testSensitiveHeadersAreRemovedOnCrossOriginRedirect(AcceptanceTester $I, Example $example): void
    {
        $client = new HttpClient(preferredTransport: $example['transport']);

        $response = $client->request(
            'GET',
            'http://localhost:8881/_tests/_resources/http_client_mocks/cross_origin_redirect.php',
            [
                'Authorization' => 'Bearer secret',
                'Cookie'        => 'secret=value',
                'X-Test'        => 'kept',
            ],
        );

        if (!\is_string($response->content)) {
            throw new \RuntimeException('Redirected response unexpectedly has no body.');
        }

        $I->assertEquals(
            ['authorization' => null, 'cookie' => null, 'x_test' => 'kept'],
            json_decode($response->content, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @dataProvider transportProvider
     */
    public function testHostResolveError(AcceptanceTester $I, Example $example): void
    {
        $client = new HttpClient(preferredTransport: $example['transport']);

        $e = null;
        try {
            $client->request(
                'GET',
                'http://this-domain-should-not-exist-12345.test',
                options: [
                    HttpClient::CONNECT_TIMEOUT_MILLISECONDS => 750,
                    HttpClient::TOTAL_TIMEOUT_MILLISECONDS   => 1_500,
                ],
            );
        } catch (HttpClientException $httpClientException) {
            $e = $httpClientException;
        }

        if (!$e instanceof HttpClientException) {
            throw new \RuntimeException('The request unexpectedly succeeded.');
        }

        // A resolver that returns NXDOMAIN is a host-resolution failure. If the CI resolver does
        // not answer before the hard request deadline, cURL and PHP can only report a timeout.
        // Both are correct classifications; relying on an external DNS response made this test flaky.
        $I->assertContains($e->reason, [
            HttpClientException::REASON_HOST_RESOLVE_FAILURE,
            HttpClientException::REASON_TIMEOUT,
        ]);
    }

    /**
     * @dataProvider transportProvider
     */
    public function testConnectTimeout(AcceptanceTester $I, Example $example): void
    {
        $client = new HttpClient(preferredTransport: $example['transport']);

        // A listening socket with no TLS response stalls connection setup on loopback.
        // On some networks a proxy accepts TCP to TEST-NET and stalls the read instead.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        if ($server === false) {
            throw new \RuntimeException('Could not start the silent TLS endpoint.');
        }

        $address = stream_socket_get_name($server, false);
        $I->assertIsString($address);
        // The PHP URL wrapper only exposes a single stream timeout.
        $options = $example['transport'] === HttpClient::TRANSPORT_FILE_GET_CONTENTS
            ? [HttpClient::READ_TIMEOUT => 1]
            : [HttpClient::CONNECT_TIMEOUT => 1];
        $started = hrtime(true);
        try {
            $client->request('GET', 'https://' . $address, options: $options);
            throw new \RuntimeException('The request unexpectedly succeeded.');
        } catch (HttpClientException $exception) {
            $I->assertSame(HttpClientException::REASON_TIMEOUT, $exception->reason);
            $I->assertLessThan(1.5, (hrtime(true) - $started) / 1e9);
        } finally {
            fclose($server);
        }
    }

    /**
     * @dataProvider transportProvider
     */
    public function testReadTimeout(AcceptanceTester $I, Example $example): void
    {
        $client = new HttpClient(preferredTransport: $example['transport']);
        $now = microtime(true);
        $e = null;
        try {
            $client->request(
                'GET',
                'http://localhost:8881/_tests/_resources/http_client_mocks/sleep.php?time=2',
                options: [HttpClient::READ_TIMEOUT => 1, HttpClient::CONNECT_TIMEOUT => 1],
            );
        } catch (HttpClientException $httpClientException) {
            $e = $httpClientException;
        }

        if (!$e instanceof HttpClientException) {
            throw new \RuntimeException('The request unexpectedly succeeded.');
        }

        $I->assertEquals(HttpClientException::REASON_TIMEOUT, $e->reason);
        // Curl total timeout is set to connect+read = 2
        $I->assertLessThan(2.5, microtime(true) - $now);
    }

    /** @return list<array{transport: string}> */
    protected function transportProvider(): array
    {
        $cases = [];
        foreach ([HttpClient::TRANSPORT_CURL, HttpClient::TRANSPORT_FSOCKOPEN, HttpClient::TRANSPORT_FILE_GET_CONTENTS] as $transport) {
            $cases[] = ['transport' => $transport];
        }

        return $cases;
    }

    /** @return list<array{transport: string}> */
    protected function pinnedTransportProvider(): array
    {
        return [
            ['transport' => HttpClient::TRANSPORT_CURL],
            ['transport' => HttpClient::TRANSPORT_FSOCKOPEN],
        ];
    }
}
