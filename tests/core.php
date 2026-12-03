<?php

// Testes do núcleo sem GLPI: php tests/core.php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Instaladorinventarioplugin\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use GlpiPlugin\Instaladorinventarioplugin\AuthorizationPolicy;
use GlpiPlugin\Instaladorinventarioplugin\CounterStore;
use GlpiPlugin\Instaladorinventarioplugin\CredentialProvider;
use GlpiPlugin\Instaladorinventarioplugin\FixedWindowLimiter;
use GlpiPlugin\Instaladorinventarioplugin\PairingException;
use GlpiPlugin\Instaladorinventarioplugin\PairingService;
use GlpiPlugin\Instaladorinventarioplugin\RequestStore;
use GlpiPlugin\Instaladorinventarioplugin\ScopePolicy;

final class MemoryStore implements RequestStore
{
    /** @var array<string, array<string,mixed>> */
    public array $rows = [];

    public function purgeExpired(int $now): void
    {
        $this->rows = array_filter($this->rows, static fn ($r) => $r['expires'] > $now);
    }

    public function countPending(int $now): int
    {
        return count(array_filter($this->rows, static fn ($r) => $r['expires'] > $now));
    }

    public function insert(string $deviceHash, string $code, string $machine, string $ip, int $expires): void
    {
        $this->rows[$deviceHash] = compact('code', 'machine', 'ip', 'expires') + ['tag' => null, 'profiles_id' => null];
    }

    public function findPendingByCode(string $code, int $now): ?array
    {
        foreach ($this->rows as $r) {
            if ($r['code'] === $code && $r['tag'] === null && $r['expires'] > $now) {
                return ['code' => $r['code'], 'machine' => $r['machine'], 'ip' => $r['ip']];
            }
        }
        return null;
    }

    public function aprove(string $code, string $tag, int $usersId, int $profilesId, int $now): bool
    {
        foreach ($this->rows as $h => $r) {
            if ($r['code'] === $code && $r['tag'] === null && $r['expires'] > $now) {
                $this->rows[$h]['tag'] = $tag;
                $this->rows[$h]['profiles_id'] = $profilesId;
                return true;
            }
        }
        return false;
    }

    public function findByDevice(string $deviceHash, int $now): ?array
    {
        $r = $this->rows[$deviceHash] ?? null;
        return $r !== null && $r['expires'] > $now ? ['tag' => $r['tag'], 'profiles_id' => $r['profiles_id']] : null;
    }

    public function consume(string $deviceHash): bool
    {
        if (!isset($this->rows[$deviceHash]) || $this->rows[$deviceHash]['tag'] === null) {
            return false;
        }
        unset($this->rows[$deviceHash]);
        return true;
    }
}

final class Policy implements AuthorizationPolicy
{
    /** @var array<int, array<string, array<string,string>>> */
    public array $byProfile = [];

    public function blocksFor(int $profilesId): array
    {
        return $this->byProfile[$profilesId] ?? [];
    }
}

final class Credentials implements CredentialProvider
{
    public ?array $pair = ['client_id' => 'cid', 'client_secret' => 'sec'];

    public function find(string $clientIdentifier): ?array
    {
        return $clientIdentifier === 'client-aa' ? $this->pair : null;
    }
}

final class Counters implements CounterStore
{
    public array $hits = [];

    public function increment(string $bucket, string $subject, int $windowStart): int
    {
        $k = "$bucket|$subject|$windowStart";
        return $this->hits[$k] = ($this->hits[$k] ?? 0) + 1;
    }

    public function purgeBefore(int $timestamp): void {}
}

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

function status(callable $fn): int
{
    try {
        $fn();
        return 0;
    } catch (PairingException $e) {
        return $e->status;
    }
}

function fixture(): array
{
    $store = new MemoryStore();
    $policy = new Policy();
    $policy->byProfile[7] = ['STI-AA' => ['label' => 'Bloco AA', 'area' => 'STI', 'area_label' => 'STI', 'client' => 'client-aa']];
    $credentials = new Credentials();
    return [new PairingService($store, $policy, $credentials, 'https://glpi.test/front/inventory.php'), $store, $policy, $credentials];
}

$now = 1_000_000;

[$svc, $store] = fixture();
$made = $svc->create('PC-1', '10.0.0.1', $now);
check('chave do dispositivo com 43 caracteres', preg_match('/^[A-Za-z0-9_-]{43}$/', $made['device']) === 1);
check('código no formato XXXXX-XXXXX', preg_match('/^[A-Z0-9]{5}-[A-Z0-9]{5}$/', $made['code']) === 1);
check('banco guarda só o hash da chave', !isset($store->rows[$made['device']]) && isset($store->rows[hash('sha256', $made['device'])]));
check('nome de máquina inválido -> 400', status(fn () => $svc->create("PC 1;DROP", '10.0.0.1', $now)) === 400);
check('claim sem aprovação -> pendente', $svc->claim($made['device'], $now)['status'] === 'pending');
check('chave malformada -> 401', status(fn () => $svc->claim('curta', $now)) === 401);
check('chave desconhecida -> 410', status(fn () => $svc->claim(str_repeat('a', 43), $now)) === 410);

check('perfil sem permissão não aprova -> 403', status(fn () => $svc->aprove($made['code'], 'STI-AA', 1, 9, $now)) === 403);
check('bloco inexistente -> 403', status(fn () => $svc->aprove($made['code'], 'XX', 1, 7, $now)) === 403);
check('revisão acha a solicitação por código com hífen', $svc->review($made['code'], $now)['machine'] === 'PC-1');
check('aprovação válida', status(fn () => $svc->aprove($made['code'], 'STI-AA', 1, 7, $now)) === 0);
check('aprovar de novo -> 409', status(fn () => $svc->aprove($made['code'], 'STI-AA', 1, 7, $now)) === 409);
$claimed = $svc->claim($made['device'], $now);
check('entrega a configuração do bloco', $claimed['status'] === 'ok' && $claimed['config']['client_secret'] === 'sec' && $claimed['config']['tag'] === 'STI-AA');
check('uso único: segunda entrega -> 410', status(fn () => $svc->claim($made['device'], $now)) === 410);

[$svc, $store, $policy, $credentials] = fixture();
$made = $svc->create('PC-2', '10.0.0.2', $now);
$svc->aprove($made['code'], 'STI-AA', 1, 7, $now);
check('solicitação expirada -> 410', status(fn () => $svc->claim($made['device'], $now + PairingService::TTL + 1)) === 410);
check('expirada não pode ser aprovada', $svc->review($made['code'], $now + PairingService::TTL + 1) === null);

[$svc, $store, $policy, $credentials] = fixture();
$made = $svc->create('PC-3', '10.0.0.3', $now);
$svc->aprove($made['code'], 'STI-AA', 1, 7, $now);
$policy->byProfile[7] = [];
check('permissão revogada depois da aprovação -> 403', status(fn () => $svc->claim($made['device'], $now)) === 403);
check('403 não consome a solicitação', count($store->rows) === 1);
$policy->byProfile[7] = ['STI-AA' => ['label' => 'x', 'area' => 'STI', 'area_label' => 'STI', 'client' => 'client-aa']];
$credentials->pair = null;
check('credencial indisponível -> 503', status(fn () => $svc->claim($made['device'], $now)) === 503);
check('503 não consome a solicitação', count($store->rows) === 1);
$credentials->pair = ['client_id' => 'cid', 'client_secret' => 'sec'];
check('recupera depois que a credencial volta', $svc->claim($made['device'], $now)['status'] === 'ok');

[$svc, $store] = fixture();
for ($i = 0; $i < PairingService::MAX_PENDING; $i++) {
    $store->insert("h$i", "C$i", 'PC', '', $now + 100);
}
check('limite de solicitações pendentes -> 429', status(fn () => $svc->create('PC-9', '10.0.0.9', $now)) === 429);

$limiter = new FixedWindowLimiter(new Counters());
$allowed = 0;
for ($i = 0; $i < 25; $i++) {
    $allowed += $limiter->allow('create', '10.0.0.1', 20, 600, $now) ? 1 : 0;
}
check('limitador bloqueia depois do limite', $allowed === 20);
check('outro IP não é afetado', $limiter->allow('create', '10.0.0.2', 20, 600, $now));
check('nova janela libera', $limiter->allow('create', '10.0.0.1', 20, 600, $now + 600));

check('escopo ["inventory"] é elegível', ScopePolicy::isInventoryOnly('["inventory"]'));
check('cliente SSO (sem escopo) não é elegível', !ScopePolicy::isInventoryOnly('[]'));
check('escopo extra não é elegível', !ScopePolicy::isInventoryOnly('["inventory","api"]'));
check('JSON inválido ou nulo não é elegível', !ScopePolicy::isInventoryOnly('{x') && !ScopePolicy::isInventoryOnly(null));
check('código malformado é rejeitado', PairingService::cleanCode('abc') === '' && PairingService::cleanCode(' abcde-fgh23 ') === 'ABCDEFGH23');

exit($failures === 0 ? 0 : 1);
