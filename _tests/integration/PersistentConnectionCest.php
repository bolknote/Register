<?php

declare(strict_types = 1);

namespace integration;

use Register\Core\Pdo\PDO;

/** @group db */
final class PersistentConnectionCest
{
    public function mysqlReusesConnectionsOnlyWhenEnabled(\IntegrationTester $I, \Codeception\Scenario $scenario): void
    {
        $default = $I->grabService(\PDO::class);
        if ($default->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            $scenario->skip('MySQL and MariaDB expose the session ID through CONNECTION_ID().');
            return;
        }

        $I->assertFalse((bool)$default->getAttribute(\PDO::ATTR_PERSISTENT));
        $firstId = $this->connectionId($I, true);
        $I->assertNotSame($firstId, $this->connectionId($I, false));
        $I->assertSame($firstId, $this->connectionId($I, true));
    }

    private function connectionId(\IntegrationTester $I, bool $persistent): int
    {
        $pdo = $I->createApplication(['p_connect' => $persistent])->container->get(\PDO::class);
        $I->assertInstanceOf(PDO::class, $pdo);
        $I->assertFalse($pdo->isConnected());

        $statement = $pdo->prepare('SELECT CONNECTION_ID()');
        $I->assertNotFalse($statement);
        $statement->execute();
        $id = (int)$statement->fetchColumn();
        $statement->closeCursor();
        $I->assertGreaterThan(0, $id);
        $I->assertSame($persistent, (bool)$pdo->getAttribute(\PDO::ATTR_PERSISTENT));
        $I->assertSame(['PDO connect', 'SELECT CONNECTION_ID()'], array_column($pdo->getQueryLog(), 'template'));

        return $id;
    }
}
