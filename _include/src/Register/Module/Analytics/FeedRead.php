<?php

declare(strict_types = 1);

namespace Register\Module\Analytics;

/** Daily feed readership is independent of page views and browser sessions. */
final readonly class FeedRead
{
    public function __construct(
        public string $day,
        public string $channel,
        public string $fingerprint,
        public int $readers,
    ) {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1
            || preg_match('/^feed:[a-z0-9_-]{1,59}$/D', $channel) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1 || $readers < 0) {
            throw new \InvalidArgumentException('Invalid feed readership event.');
        }
    }

    public function record(AnalyticsRepository $repository): void
    {
        $repository->record($this->day, $this->channel, $this->fingerprint,
            uniqueWeight: $this->readers, countRepeatedHits: false);
    }

    /** @return array<string,int|string> */
    public function toArray(): array
    {
        return ['type' => 'feed_read', 'day' => $this->day, 'channel' => $this->channel,
            'fingerprint' => $this->fingerprint, 'readers' => $this->readers];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        if (!is_string($data['day'] ?? null) || !is_string($data['channel'] ?? null)
            || !is_string($data['fingerprint'] ?? null) || !is_int($data['readers'] ?? null)) {
            throw new \InvalidArgumentException('Incomplete feed readership event.');
        }

        return new self($data['day'], $data['channel'], $data['fingerprint'], $data['readers']);
    }
}
