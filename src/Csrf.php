<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

/** Token próprio para formulários do plugin, independente da versão do GLPI. */
final class Csrf
{
    private const KEY = 'plugin_instaladorinventarioplugin_csrf';

    public static function token(): string
    {
        if (empty($_SESSION[self::KEY])) {
            $_SESSION[self::KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::KEY];
    }

    public static function valid(?string $submitted): bool
    {
        return !empty($_SESSION[self::KEY]) && is_string($submitted) && hash_equals($_SESSION[self::KEY], $submitted);
    }

    /** Token nativo do GLPI nas versões que ainda o exigem em formulários (vazio nas demais). */
    public static function glpiToken(): string
    {
        return method_exists(\Session::class, 'getNewCSRFToken') ? (string) \Session::getNewCSRFToken() : '';
    }
}
