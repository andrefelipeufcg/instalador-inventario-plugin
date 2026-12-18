<?php

use GlpiPlugin\Instaladorinventarioplugin\Controller\ApprovalController;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbPolicy;
use GlpiPlugin\Instaladorinventarioplugin\Limits;
use GlpiPlugin\Instaladorinventarioplugin\Maintenance;
use GlpiPlugin\Instaladorinventarioplugin\Settings;

function plugin_instaladorinventarioplugin_redefine_menus(array $menu): array
{
    $profileId = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
    if ($profileId < 1 || Session::getCurrentInterface() !== 'central' || (new DbPolicy())->blocksFor($profileId) === []) {
        return $menu;
    }

    // Use a visible section where possible without granting any GLPI rights.
    $section = 'plugins';
    foreach (['config', 'tools', 'helpdesk', 'assets'] as $candidate) {
        $group = $menu[$candidate] ?? [];
        if (($group['display'] ?? true) === false) {
            continue;
        }
        if (isset($group['default']) || array_filter($group['content'] ?? [], static fn ($item) => isset($item['page']))) {
            $section = $candidate;
            break;
        }
    }

    $menu[$section] ??= ['title' => __('Plugins'), 'icon' => 'ti ti-puzzle'];
    $menu[$section]['content']['instaladorinventarioplugin'] = [
        'title' => 'Instalador do inventário',
        'page' => '/plugins/instaladorinventarioplugin' . ApprovalController::PATH,
        'icon' => 'ti ti-device-desktop',
    ];

    return $menu;
}

function plugin_instaladorinventarioplugin_install(): bool
{
    global $DB;
    $charset = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $options = "ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC";

    // Aditivo e idempotente; a chave do dispositivo nunca é gravada, só o hash.
    $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_instaladorinventarioplugin_requests` (
        `id` int unsigned NOT NULL AUTO_INCREMENT,
        `device_hash` char(64) NOT NULL,
        `code` char(10) NOT NULL,
        `machine` varchar(64) NOT NULL,
        `ip` varchar(45) NOT NULL DEFAULT '',
        `origin` varchar(64) NOT NULL DEFAULT '',
        `created` int unsigned NOT NULL DEFAULT 0,
        `expires` int unsigned NOT NULL,
        `tag` varchar(64) DEFAULT NULL,
        `users_id` int unsigned DEFAULT NULL,
        `profiles_id` int unsigned DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `device_hash` (`device_hash`),
        UNIQUE KEY `code` (`code`),
        KEY `expires` (`expires`),
        KEY `origin_expires` (`origin`, `expires`)
    ) $options");
    $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_instaladorinventarioplugin_blocks` (
        `id` int unsigned NOT NULL AUTO_INCREMENT,
        `tag` varchar(64) NOT NULL,
        `label` varchar(255) NOT NULL,
        `area` varchar(64) NOT NULL,
        `area_label` varchar(255) NOT NULL,
        `oauthclients_identifier` varchar(255) NOT NULL,
        `entities_id` int unsigned DEFAULT NULL,
        `locations_id` int unsigned DEFAULT NULL,
        `is_active` tinyint NOT NULL DEFAULT 1,
        PRIMARY KEY (`id`),
        UNIQUE KEY `tag` (`tag`),
        KEY `area` (`area`)
    ) $options");
    $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_instaladorinventarioplugin_permissions` (
        `id` int unsigned NOT NULL AUTO_INCREMENT,
        `profiles_id` int unsigned NOT NULL,
        `tag` varchar(64) NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `profile_tag` (`profiles_id`, `tag`),
        KEY `tag` (`tag`)
    ) $options");
    $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_instaladorinventarioplugin_hits` (
        `bucket` varchar(32) NOT NULL,
        `subject` varchar(64) NOT NULL,
        `window_start` int unsigned NOT NULL,
        `hits` int unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (`bucket`, `subject`, `window_start`),
        KEY `window_start` (`window_start`)
    ) $options");

    // Atualização de instalações anteriores: acrescenta as colunas sem tocar nas linhas existentes.
    $requests = 'glpi_plugin_instaladorinventarioplugin_requests';
    $migration = new Migration(PLUGIN_INSTALADORINVENTARIOPLUGIN_VERSION);
    $migration->addField($requests, 'origin', "varchar(64) NOT NULL DEFAULT ''", ['after' => 'ip']);
    $migration->addField($requests, 'created', 'int unsigned NOT NULL DEFAULT 0', ['after' => 'origin']);
    $migration->addKey($requests, ['origin', 'expires'], 'origin_expires');
    $migration->addField(DbPolicy::BLOCKS, 'entities_id', 'int unsigned DEFAULT NULL', ['after' => 'oauthclients_identifier']);
    $migration->addField(DbPolicy::BLOCKS, 'locations_id', 'int unsigned DEFAULT NULL', ['after' => 'entities_id']);
    $migration->executeMigration();

    if (Config::getConfigurationValues(Settings::CONTEXT) === []) {
        Config::setConfigurationValues(Settings::CONTEXT, ['enabled' => 0, 'server_url' => '']);
    }
    // Grava os padrões que faltam; valores já ajustados são mantidos na atualização.
    Config::setConfigurationValues(Settings::CONTEXT, array_diff_key(Limits::defaults(), Config::getConfigurationValues(Settings::CONTEXT)));
    CronTask::register(Maintenance::class, 'purge', 3600, ['mode' => CronTask::MODE_EXTERNAL]);

    return true;
}

function plugin_instaladorinventarioplugin_uninstall(): bool
{
    global $DB;
    $DB->doQuery('DROP TABLE IF EXISTS `glpi_plugin_instaladorinventarioplugin_requests`');
    $DB->doQuery('DROP TABLE IF EXISTS `glpi_plugin_instaladorinventarioplugin_hits`');
    CronTask::unregister('instaladorinventarioplugin');
    Session::addMessageAfterRedirect(
        'Instalador de inventário: solicitações pendentes removidas; blocos, permissões e configuração foram preservados.',
        true,
        WARNING
    );

    return true;
}
