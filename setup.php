<?php

use Glpi\Http\SessionManager;
use Glpi\Plugin\Hooks;
use GlpiPlugin\Instaladorinventarioplugin\ComputerTab;

define('PLUGIN_INSTALADORINVENTARIOPLUGIN_VERSION', '1.1.1');
define('PLUGIN_INSTALADORINVENTARIOPLUGIN_MIN_GLPI_VERSION', '11.0.0');
define('PLUGIN_INSTALADORINVENTARIOPLUGIN_MAX_GLPI_VERSION', '12.0.99');

function plugin_init_instaladorinventarioplugin(): void
{
    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS['csrf_compliant']['instaladorinventarioplugin'] = true;
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['instaladorinventarioplugin'] = 'front/config.php';
    $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['instaladorinventarioplugin'] = 'plugin_instaladorinventarioplugin_redefine_menus';
    Plugin::registerClass(ComputerTab::class, ['addtabon' => ['Computer']]);
    // Rotas do instalador: sem sessão e sem token CSRF (cliente que não é navegador); a autenticação é a chave do dispositivo.
    SessionManager::registerPluginStatelessPath('instaladorinventarioplugin', '#^/api/#');
}

function plugin_version_instaladorinventarioplugin(): array
{
    return [
        'name' => 'Instalador de inventário',
        'version' => PLUGIN_INSTALADORINVENTARIOPLUGIN_VERSION,
        'author' => 'andrefelipeufcg',
        'license' => 'GPLv3+',
        'homepage' => 'https://github.com/andrefelipeufcg/instalador-inventario-plugin',
        'requirements' => ['glpi' => [
            'min' => PLUGIN_INSTALADORINVENTARIOPLUGIN_MIN_GLPI_VERSION,
            'max' => PLUGIN_INSTALADORINVENTARIOPLUGIN_MAX_GLPI_VERSION,
        ]],
    ];
}

function plugin_instaladorinventarioplugin_check_prerequisites(): bool
{
    return PHP_VERSION_ID >= 80200 && extension_loaded('openssl') && extension_loaded('json');
}

function plugin_instaladorinventarioplugin_check_config(bool $verbose = false): bool
{
    return plugin_instaladorinventarioplugin_check_prerequisites();
}
