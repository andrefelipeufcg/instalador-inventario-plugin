<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

interface RequestStore
{
    /** Executa $operation sem concorrência com outra chamada deste método. */
    public function exclusively(callable $operation): mixed;

    /** Remove as solicitações não entregues que expiraram até $before e registra cada uma no log. Chamar dentro de exclusively(). */
    public function purgeExpired(int $before): void;

    /** Solicitações ainda válidas e não entregues, aprovadas ou não; de todas as origens quando $origin é null. */
    public function countPending(int $now, ?string $origin = null): int;

    public function insert(string $deviceHash, string $code, string $machine, ?string $uuid, string $ip, string $origin, int $created, int $expires): void;

    /** Solicitação não aprovada cujo prazo terminou. */
    public function isExpired(string $code, int $now): bool;

    /** @return array{id:int, code:string, machine:string, ip:string, created:int}|null Só solicitações ainda não aprovadas. */
    public function findPendingByCode(string $code, int $now): ?array;

    /** Aprova de forma atômica; false se a solicitação não existe, expirou ou já foi aprovada. */
    public function aprove(string $code, int $blocksId, int $usersId, int $profilesId, int $now): bool;

    /** Remove a solicitação ainda não aprovada; true se ela existia. */
    public function deletePending(string $code): bool;

    /** Grava o IP atual da solicitação ainda não aprovada: a aprovação confere o IP de onde o instalador consulta agora. */
    public function updatePendingIp(string $deviceHash, string $ip): void;

    /** @return array{id:int, machine:string, blocks_id:?int, users_id:?int, profiles_id:?int}|null */
    public function findByDevice(string $deviceHash, int $now): ?array;

    /** Marca a solicitação aprovada como entregue; true somente para quem de fato a marcou (garante uso único). */
    public function consume(string $deviceHash, int $now): bool;
}
