<?php

use Glpi\Http\SessionManager;
use Glpi\Plugin\Hooks;
use GlpiPlugin\Instaladorinventarioplugin\ComputerTab;
use GlpiPlugin\Instaladorinventarioplugin\InventoryGate;

define('PLUGIN_INSTALADORINVENTARIOPLUGIN_VERSION', '1.2.3');
define('PLUGIN_INSTALADORINVENTARIOPLUGIN_MIN_GLPI_VERSION', '11.0.0');
define('PLUGIN_INSTALADORINVENTARIOPLUGIN_MAX_GLPI_VERSION', '12.0.99');

function plugin_init_instaladorinventarioplugin(): void
{
    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS['csrf_compliant']['instaladorinventarioplugin'] = true;
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['instaladorinventarioplugin'] = 'front/config.php';
    $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['instaladorinventarioplugin'] = 'plugin_instaladorinventarioplugin_redefine_menus';
    // O GLPI procura o gancho pelo tipo do dado: JSON dos agentes atuais ou XML dos antigos.
    $PLUGIN_HOOKS[Hooks::PRE_INVENTORY]['instaladorinventarioplugin'] = array_fill_keys([stdClass::class, SimpleXMLElement::class], [InventoryGate::class, 'before']);
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['instaladorinventarioplugin'] = $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['instaladorinventarioplugin'] = [Computer::class => [InventoryGate::class, 'saving']];
    $PLUGIN_HOOKS[Hooks::POST_INVENTORY]['instaladorinventarioplugin'] = [InventoryGate::class, 'after'];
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
