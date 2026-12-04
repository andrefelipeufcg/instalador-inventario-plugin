<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Db;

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

    /** @return list<array{machine:string, code:string}> */
    public function listPending(int $now): array
    {
        global $DB;
        $pending = [];
        foreach ($DB->request([
            'SELECT' => ['machine', 'code'],
            'FROM' => self::TABLE,
            'WHERE' => ['tag' => null, 'expires' => ['>', $now]],
            'ORDER' => ['id DESC'],
        ]) as $row) {
            $code = $row['code'];
            $pending[] = ['machine' => $row['machine'], 'code' => substr($code, 0, 5) . '-' . substr($code, 5)];
        }

        return $pending;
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
