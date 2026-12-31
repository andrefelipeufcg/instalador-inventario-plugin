<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Db;

use GlpiPlugin\Instaladorinventarioplugin\Audit;
use GlpiPlugin\Instaladorinventarioplugin\InventoryGate;
use GlpiPlugin\Instaladorinventarioplugin\PairingException;
use GlpiPlugin\Instaladorinventarioplugin\RequestStore;

final class DbRequestStore implements RequestStore
{
    public const TABLE = 'glpi_plugin_instaladorinventarioplugin_requests';

    public function exclusively(callable $operation): mixed
    {
        global $DB;
        $name = $DB->quote('instalador_inventario_' . md5($DB->dbdefault));
        if ((int) ($DB->doQuery("SELECT GET_LOCK($name, 10)")->fetch_row()[0] ?? 0) !== 1) {
            throw new PairingException(429, 'busy', 10);
        }
        try {
            return $operation();
        } finally {
            $DB->doQuery("SELECT RELEASE_LOCK($name)");
        }
    }

    public function purgeExpired(int $before): void
    {
        global $DB;
        $where = ['expires' => ['<=', $before], 'delivered' => null];
        $expired = iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => 'id']), false);
        $DB->delete(self::TABLE, $where);
        foreach ($expired as $row) {
            $when = date('d/m/Y H:i:s', (int) $row['expires']);
            $computer = "Computador: {$row['machine']}, IP {$row['ip']}.";
            Audit::log($row['blocks_id'] === null
                ? "Solicitação {$row['id']} EXPIRADA sem resposta em $when. $computer"
                : sprintf('Solicitação %d EXPIRADA em %s: foi aprovada, mas o computador não buscou a configuração. Aprovada por %s. Bloco: %s. %s',
                    $row['id'], $when, Audit::user((int) $row['users_id'], (int) $row['profiles_id']), Audit::block((int) $row['blocks_id']), $computer));
        }
    }

    public function countPending(int $now, ?string $origin = null): int
    {
        global $DB;
        $where = ['expires' => ['>', $now], 'delivered' => null] + ($origin === null ? [] : ['origin' => $origin]);
        $row = $DB->request(['COUNT' => 'total', 'FROM' => self::TABLE, 'WHERE' => $where])->current();

        return (int) ($row['total'] ?? 0);
    }

    public function insert(string $deviceHash, string $code, string $machine, ?string $uuid, string $ip, string $origin, int $created, int $expires): void
    {
        global $DB;
        $DB->insert(self::TABLE, [
            'device_hash' => $deviceHash, 'code' => $code, 'machine' => $machine, 'uuid' => $uuid, 'ip' => $ip,
            'origin' => $origin, 'created' => $created, 'expires' => $expires,
        ]);
    }

    public function isExpired(string $code, int $now): bool
    {
        global $DB;

        return count($DB->request([
            'FROM' => self::TABLE,
            'WHERE' => ['code' => $code, 'blocks_id' => null, 'expires' => ['<=', $now]],
        ])) === 1;
    }

    public function findPendingByCode(string $code, int $now): ?array
    {
        global $DB;
        $row = $DB->request([
            'FROM' => self::TABLE,
            'WHERE' => ['code' => $code, 'blocks_id' => null, 'expires' => ['>', $now]],
        ])->current();
        if (!$row) {
            return null;
        }
        $code = (string) $row['code'];

        return ['id' => (int) $row['id'], 'code' => substr($code, 0, 5) . '-' . substr($code, 5), 'machine' => $row['machine'], 'ip' => $row['ip'], 'created' => (int) $row['created']];
    }

    /** @return list<array{machine:string, code:string, ip:string, created_at:string, expires_at:string, repeated:bool}> */
    public function listPending(int $now): array
    {
        global $DB;
        $pending = [];
        foreach ($DB->request([
            'SELECT' => ['machine', 'code', 'ip', 'created', 'expires'],
            'FROM' => self::TABLE,
            'WHERE' => ['blocks_id' => null, 'expires' => ['>', $now]],
            'ORDER' => ['id DESC'],
        ]) as $row) {
            $code = $row['code'];
            $expires = (int) $row['expires'];
            // Linhas anteriores à coluna "created" usavam prazo fixo de 10 minutos.
            $createdAt = (int) $row['created'] ?: $expires - 600;
            $pending[] = [
                'machine' => $row['machine'],
                'code' => substr($code, 0, 5) . '-' . substr($code, 5),
                'ip' => $row['ip'],
                'created_at' => date('d/m/Y H:i:s', $createdAt),
                'expires_at' => date('d/m/Y H:i:s', $expires),
            ];
        }

        $names = array_count_values(array_map(static fn (array $p): string => strtolower($p['machine']), $pending));

        return array_map(static fn (array $p): array => $p + ['repeated' => $names[strtolower($p['machine'])] > 1], $pending);
    }

    public function deletePending(string $code): bool
    {
        global $DB;
        $DB->delete(self::TABLE, ['code' => $code, 'blocks_id' => null]);

        return $DB->affectedRows() === 1;
    }

    public function aprove(string $code, int $blocksId, int $usersId, int $profilesId, int $now): bool
    {
        global $DB;
        $DB->update(
            self::TABLE,
            ['blocks_id' => $blocksId, 'users_id' => $usersId, 'profiles_id' => $profilesId, 'approved' => $now],
            ['code' => $code, 'blocks_id' => null, 'expires' => ['>', $now]],
        );

        return $DB->affectedRows() === 1;
    }

    public function updatePendingIp(string $deviceHash, string $ip): void
    {
        global $DB;
        $DB->update(self::TABLE, ['ip' => $ip], ['device_hash' => $deviceHash, 'blocks_id' => null]);
    }

    public function findByDevice(string $deviceHash, int $now): ?array
    {
        global $DB;
        $row = $DB->request([
            'FROM' => self::TABLE,
            'WHERE' => ['device_hash' => $deviceHash, 'expires' => ['>', $now], 'delivered' => null],
        ])->current();
        if (!$row) {
            return null;
        }

        return ['id' => (int) $row['id'], 'machine' => $row['machine'], 'blocks_id' => $row['blocks_id'] === null ? null : (int) $row['blocks_id'], 'users_id' => $row['users_id'] === null ? null : (int) $row['users_id'],
            'profiles_id' => $row['profiles_id'] === null ? null : (int) $row['profiles_id']];
    }

    public function consume(string $deviceHash, int $now): bool
    {
        global $DB;
        $DB->update(self::TABLE, ['delivered' => $now], ['device_hash' => $deviceHash, 'delivered' => null, 'NOT' => ['blocks_id' => null]]);

        return $DB->affectedRows() === 1;
    }

    /** @return array<int, ?string> aprovações com este nome entregues depois de $since e ainda não usadas: id => UUID enviado pelo instalador */
    public function unusedApprovals(string $machine, int $since): array
    {
        global $DB;
        $uuids = [];
        foreach ($DB->request(['SELECT' => ['id', 'machine', 'uuid'], 'FROM' => self::TABLE, 'WHERE' => ['computers_id' => null, 'delivered' => ['>', $since]]]) as $row) {
            if (InventoryGate::sameMachine($row['machine'], $machine)) {
                $uuids[(int) $row['id']] = $row['uuid'];
            }
        }

        return $uuids;
    }

    /** @return array{machine:string, computers_id:?int}|null a última aprovação entregue com este nome, usada ou não */
    public function lastApproval(string $machine): ?array
    {
        global $DB;
        foreach ($DB->request(['SELECT' => ['machine', 'computers_id'], 'FROM' => self::TABLE, 'WHERE' => ['NOT' => ['delivered' => null]], 'ORDER' => 'id DESC']) as $row) {
            if (InventoryGate::sameMachine($row['machine'], $machine)) {
                return $row;
            }
        }

        return null;
    }

    /** @param list<int> $ids */
    public function linkApprovals(array $ids, int $computersId): void
    {
        global $DB;
        $DB->update(self::TABLE, ['computers_id' => $computersId], ['id' => $ids, 'computers_id' => null]);
    }

    /** @return array{id:int, code:string, users_id:int, approved:int}|null a aprovação mais recente do computador */
    public function approvalOf(int $computersId): ?array
    {
        global $DB;

        return $DB->request(['SELECT' => ['id', 'code', 'users_id', 'approved'], 'FROM' => self::TABLE, 'WHERE' => ['computers_id' => $computersId], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
    }
}
