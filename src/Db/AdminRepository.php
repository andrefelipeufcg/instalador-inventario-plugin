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

    public function findBlock(int $id): ?array
    {
        global $DB;

        return $DB->request(['FROM' => DbPolicy::BLOCKS, 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    public function saveBlock(?int $id, string $tag, string $label, string $area, string $areaLabel, string $client): ?string
    {
        global $DB;
        $data = ['tag' => $tag, 'label' => $label, 'area' => $area, 'area_label' => $areaLabel,
            'oauthclients_identifier' => $client];
        $error = 'Não foi possível salvar o bloco.';
        if ($id === null) {
            if ($this->blockExists($tag)) {
                return 'Já existe um bloco com essa etiqueta.';
            }

            return $DB->insert(DbPolicy::BLOCKS, $data + ['is_active' => 1]) ? null : $error;
        }

        $DB->beginTransaction();
        $committed = false;
        try {
            $block = $DB->doQuery('SELECT `tag` FROM `' . DbPolicy::BLOCKS . '` WHERE `id` = ' . $id . ' FOR UPDATE')->fetch_assoc();
            if (!$block) {
                return 'Bloco inexistente.';
            }
            $duplicate = $DB->request(['FROM' => DbPolicy::BLOCKS, 'WHERE' => ['tag' => $tag, 'NOT' => ['id' => $id]]])->current();
            if ($duplicate) {
                return 'Já existe um bloco com essa etiqueta.';
            }
            if (!$DB->update(DbPolicy::BLOCKS, $data, ['id' => $id])) {
                return $error;
            }
            if ($block['tag'] !== $tag) {
                // Permissions and existing approvals still reference the block by tag.
                foreach ([DbPolicy::PERMISSIONS, DbRequestStore::TABLE] as $table) {
                    if (!$DB->update($table, ['tag' => $tag], ['tag' => $block['tag']])) {
                        return $error;
                    }
                }
            }
            $DB->commit();
            $committed = true;

            return null;
        } finally {
            if (!$committed) {
                $DB->rollBack();
            }
        }
    }

    public function setBlockActive(int $id, bool $active): bool
    {
        global $DB;

        return $DB->update(DbPolicy::BLOCKS, ['is_active' => (int) $active], ['id' => $id]);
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
