<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

final class FixedWindowLimiter
{
    public function __construct(private readonly CounterStore $counters) {}

    /** IPv6 é agrupado pelo prefixo /64; IPv4 é mantido, e a forma mapeada em IPv6 vira IPv4. */
    public static function network(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? '' : (string) inet_pton($ip);
        if ($packed === '') {
            return $ip;
        }
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /** Segundos até o início da próxima janela. */
    public static function retryAfter(int $windowSeconds, int $now): int
    {
        return $windowSeconds - $now % $windowSeconds;
    }

    public function allow(string $bucket, string $subject, int $limit, int $windowSeconds, int $now): bool
    {
        $start = intdiv($now, $windowSeconds) * $windowSeconds;

        return $this->counters->increment($bucket, $subject, $start) <= $limit;
    }
}
