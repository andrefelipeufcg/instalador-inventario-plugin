<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

use GlpiPlugin\Instaladorinventarioplugin\Db\DbCounterStore;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbRequestStore;

final class Maintenance
{
    public static function cronInfo(string $name): array
    {
        return ['description' => 'Remove solicitações expiradas e contadores antigos'];
    }

    public static function cronPurge(\CronTask $task): int
    {
        $now = time();
        $store = new DbRequestStore();
        // A mesma trava da criação, que também limpa: cada solicitação expirada é registrada uma vez só.
        $store->exclusively(static fn () => $store->purgeExpired($now - PairingService::RETENTION));
        (new DbCounterStore())->purgeBefore($now - 86400);

        return 1;
    }
}
