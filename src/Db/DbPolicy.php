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
        $where = ['is_active' => 1];
        if (!in_array($profilesId, self::superAdminProfiles(), true)) {
            $ids = [];
            foreach ($DB->request(['FROM' => self::PERMISSIONS, 'WHERE' => ['profiles_id' => $profilesId]]) as $row) {
                $ids[] = (int) $row['blocks_id'];
            }
            if ($ids === []) {
                return [];
            }
            $where['id'] = $ids;
        }
        $blocks = [];
        foreach ($DB->request([
            'FROM' => self::BLOCKS,
            'WHERE' => $where,
            'ORDER' => ['area', 'label'],
        ]) as $row) {
            $blocks[(int) $row['id']] = [
                'label' => $row['label'],
                'area' => $row['area'],
                'client' => $row['oauthclients_identifier'],
            ];
        }

        return $blocks;
    }

    /**
     * Etiquetas que o agente envia para o bloco: o id e, em blocos criados antes da 1.2.0, a etiqueta
     * digitada na época (computadores instalados antes continuam com ela até serem reinstalados).
     *
     * @return list<string>
     */
    /** A tag que o instalador grava é o id em decimal, sem zeros à esquerda. */
    public static function isIdTag(string $tag): bool
    {
        return $tag !== '' && (string) (int) $tag === $tag;
    }

    public static function agentTags(array $block): array
    {
        return array_values(array_filter([(string) $block['id'], (string) ($block['legacy_tag'] ?? '')], 'strlen'));
    }

    /**
     * Perfis Super-Admin do GLPI (centrais que alteram perfis): autorizam todos os blocos, sem registro e sem como remover.
     * Já podem se dar qualquer direito, então isso não amplia privilégio.
     *
     * @return list<int>
     */
    public static function superAdminProfiles(): array
    {
        return array_map('intval', \Profile::getSuperAdminProfilesId());
    }

    public function userHasProfile(int $usersId, int $profilesId): bool
    {
        global $DB;

        return count($DB->request([
            'SELECT' => ['glpi_profiles_users.id'],
            'FROM' => 'glpi_profiles_users',
            'INNER JOIN' => ['glpi_users' => ['ON' => ['glpi_profiles_users' => 'users_id', 'glpi_users' => 'id']]],
            'WHERE' => [
                'glpi_profiles_users.users_id' => $usersId,
                'glpi_profiles_users.profiles_id' => $profilesId,
                'glpi_users.is_active' => 1,
                'glpi_users.is_deleted' => 0,
            ],
            'LIMIT' => 1,
        ])) === 1;
    }
}
