<?php

declare(strict_types = 1);

namespace Register\Core\Pdo;

/** Only raised while opening MySQL, before any application SQL has run. */
final class ConnectionUnavailable extends \RuntimeException
{
    public function __construct(
        \PDOException $cause,
        public readonly int $attempts,
        public readonly float $seconds,
    ) {
        parent::__construct('MySQL connection unavailable.', (int)($cause->errorInfo[1] ?? $cause->getCode()), $cause);
    }
}
