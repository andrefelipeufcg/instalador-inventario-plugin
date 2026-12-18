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

    /**
     * @param array{entities_id:?int, locations_id:?int} $rules entidade e localização atribuídas pelas regras do bloco
     * @param list<int> $profiles perfis autorizados no bloco
     */
    public function saveBlock(?int $id, string $tag, string $label, string $area, string $areaLabel, string $client, array $rules, array $profiles): ?string
    {
        global $DB;
        $data = ['tag' => $tag, 'label' => $label, 'area' => $area, 'area_label' => $areaLabel,
            'oauthclients_identifier' => $client] + $rules;
        $error = 'Não foi possível salvar o bloco.';
        if ($id === null) {
            if ($this->blockExists($tag)) {
                return 'Já existe um bloco com essa etiqueta.';
            }
            if (!$DB->insert(DbPolicy::BLOCKS, $data + ['is_active' => 1])) {
                return $error;
            }

            return $this->afterSave((int) $DB->insertId(), $tag, $rules, $profiles);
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
        } finally {
            if (!$committed) {
                $DB->rollBack();
            }
        }

        return $this->afterSave($id, $tag, $rules, $profiles);
    }

    private function afterSave(int $id, string $tag, array $rules, array $profiles): ?string
    {
        $this->setPermissions($tag, $profiles);

        return InventoryRules::sync($id, $tag, $rules)
            ? null : 'O bloco foi salvo, mas não foi possível gravar as regras de entidade e localização.';
    }

    public function setBlockActive(int $id, bool $active): bool
    {
        global $DB;

        return $DB->update(DbPolicy::BLOCKS, ['is_active' => (int) $active], ['id' => $id]);
    }

    public function deleteBlock(string $tag): void
    {
        global $DB;
        $block = $DB->request(['SELECT' => ['id'], 'FROM' => DbPolicy::BLOCKS, 'WHERE' => ['tag' => $tag]])->current();
        if ($block) {
            InventoryRules::sync((int) $block['id'], $tag, []);
        }
        $DB->delete(DbPolicy::PERMISSIONS, ['tag' => $tag]);
        $DB->delete(DbPolicy::BLOCKS, ['tag' => $tag]);
    }

    /** @param list<int> $profileIds perfis autorizados no bloco (os Super-Admin não são gravados: já autorizam todos) */
    public function setPermissions(string $tag, array $profileIds): void
    {
        global $DB;
        $profileIds = array_values(array_diff($profileIds, DbPolicy::superAdminProfiles()));
        $DB->delete(DbPolicy::PERMISSIONS, ['tag' => $tag] + ($profileIds === [] ? [] : ['NOT' => ['profiles_id' => $profileIds]]));
        $current = array_column(iterator_to_array($DB->request(['FROM' => DbPolicy::PERMISSIONS, 'WHERE' => ['tag' => $tag]]), false), 'profiles_id');
        foreach (array_diff($profileIds, array_map('intval', $current)) as $profilesId) {
            $DB->insert(DbPolicy::PERMISSIONS, ['profiles_id' => $profilesId, 'tag' => $tag]);
        }
    }
}
