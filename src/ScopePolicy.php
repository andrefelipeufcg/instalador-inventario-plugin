<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

final class ScopePolicy
{
    /** Só clientes cujo único escopo é "inventory" podem ser entregues (exclui, por exemplo, o cliente do SSO). */
    public static function isInventoryOnly(?string $scopesJson): bool
    {
        if ($scopesJson === null) {
            return false;
        }
        $scopes = json_decode($scopesJson, true);

        return $scopes === ['inventory'];
    }
}
