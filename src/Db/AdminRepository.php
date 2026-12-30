<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Db;

/** Cadastro de blocos e permissões por perfil, usado pela tela de administração. */
final class AdminRepository
{
    public const DUPLICATE = 'Já existe um bloco com essa área e esse nome.';

    /** @return list<array<string,mixed>> */
    public function blocks(): array
    {
        global $DB;

        return iterator_to_array($DB->request(['FROM' => DbPolicy::BLOCKS, 'ORDER' => ['area', 'label']]), false);
    }

    /** @return list<string> nomes de área já usados, para sugerir no formulário */
    public function areas(): array
    {
        return array_values(array_unique(array_column($this->blocks(), 'area')));
    }

    /** @return array<int, list<array{profiles_id:int, name:string}>> id do bloco => perfis autorizados */
    public function permissionsByBlock(): array
    {
        global $DB;
        $names = $this->profiles();
        $out = [];
        foreach ($DB->request(['FROM' => DbPolicy::PERMISSIONS, 'ORDER' => ['blocks_id', 'profiles_id']]) as $row) {
            $id = (int) $row['profiles_id'];
            $out[(int) $row['blocks_id']][] = ['profiles_id' => $id, 'name' => $names[$id] ?? ('#' . $id)];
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

    public function findBlock(int $id): ?array
    {
        global $DB;

        return $DB->request(['FROM' => DbPolicy::BLOCKS, 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    /** Outro bloco com a mesma área e o mesmo nome (comparados como o banco compara: sem diferenciar maiúsculas). */
    private function duplicate(string $area, string $label, ?int $exceptId): bool
    {
        global $DB;
        $where = ['area' => $area, 'label' => $label] + ($exceptId === null ? [] : ['NOT' => ['id' => $exceptId]]);

        return count($DB->request(['SELECT' => ['id'], 'FROM' => DbPolicy::BLOCKS, 'WHERE' => $where, 'LIMIT' => 1])) === 1;
    }

    /**
     * @param ?int $id null cria o bloco e recebe o id dele
     * @param array{entities_id:?int, locations_id:?int} $rules entidade e localização atribuídas pelas regras do bloco
     * @param list<int> $profiles perfis autorizados no bloco
     */
    public function saveBlock(?int &$id, string $area, string $label, string $client, array $rules, array $profiles): ?string
    {
        global $DB;
        if ($this->duplicate($area, $label, $id)) {
            return self::DUPLICATE;
        }
        $data = ['area' => $area, 'label' => $label, 'oauthclients_identifier' => $client] + $rules;
        if ($id === null) {
            // A chave única (área, bloco) ainda barra dois cadastros simultâneos.
            if (!$DB->insert(DbPolicy::BLOCKS, $data + ['is_active' => 1])) {
                return self::DUPLICATE;
            }
            $id = (int) $DB->insertId();
        } elseif ($this->findBlock($id) === null) {
            return 'Bloco inexistente.';
        } elseif (!$DB->update(DbPolicy::BLOCKS, $data, ['id' => $id])) {
            return self::DUPLICATE;
        }
        $this->setPermissions($id, $profiles);

        return $this->syncRules($this->findBlock($id), $rules)
            ? null : 'O bloco foi salvo, mas não foi possível gravar as regras de entidade e localização.';
    }

    private function syncRules(array $block, array $rules): bool
    {
        return InventoryRules::sync((int) $block['id'], DbPolicy::agentTags($block), $block['area'], $block['label'], $rules);
    }

    public function setBlockActive(int $id, bool $active): bool
    {
        global $DB;

        return $DB->update(DbPolicy::BLOCKS, ['is_active' => (int) $active], ['id' => $id]);
    }

    public function deleteBlock(int $id): void
    {
        global $DB;
        $block = $this->findBlock($id);
        if ($block) {
            $this->syncRules($block, []);
        }
        $DB->delete(DbPolicy::PERMISSIONS, ['blocks_id' => $id]);
        $DB->delete(DbPolicy::BLOCKS, ['id' => $id]);
    }

    /** @param list<int> $profileIds perfis autorizados no bloco (os Super-Admin não são gravados: já autorizam todos) */
    public function setPermissions(int $blockId, array $profileIds): void
    {
        global $DB;
        $profileIds = array_values(array_diff($profileIds, DbPolicy::superAdminProfiles()));
        $DB->delete(DbPolicy::PERMISSIONS, ['blocks_id' => $blockId] + ($profileIds === [] ? [] : ['NOT' => ['profiles_id' => $profileIds]]));
        $current = array_column(iterator_to_array($DB->request(['FROM' => DbPolicy::PERMISSIONS, 'WHERE' => ['blocks_id' => $blockId]]), false), 'profiles_id');
        foreach (array_diff($profileIds, array_map('intval', $current)) as $profilesId) {
            $DB->insert(DbPolicy::PERMISSIONS, ['profiles_id' => $profilesId, 'blocks_id' => $blockId]);
        }
    }
}
