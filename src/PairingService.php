<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

final class PairingService
{
    /** Tempo em que solicitações expiradas são mantidas para informar o motivo da recusa. */
    public const RETENTION = 3600;
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(
        private readonly RequestStore $store,
        private readonly AuthorizationPolicy $policy,
        private readonly CredentialProvider $credentials,
        private readonly string $inventoryUrl,
        private readonly array $limits,
    ) {}

    public static function cleanCode(?string $value): string
    {
        $value = strtoupper(str_replace('-', '', trim((string) $value)));

        return preg_match('/^[A-Z0-9]{10}\z/', $value) === 1 ? $value : '';
    }

    /** @return array{device:string, code:string, expires_in:int} */
    public function create(string $machine, string $ip, int $now, ?string $uuid = null): array
    {
        if (preg_match('/^[\w.\-]{1,64}\z/', $machine) !== 1 || ($uuid !== null && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $uuid) !== 1)) {
            throw new PairingException(400);
        }
        // Contagem e inclusão são serializadas para que os limites valham com chamadas simultâneas.
        return $this->store->exclusively(fn (): array => $this->insertRequest($machine, $uuid, $ip, $now));
    }

    private function insertRequest(string $machine, ?string $uuid, string $ip, int $now): array
    {
        $origin = FixedWindowLimiter::network($ip);
        $this->store->purgeExpired($now - self::RETENTION);
        if ($this->store->countPending($now, $origin) >= $this->limits['max_pending_per_origin']) {
            throw new PairingException(429, 'origin_queue_full', 60);
        }
        if ($this->store->countPending($now) >= $this->limits['max_pending']) {
            throw new PairingException(429, 'queue_full', 60);
        }
        $ttl = $this->limits['request_ttl_minutes'] * 60;
        $device = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $this->store->insert(hash('sha256', $device), $code, $machine, $uuid, $ip, $origin, $now, $now + $ttl);

        return ['device' => $device, 'code' => substr($code, 0, 5) . '-' . substr($code, 5), 'expires_in' => $ttl];
    }

    public function isExpired(string $code, int $now): bool
    {
        $code = self::cleanCode($code);

        return $code !== '' && $this->store->isExpired($code, $now);
    }

    /** @return array{id:int, code:string, machine:string, ip:string, created:int}|null */
    public function review(string $code, int $now): ?array
    {
        $code = self::cleanCode($code);

        return $code === '' ? null : $this->store->findPendingByCode($code, $now);
    }

    public function aprove(string $code, int $blocksId, int $usersId, int $profilesId, int $now): void
    {
        $code = self::cleanCode($code);
        $block = $code === '' ? null : ($this->policy->blocksFor($profilesId)[$blocksId] ?? null);
        if ($block === null) {
            throw new PairingException(403);
        }
        // Sem cliente OAuth utilizável a entrega falharia; a solicitação continua para outro bloco ou depois do ajuste.
        if ($this->credentials->find($block['client']) === null) {
            throw new PairingException(503, 'client_unavailable');
        }
        // O GLPI recusaria o inventário deste IP com o cliente do bloco: a instalação não segue.
        $pending = $this->store->findPendingByCode($code, $now);
        if ($pending !== null && !$this->credentials->allowsIp($block['client'], $pending['ip'])) {
            $this->store->deletePending($code);
            throw new PairingException(422, 'ip_not_allowed');
        }
        if (!$this->store->aprove($code, $blocksId, $usersId, $profilesId, $now)) {
            throw new PairingException($this->store->isExpired($code, $now) ? 410 : 409);
        }
    }

    /**
     * @return array{status:'pending'}|array{status:'ok', request:array<string,int|string>, config:array<string,string>}
     */
    public function claim(string $device, int $now, string $ip = ''): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}\z/', $device) !== 1) {
            throw new PairingException(401);
        }
        $hash = hash('sha256', $device);
        $row = $this->store->findByDevice($hash, $now);
        if ($row === null) {
            throw new PairingException(410);
        }
        if ($row['blocks_id'] === null) {
            // O IP pode mudar enquanto o código aguarda aprovação (por exemplo, ao desligar uma VPN).
            if ($ip !== '') {
                $this->store->updatePendingIp($hash, $ip);
            }
            return ['status' => 'pending'];
        }
        // A autorização é reavaliada na entrega: perfil ou bloco revogado depois da aprovação nega o envio.
        $block = $this->policy->blocksFor((int) $row['profiles_id'])[$row['blocks_id']] ?? null;
        if ($block === null || !$this->policy->userHasProfile((int) $row['users_id'], (int) $row['profiles_id'])) {
            throw new PairingException(403);
        }
        $pair = $this->credentials->find($block['client']);
        if ($pair === null) {
            throw new PairingException(503);
        }
        if (!$this->store->consume($hash, $now)) {
            throw new PairingException(410);
        }

        return ['status' => 'ok', 'request' => $row, 'config' => [
            'server' => $this->inventoryUrl,
            // A etiqueta do agente é o id do bloco: renomear área ou bloco não muda a etiqueta.
            'tag' => (string) $row['blocks_id'],
            'client_id' => $pair['client_id'],
            'client_secret' => $pair['client_secret'],
        ]];
    }
}
