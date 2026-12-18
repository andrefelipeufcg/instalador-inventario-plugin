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
            $tags = [];
            foreach ($DB->request(['FROM' => self::PERMISSIONS, 'WHERE' => ['profiles_id' => $profilesId]]) as $row) {
                $tags[] = $row['tag'];
            }
            if ($tags === []) {
                return [];
            }
            $where['tag'] = $tags;
        }
        $blocks = [];
        foreach ($DB->request([
            'FROM' => self::BLOCKS,
            'WHERE' => $where,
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
