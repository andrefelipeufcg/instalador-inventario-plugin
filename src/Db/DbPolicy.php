<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Db;

use GlpiPlugin\Instaladorinventarioplugin\AuthorizationPolicy;

final class DbPolicy implements AuthorizationPolicy
{
    public const BLOCKS = 'glpi_plugin_instaladorinventarioplugin_blocks';
    public const PERMISSIONS = 'glpi_plugin_instaladorinventarioplugin_permissions';

    public function blocksFor(int $profilesId): array
    {
        global $DB;
        $tags = [];
        foreach ($DB->request(['FROM' => self::PERMISSIONS, 'WHERE' => ['profiles_id' => $profilesId]]) as $row) {
            $tags[] = $row['tag'];
        }
        if ($tags === []) {
            return [];
        }
        $blocks = [];
        foreach ($DB->request([
            'FROM' => self::BLOCKS,
            'WHERE' => ['tag' => $tags, 'is_active' => 1],
            'ORDER' => ['area', 'tag'],
        ]) as $row) {
            $blocks[$row['tag']] = [
                'label' => $row['label'],
                'area' => $row['area'],
                'area_label' => $row['area_label'],
                'client' => $row['oauthclients_identifier'],
            ];
        }

        return $blocks;
    }
}
