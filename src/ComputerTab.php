<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbPolicy;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbRequestStore;

/** Aba do computador: bloco do instalador ligado à etiqueta que o agente enviou (o id do bloco ou a etiqueta anterior à 1.2.0). */
final class ComputerTab extends \CommonGLPI
{
    public function getTabNameForItem(\CommonGLPI $item, $withtemplate = 0)
    {
        return $item instanceof \Computer && self::blockFor($item) !== null ? self::createTabEntry('Instalador do inventário', 0, null, 'ti ti-device-desktop') : '';
    }

    public static function displayTabContentForItem(\CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        global $DB;
        $block = $item instanceof \Computer ? self::blockFor($item) : null;
        if ($block === null) {
            return false;
        }
        // Só o nome: o secret nunca sai do banco por aqui.
        $client = $DB->request([
            'SELECT' => ['name', 'allowed_ips'],
            'FROM' => 'glpi_oauthclients',
            'WHERE' => ['identifier' => $block['oauthclients_identifier']],
        ])->current();
        $approval = (new DbRequestStore())->approvalOf($item->getID());
        TemplateRenderer::getInstance()->display('@instaladorinventarioplugin/computer_tab.html.twig', [
            'block' => $block,
            'client_name' => $client['name'] ?? null,
            'client_ips' => $client['allowed_ips'] ?? null,
            'approval' => $approval,
            'approved_by' => $approval === null ? null : Audit::user((int) $approval['users_id']),
        ]);

        return true;
    }

    /** Bloco cuja etiqueta é a do agente mais recente do computador. */
    private static function blockFor(\Computer $computer): ?array
    {
        global $DB;
        $agent = $DB->request([
            'SELECT' => ['tag'],
            'FROM' => 'glpi_agents',
            'WHERE' => ['itemtype' => \Computer::class, 'items_id' => $computer->getID()],
            'ORDER' => 'last_contact DESC',
            'LIMIT' => 1,
        ])->current();
        if (empty($agent['tag'])) {
            return null;
        }

        $tag = (string) $agent['tag'];
        $match = ['legacy_tag' => $tag] + (DbPolicy::isIdTag($tag) ? ['id' => (int) $tag] : []);

        return $DB->request(['FROM' => DbPolicy::BLOCKS, 'WHERE' => ['OR' => $match], 'LIMIT' => 1])->current() ?: null;
    }
}
