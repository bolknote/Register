<?php

declare(strict_types = 1);

namespace Register\Core\Pdo;

/** Bounded retry for a busy MySQL listener. Never wrap setup callbacks or statements. */
final class ConnectionAttempts
{
    private int $attempts = 0;

    private ?int $error = null;

    private float $seconds = 0.0;

    private float $startedAt = 0.0;

    public function start(): void
    {
        $this->startedAt = (float)hrtime(true);
        $this->attempts = 1;
        $this->error = null;
    }

    /** @param \Closure(): void $open */
    public function retry(\PDOException $failure, bool $mysql, \Closure $open): void
    {
        $this->error = (int)($failure->errorInfo[1] ?? $failure->getCode());
        if ($mysql && $this->attempts === 1 && $this->error === 2002
            && str_contains($failure->getMessage(), 'Resource temporarily unavailable')) {
            usleep(random_int(50_000, 150_000));
            ++$this->attempts;
            try {
                $open();
                return;
            } catch (\PDOException $second) {
                $failure = $second;
                $this->error = (int)($failure->errorInfo[1] ?? $failure->getCode());
            }
        }

        $this->finish();
        if ($mysql && \in_array($this->error, [2002, 2003, 1040, 1203], true)) {
            throw new ConnectionUnavailable($failure, $this->attempts, $this->seconds);
        }

        throw $failure;
    }

    public function finish(): void
    {
        $this->seconds = ((float)hrtime(true) - $this->startedAt) / 1e9;
    }

    public function seconds(): float
    {
        return $this->seconds;
    }

    /** @return array{db_connect_attempts:int,db_connect_ms:float,db_connect_error:?int} */
    public function metrics(): array
    {
        return [
            'db_connect_attempts' => $this->attempts,
            'db_connect_ms' => round($this->seconds * 1000.0, 3),
            'db_connect_error' => $this->error,
        ];
    }
}
