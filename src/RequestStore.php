<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

interface RequestStore
{
    public function purgeExpired(int $now): void;

    /** Solicitações ainda válidas, aprovadas ou não. */
    public function countPending(int $now): int;

    public function insert(string $deviceHash, string $code, string $machine, string $ip, int $expires): void;

    /** @return array{code:string, machine:string, ip:string}|null Só solicitações ainda não aprovadas. */
    public function findPendingByCode(string $code, int $now): ?array;

    /** Aprova de forma atômica; false se a solicitação não existe, expirou ou já foi aprovada. */
    public function aprove(string $code, string $tag, int $usersId, int $profilesId, int $now): bool;

    /** @return array{tag:?string, profiles_id:?int}|null */
    public function findByDevice(string $deviceHash, int $now): ?array;

    /** Remove a solicitação aprovada; true somente para quem de fato a removeu (garante uso único). */
    public function consume(string $deviceHash): bool;
}
