<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

use GlpiPlugin\Instaladorinventarioplugin\Db\DbCounterStore;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbPolicy;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbRequestStore;
use GlpiPlugin\Instaladorinventarioplugin\Db\OAuthClients;

final class Services
{
    public static function pairing(): PairingService
    {
        return new PairingService(new DbRequestStore(), new DbPolicy(), new OAuthClients(), Settings::inventoryUrl(), Settings::limits());
    }

    public static function limiter(): FixedWindowLimiter
    {
        return new FixedWindowLimiter(new DbCounterStore());
    }
}
