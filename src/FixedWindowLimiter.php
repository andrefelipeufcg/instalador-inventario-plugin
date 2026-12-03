<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

final class FixedWindowLimiter
{
    public function __construct(private readonly CounterStore $counters) {}

    public function allow(string $bucket, string $subject, int $limit, int $windowSeconds, int $now): bool
    {
        $start = intdiv($now, $windowSeconds) * $windowSeconds;

        return $this->counters->increment($bucket, $subject, $start) <= $limit;
    }
}
