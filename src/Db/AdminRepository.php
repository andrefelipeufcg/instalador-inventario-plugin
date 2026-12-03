<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Db;

/** Cadastro de blocos e permissões por perfil, usado pela tela de administração. */
final class AdminRepository
{
    /** @return list<array<string,mixed>> */
    public function blocks(): array
    {
        global $DB;

        return iterator_to_array($DB->request(['FROM' => DbPolicy::BLOCKS, 'ORDER' => ['area', 'tag']]), false);
    }

    /** @return array<string, list<array{profiles_id:int, name:string}>> etiqueta => perfis autorizados */
    public function permissionsByTag(): array
    {
        global $DB;
        $names = $this->profiles();
        $out = [];
        foreach ($DB->request(['FROM' => DbPolicy::PERMISSIONS, 'ORDER' => ['tag', 'profiles_id']]) as $row) {
            $id = (int) $row['profiles_id'];
            $out[$row['tag']][] = ['profiles_id' => $id, 'name' => $names[$id] ?? ('#' . $id)];
        }

        return $out;
    }

    /** @return array<int, string> */
    public function profiles(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_profiles', 'ORDER' => 'name']) as $row) {
            $out[(int) $row['id']] = $row['name'];
        }

        return $out;
    }

    public function blockExists(string $tag): bool
    {
        global $DB;

        return count($DB->request(['FROM' => DbPolicy::BLOCKS, 'WHERE' => ['tag' => $tag]])) === 1;
    }

    public function saveBlock(string $tag, string $label, string $area, string $areaLabel, string $client, bool $active): void
    {
        global $DB;
        $data = ['label' => $label, 'area' => $area, 'area_label' => $areaLabel,
            'oauthclients_identifier' => $client, 'is_active' => $active ? 1 : 0];
        if ($this->blockExists($tag)) {
            $DB->update(DbPolicy::BLOCKS, $data, ['tag' => $tag]);
        } else {
            $DB->insert(DbPolicy::BLOCKS, ['tag' => $tag] + $data);
        }
    }

    public function deleteBlock(string $tag): void
    {
        global $DB;
        $DB->delete(DbPolicy::PERMISSIONS, ['tag' => $tag]);
        $DB->delete(DbPolicy::BLOCKS, ['tag' => $tag]);
    }

    public function grant(int $profilesId, string $tag): void
    {
        global $DB;
        if (count($DB->request(['FROM' => DbPolicy::PERMISSIONS, 'WHERE' => ['profiles_id' => $profilesId, 'tag' => $tag]])) === 0) {
            $DB->insert(DbPolicy::PERMISSIONS, ['profiles_id' => $profilesId, 'tag' => $tag]);
        }
    }

    public function revoke(int $profilesId, string $tag): void
    {
        global $DB;
        $DB->delete(DbPolicy::PERMISSIONS, ['profiles_id' => $profilesId, 'tag' => $tag]);
    }
}
