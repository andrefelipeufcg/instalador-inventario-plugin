<?php

use GlpiPlugin\Instaladorinventarioplugin\Controller\ApprovalController;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbPolicy;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbRequestStore;
use GlpiPlugin\Instaladorinventarioplugin\Db\InventoryRules;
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
        `uuid` char(36) DEFAULT NULL,
        `ip` varchar(45) NOT NULL DEFAULT '',
        `origin` varchar(64) NOT NULL DEFAULT '',
        `created` int unsigned NOT NULL DEFAULT 0,
        `expires` int unsigned NOT NULL,
        `blocks_id` int unsigned DEFAULT NULL,
        `users_id` int unsigned DEFAULT NULL,
        `profiles_id` int unsigned DEFAULT NULL,
        `approved` int unsigned DEFAULT NULL,
        `delivered` int unsigned DEFAULT NULL,
        `computers_id` int unsigned DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `device_hash` (`device_hash`),
        UNIQUE KEY `code` (`code`),
        KEY `expires` (`expires`),
        KEY `origin_expires` (`origin`, `expires`),
        KEY `computers_id` (`computers_id`)
    ) $options");
    $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_instaladorinventarioplugin_blocks` (
        `id` int unsigned NOT NULL AUTO_INCREMENT,
        `area` varchar(255) NOT NULL,
        `label` varchar(255) NOT NULL,
        `oauthclients_identifier` varchar(255) NOT NULL,
        `entities_id` int unsigned DEFAULT NULL,
        `locations_id` int unsigned DEFAULT NULL,
        `legacy_tag` varchar(64) DEFAULT NULL,
        `is_active` tinyint NOT NULL DEFAULT 1,
        PRIMARY KEY (`id`),
        UNIQUE KEY `area_block` (`area`, `label`),
        KEY `legacy_tag` (`legacy_tag`)
    ) $options");
    $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_instaladorinventarioplugin_permissions` (
        `id` int unsigned NOT NULL AUTO_INCREMENT,
        `profiles_id` int unsigned NOT NULL,
        `blocks_id` int unsigned NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `profile_block` (`profiles_id`, `blocks_id`),
        KEY `blocks_id` (`blocks_id`)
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
    $migration->addField($requests, 'uuid', 'char(36) DEFAULT NULL', ['after' => 'machine']);
    $migration->addField($requests, 'origin', "varchar(64) NOT NULL DEFAULT ''", ['after' => 'ip']);
    $migration->addField($requests, 'created', 'int unsigned NOT NULL DEFAULT 0', ['after' => 'origin']);
    $migration->addKey($requests, ['origin', 'expires'], 'origin_expires');
    foreach (['approved', 'delivered', 'computers_id'] as $column) {
        $migration->addField($requests, $column, 'int unsigned DEFAULT NULL');
    }
    $migration->addKey($requests, 'computers_id');
    $migration->addField(DbPolicy::BLOCKS, 'entities_id', 'int unsigned DEFAULT NULL', ['after' => 'oauthclients_identifier']);
    $migration->addField(DbPolicy::BLOCKS, 'locations_id', 'int unsigned DEFAULT NULL', ['after' => 'entities_id']);
    $migration->executeMigration();
    plugin_instaladorinventarioplugin_migrate_block_ids($migration);

    if (Config::getConfigurationValues(Settings::CONTEXT) === []) {
        Config::setConfigurationValues(Settings::CONTEXT, ['enabled' => 0, 'server_url' => '']);
    }
    // Grava os padrões que faltam; valores já ajustados são mantidos na atualização.
    Config::setConfigurationValues(Settings::CONTEXT, array_diff_key(Limits::defaults(), Config::getConfigurationValues(Settings::CONTEXT)));
    CronTask::register(Maintenance::class, 'purge', 3600, ['mode' => CronTask::MODE_EXTERNAL]);

    return true;
}

/**
 * 1.2.0: blocos identificados pelo id. A etiqueta e a chave da área deixam de ser digitadas; a área passa
 * a ser o nome que o técnico vê. Cada passo só roda se a coluna antiga ainda existe (pode ser reexecutado),
 * e a desinstalação apaga só as solicitações, então cada tabela é tratada à parte.
 */
function plugin_instaladorinventarioplugin_migrate_block_ids(Migration $migration): void
{
    global $DB;
    $blocks = DbPolicy::BLOCKS;
    $oldBlocks = $DB->fieldExists($blocks, 'tag');

    // A etiqueta antiga e o id viram tags de inventário: uma etiqueta antiga numérica não pode ser o id de
    // outro bloco. Esse bloco ganha um id novo, e os próximos ids começam depois da maior etiqueta numérica.
    if ($oldBlocks) {
        $numeric = [];
        $next = 1;
        foreach ($DB->request(['SELECT' => ['id', 'tag'], 'FROM' => $blocks]) as $row) {
            $next = max($next, (int) $row['id'] + 1);
            if (DbPolicy::isIdTag((string) $row['tag'])) {
                $numeric[] = (int) $row['tag'];
                $next = max($next, (int) $row['tag'] + 1);
            }
        }
        foreach ($numeric as $tag) {
            $taken = $DB->request(['SELECT' => ['id', 'tag'], 'FROM' => $blocks, 'WHERE' => ['id' => $tag]])->current();
            if ($taken && (string) $taken['tag'] !== (string) $tag) {
                $DB->update($blocks, ['id' => $next], ['id' => $tag]);
                InventoryRules::sync($tag, [], '', '', []);
                $next++;
            }
        }
        if ($numeric !== []) {
            $DB->doQuery('ALTER TABLE `' . $blocks . '` AUTO_INCREMENT = ' . $next);
        }
    }

    // Etiqueta antiga => id do bloco: os computadores instalados antes continuam enviando essa etiqueta.
    $tagToId = [];
    foreach ($DB->request(['FROM' => $blocks]) as $row) {
        $tag = $oldBlocks ? $row['tag'] : ($row['legacy_tag'] ?? null);
        if ($tag !== null && $tag !== '') {
            $tagToId[$tag] = (int) $row['id'];
        }
    }

    foreach ([DbPolicy::PERMISSIONS => 'int unsigned NOT NULL DEFAULT 0', DbRequestStore::TABLE => 'int unsigned DEFAULT NULL'] as $table => $type) {
        if (!$DB->fieldExists($table, 'tag')) {
            continue;
        }
        $migration->addField($table, 'blocks_id', $type, ['after' => 'tag']);
        $migration->executeMigration();
        foreach ($tagToId as $tag => $id) {
            $DB->update($table, ['blocks_id' => $id], ['tag' => $tag]);
        }
        if ($table === DbPolicy::PERMISSIONS) {
            $DB->delete($table, ['blocks_id' => 0]);
            $migration->dropKey($table, 'profile_tag');
            $migration->dropKey($table, 'tag');
            $migration->addKey($table, ['profiles_id', 'blocks_id'], 'profile_block', 'UNIQUE');
            $migration->addKey($table, 'blocks_id');
        } else {
            // Aprovada para um bloco que já não existe: a entrega falharia de qualquer jeito.
            $DB->delete($table, ['NOT' => ['tag' => null], 'blocks_id' => null]);
        }
        $migration->dropField($table, 'tag');
        $migration->executeMigration();
    }

    if (!$oldBlocks) {
        return;
    }
    $migration->addField($blocks, 'legacy_tag', 'varchar(64) DEFAULT NULL', ['after' => 'locations_id']);
    $migration->changeField($blocks, 'area', 'area', 'varchar(255) NOT NULL');
    $migration->executeMigration();
    // A área passa a ser o nome mostrado ao técnico; com rótulos diferentes na mesma chave, vale o que a
    // tela de aprovação já mostrava (o do último bloco por etiqueta), para os blocos continuarem juntos.
    $rows = iterator_to_array($DB->request(['FROM' => $blocks, 'ORDER' => ['area', 'tag']]), false);
    $names = array_column($rows, 'area_label', 'area');
    foreach ($rows as $row) {
        $DB->update($blocks, ['area' => $names[$row['area']], 'legacy_tag' => $row['tag']], ['id' => $row['id']]);
    }
    // Área e bloco passam a ser únicos: um nome repetido ganha a etiqueta antiga entre parênteses.
    // O nome gerado também não pode repetir outro bloco; se repetir, ganha um número.
    foreach ($DB->request(['FROM' => $blocks, 'ORDER' => 'id']) as $row) {
        $exists = static fn (string $label, array $id): bool => count($DB->request(['SELECT' => ['id'], 'FROM' => $blocks, 'WHERE' => ['area' => $row['area'], 'label' => $label, 'id' => $id]])) > 0;
        if (!$exists($row['label'], ['<', $row['id']])) {
            continue;
        }
        for ($n = 1, $label = null; $label === null || $exists($label, ['<>', $row['id']]); $n++) {
            $suffix = ' (' . $row['tag'] . ($n > 1 ? ' ' . $n : '') . ')';
            $label = mb_substr($row['label'], 0, 255 - mb_strlen($suffix)) . $suffix;
        }
        $DB->update($blocks, ['label' => $label], ['id' => $row['id']]);
    }
    $migration->dropKey($blocks, 'tag');
    $migration->dropKey($blocks, 'area');
    $migration->dropField($blocks, 'tag');
    $migration->dropField($blocks, 'area_label');
    $migration->addKey($blocks, ['area', 'label'], 'area_block', 'UNIQUE');
    $migration->addKey($blocks, 'legacy_tag');
    $migration->executeMigration();

    // As regras comparavam só a etiqueta antiga; agora aceitam também o id, que os novos computadores recebem.
    foreach ($DB->request(['FROM' => $blocks]) as $row) {
        $rules = ['entities_id' => $row['entities_id'] === null ? null : (int) $row['entities_id'],
            'locations_id' => $row['locations_id'] === null ? null : (int) $row['locations_id']];
        if ($rules !== ['entities_id' => null, 'locations_id' => null]) {
            InventoryRules::sync((int) $row['id'], DbPolicy::agentTags($row), $row['area'], $row['label'], $rules);
        }
    }
}

function plugin_instaladorinventarioplugin_uninstall(): bool
{
    global $DB;
    $DB->doQuery('DROP TABLE IF EXISTS `glpi_plugin_instaladorinventarioplugin_requests`');
    $DB->doQuery('DROP TABLE IF EXISTS `glpi_plugin_instaladorinventarioplugin_hits`');
    CronTask::unregister('instaladorinventarioplugin');
    Session::addMessageAfterRedirect(
        'Instalador de inventário: solicitações e aprovações removidas; blocos, permissões e configuração foram preservados.',
        true,
        WARNING
    );

    return true;
}
