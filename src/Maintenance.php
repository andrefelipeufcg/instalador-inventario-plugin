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
        (new DbRequestStore())->purgeExpired($now - PairingService::RETENTION);
        (new DbCounterStore())->purgeBefore($now - 86400);

        return 1;
    }
}
