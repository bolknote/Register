<?php

declare(strict_types = 1);

namespace unit\Cms\Pdo;

use PHPUnit\Framework\TestCase;
use Register\Core\Pdo\ConnectionAttempts;
use Register\Core\Pdo\ConnectionUnavailable;
use Register\Core\Pdo\PDO;

final class ConnectionAttemptsTest extends TestCase
{
    private const string BUSY = 'SQLSTATE[HY000] [2002] Resource temporarily unavailable';

    public function testOneBusyListenerRetryCanRecover(): void
    {
        $connection = new ConnectionAttempts();
        $connection->start();

        $calls = 0;
        $connection->retry(new \PDOException(self::BUSY, 2002), true, static function () use (&$calls): void {
            ++$calls;
        });
        $connection->finish();
        self::assertSame(1, $calls);
        self::assertSame(2, $connection->metrics()['db_connect_attempts']);
        self::assertSame(2002, $connection->metrics()['db_connect_error']);
        self::assertGreaterThanOrEqual(0.049, $connection->seconds());
    }

    public function testPersistentFailureStopsAfterOneRetry(): void
    {
        $connection = new ConnectionAttempts();
        $failure = new \PDOException(self::BUSY);
        $failure->errorInfo = ['HY000', 2002, 'Resource temporarily unavailable'];
        try {
            $connection->start();
            $connection->retry($failure, true, static fn() => throw $failure);
            self::fail('A failed second attempt must propagate.');
        } catch (ConnectionUnavailable $error) {
            self::assertSame($failure, $error->getPrevious());
            self::assertSame(2, $error->attempts);
            self::assertSame(2002, $error->getCode());
        }
    }

    public function testOtherDriversCredentialsAndRefusedConnectionsAreNeverRetried(): void
    {
        foreach ([
            [false, 2002, self::BUSY, \PDOException::class],
            [true, 1045, 'Access denied', \PDOException::class],
            [true, 2002, 'Connection refused', ConnectionUnavailable::class],
            [true, 1040, 'Too many connections', ConnectionUnavailable::class],
        ] as [$mysql, $code, $message, $expected]) {
            $connection = new ConnectionAttempts();
            try {
                $connection->start();
                $connection->retry(new \PDOException($message, $code), $mysql, static fn() => self::fail('Unexpected retry.'));
                self::fail('The failed connection must propagate.');
            } catch (\RuntimeException $error) {
                self::assertInstanceOf($expected, $error);
                self::assertSame(1, $connection->metrics()['db_connect_attempts']);
            }
        }
    }

    public function testTwoConsumersCannotStartTwoRetryLoopsOnTheSameRequest(): void
    {
        if (!\in_array('mysql', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_mysql is not installed.');
        }

        $pdo = new PDO('mysql:unix_socket=/nonexistent-register-test-directory/mysql.sock', lazy: true);
        self::assertSame(0, $pdo->connectionMetrics()['db_connect_attempts']);
        $first = null;
        for ($i = 0; $i < 2; ++$i) {
            try {
                $pdo->query('SELECT 1');
                self::fail('An unavailable socket must fail.');
            } catch (ConnectionUnavailable $failure) {
                $first ??= $failure;
                self::assertSame($first, $failure);
            }
        }

        self::assertSame(1, $pdo->connectionMetrics()['db_connect_attempts']);
        self::assertFalse($pdo->isConnected());
        self::assertFalse($pdo->inTransaction());
        self::assertSame([], $pdo->getQueryLog());
    }

    public function testBusyErrorFromSetupIsNotAConnectionRetry(): void
    {
        $pdo = new PDO('sqlite::memory:', lazy: true);
        $calls = 0;
        $pdo->addConnectionCallback(static function () use (&$calls): never {
            ++$calls;
            throw new \PDOException(self::BUSY, 2002);
        });
        for ($i = 0; $i < 2; ++$i) {
            try {
                $pdo->beginTransaction();
                self::fail('A setup error must propagate.');
            } catch (\PDOException $failure) {
                self::assertSame(2002, $failure->getCode());
            }
        }

        self::assertSame(1, $calls);
        self::assertSame(1, $pdo->connectionMetrics()['db_connect_attempts']);
        self::assertNull($pdo->connectionMetrics()['db_connect_error']);
        self::assertFalse($pdo->inTransaction());
    }
}
