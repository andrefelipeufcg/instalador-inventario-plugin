<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

final class Settings
{
    public const CONTEXT = 'plugin:instaladorinventarioplugin';

    /** Interruptor das rotas públicas; desligado por padrão. */
    public static function enabled(): bool
    {
        return (int) (\Config::getConfigurationValues(self::CONTEXT)['enabled'] ?? 0) === 1;
    }

    /** Recusar o computador novo sem aprovação; desligado por padrão, só registra no log. */
    public static function refusesUnapproved(): bool
    {
        return (int) (\Config::getConfigurationValues(self::CONTEXT)['refuse_unapproved'] ?? 0) === 1;
    }

    /** URL de inventário entregue aos computadores; padrão: a do próprio GLPI. */
    public static function inventoryUrl(): string
    {
        global $CFG_GLPI;
        $configured = trim((string) (\Config::getConfigurationValues(self::CONTEXT)['server_url'] ?? ''));

        return $configured !== '' ? $configured : rtrim((string) $CFG_GLPI['url_base'], '/') . '/front/inventory.php';
    }

    public static function webPath(string $suffix): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/instaladorinventarioplugin' . $suffix;
    }

    public static function save(bool $enabled, string $serverUrl, bool $refuseUnapproved): void
    {
        \Config::setConfigurationValues(self::CONTEXT, ['enabled' => $enabled ? 1 : 0, 'server_url' => $serverUrl, 'refuse_unapproved' => $refuseUnapproved ? 1 : 0]);
    }

    /** @return array<string,int> */
    public static function limits(): array
    {
        return Limits::from(\Config::getConfigurationValues(self::CONTEXT));
    }

    /** @param array<string,int> $limits valores já validados */
    public static function saveLimits(array $limits): void
    {
        \Config::setConfigurationValues(self::CONTEXT, $limits);
    }

    public static function isValidInventoryUrl(string $url): bool
    {
        $parts = parse_url($url);

        return $url === '' || (
            is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['query']) && !isset($parts['fragment'])
        );
    }
}
