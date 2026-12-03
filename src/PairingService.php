<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

final class PairingService
{
    public const TTL = 600;
    public const MAX_PENDING = 2000;
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(
        private readonly RequestStore $store,
        private readonly AuthorizationPolicy $policy,
        private readonly CredentialProvider $credentials,
        private readonly string $inventoryUrl,
    ) {}

    public static function cleanCode(?string $value): string
    {
        $value = strtoupper(str_replace('-', '', trim((string) $value)));

        return preg_match('/^[A-Z0-9]{10}\z/', $value) === 1 ? $value : '';
    }

    /** @return array{device:string, code:string, expires_in:int} */
    public function create(string $machine, string $ip, int $now): array
    {
        if (preg_match('/^[\w.\-]{1,64}\z/', $machine) !== 1) {
            throw new PairingException(400);
        }
        $this->store->purgeExpired($now);
        if ($this->store->countPending($now) >= self::MAX_PENDING) {
            throw new PairingException(429);
        }
        $device = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $this->store->insert(hash('sha256', $device), $code, $machine, $ip, $now + self::TTL);

        return ['device' => $device, 'code' => substr($code, 0, 5) . '-' . substr($code, 5), 'expires_in' => self::TTL];
    }

    /** @return array{code:string, machine:string, ip:string}|null */
    public function review(string $code, int $now): ?array
    {
        $code = self::cleanCode($code);

        return $code === '' ? null : $this->store->findPendingByCode($code, $now);
    }

    public function aprove(string $code, string $tag, int $usersId, int $profilesId, int $now): void
    {
        $code = self::cleanCode($code);
        if ($code === '' || !isset($this->policy->blocksFor($profilesId)[$tag])) {
            throw new PairingException(403);
        }
        if (!$this->store->aprove($code, $tag, $usersId, $profilesId, $now)) {
            throw new PairingException(409);
        }
    }

    /**
     * @return array{status:'pending'}|array{status:'ok', config:array<string,string>}
     */
    public function claim(string $device, int $now): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}\z/', $device) !== 1) {
            throw new PairingException(401);
        }
        $hash = hash('sha256', $device);
        $row = $this->store->findByDevice($hash, $now);
        if ($row === null) {
            throw new PairingException(410);
        }
        if ($row['tag'] === null) {
            return ['status' => 'pending'];
        }
        // A autorização é reavaliada na entrega: perfil ou bloco revogado depois da aprovação nega o envio.
        $block = $this->policy->blocksFor((int) $row['profiles_id'])[$row['tag']] ?? null;
        if ($block === null) {
            throw new PairingException(403);
        }
        $pair = $this->credentials->find($block['client']);
        if ($pair === null) {
            throw new PairingException(503);
        }
        if (!$this->store->consume($hash)) {
            throw new PairingException(410);
        }

        return ['status' => 'ok', 'config' => [
            'server' => $this->inventoryUrl,
            'tag' => $row['tag'],
            'client_id' => $pair['client_id'],
            'client_secret' => $pair['client_secret'],
        ]];
    }
}
