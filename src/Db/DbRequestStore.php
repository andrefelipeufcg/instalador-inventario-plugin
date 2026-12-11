<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Db;

use GlpiPlugin\Instaladorinventarioplugin\PairingService;
use GlpiPlugin\Instaladorinventarioplugin\RequestStore;

final class DbRequestStore implements RequestStore
{
    public const TABLE = 'glpi_plugin_instaladorinventarioplugin_requests';

    public function purgeExpired(int $now): void
    {
        global $DB;
        $DB->delete(self::TABLE, ['expires' => ['<=', $now]]);
    }

    public function countPending(int $now): int
    {
        global $DB;
        $row = $DB->request(['COUNT' => 'total', 'FROM' => self::TABLE, 'WHERE' => ['expires' => ['>', $now]]])->current();

        return (int) ($row['total'] ?? 0);
    }

    public function insert(string $deviceHash, string $code, string $machine, string $ip, int $expires): void
    {
        global $DB;
        $DB->insert(self::TABLE, [
            'device_hash' => $deviceHash, 'code' => $code, 'machine' => $machine, 'ip' => $ip, 'expires' => $expires,
        ]);
    }

    public function findPendingByCode(string $code, int $now): ?array
    {
        global $DB;
        $row = $DB->request([
            'FROM' => self::TABLE,
            'WHERE' => ['code' => $code, 'tag' => null, 'expires' => ['>', $now]],
        ])->current();
        if (!$row) {
            return null;
        }
        $code = (string) $row['code'];

        return ['code' => substr($code, 0, 5) . '-' . substr($code, 5), 'machine' => $row['machine'], 'ip' => $row['ip']];
    }

    /** @return list<array{machine:string, code:string, ip:string, created_at:string, expires_at:string, repeated:bool}> */
    public function listPending(int $now): array
    {
        global $DB;
        $pending = [];
        foreach ($DB->request([
            'SELECT' => ['machine', 'code', 'ip', 'expires'],
            'FROM' => self::TABLE,
            'WHERE' => ['tag' => null, 'expires' => ['>', $now]],
            'ORDER' => ['id DESC'],
        ]) as $row) {
            $code = $row['code'];
            $expires = (int) $row['expires'];
            $createdAt = $expires - PairingService::TTL;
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
        $DB->delete(self::TABLE, ['code' => $code, 'tag' => null]);

        return $DB->affectedRows() === 1;
    }

    public function aprove(string $code, string $tag, int $usersId, int $profilesId, int $now): bool
    {
        global $DB;
        $DB->update(
            self::TABLE,
            ['tag' => $tag, 'users_id' => $usersId, 'profiles_id' => $profilesId],
            ['code' => $code, 'tag' => null, 'expires' => ['>', $now]],
        );

        return $DB->affectedRows() === 1;
    }

    public function findByDevice(string $deviceHash, int $now): ?array
    {
        global $DB;
        $row = $DB->request([
            'FROM' => self::TABLE,
            'WHERE' => ['device_hash' => $deviceHash, 'expires' => ['>', $now]],
        ])->current();
        if (!$row) {
            return null;
        }

        return ['tag' => $row['tag'], 'profiles_id' => $row['profiles_id'] === null ? null : (int) $row['profiles_id']];
    }

    public function consume(string $deviceHash): bool
    {
        global $DB;
        $DB->delete(self::TABLE, ['device_hash' => $deviceHash, 'NOT' => ['tag' => null]]);

        return $DB->affectedRows() === 1;
    }
}
