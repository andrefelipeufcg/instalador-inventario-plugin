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

use GlpiPlugin\Instaladorinventarioplugin\Audit;
use GlpiPlugin\Instaladorinventarioplugin\AuthorizationPolicy;
use GlpiPlugin\Instaladorinventarioplugin\CounterStore;
use GlpiPlugin\Instaladorinventarioplugin\CredentialProvider;
use GlpiPlugin\Instaladorinventarioplugin\FixedWindowLimiter;
use GlpiPlugin\Instaladorinventarioplugin\InventoryGate;
use GlpiPlugin\Instaladorinventarioplugin\Limits;
use GlpiPlugin\Instaladorinventarioplugin\PairingException;
use GlpiPlugin\Instaladorinventarioplugin\PairingService;
use GlpiPlugin\Instaladorinventarioplugin\RequestStore;
use GlpiPlugin\Instaladorinventarioplugin\ScopePolicy;

/** No lugar do Toolbox do GLPI, que grava o arquivo de log. */
final class Toolbox
{
    public static string $logged = '';

    public static function logInFile(string $name, string $text): void
    {
        self::$logged = $text;
    }
}

final class MemoryStore implements RequestStore
{
    /** @var array<string, array<string,mixed>> */
    public array $rows = [];

    public bool $locked = false;
    public bool $insertedUnlocked = false;

    public function exclusively(callable $operation): mixed
    {
        $this->locked = true;
        try {
            return $operation();
        } finally {
            $this->locked = false;
        }
    }

    public function purgeExpired(int $before): void
    {
        $this->rows = array_filter($this->rows, static fn ($r) => $r['expires'] > $before);
    }

    public function countPending(int $now, ?string $origin = null): int
    {
        return count(array_filter($this->rows, static fn ($r) => $r['expires'] > $now && $r['delivered'] === null && ($origin === null || $r['origin'] === $origin)));
    }

    public function insert(string $deviceHash, string $code, string $machine, ?string $uuid, string $ip, string $origin, int $created, int $expires): void
    {
        $this->insertedUnlocked = $this->insertedUnlocked || !$this->locked;
        $this->rows[$deviceHash] = compact('code', 'machine', 'uuid', 'ip', 'origin', 'created', 'expires') + ['id' => count($this->rows) + 1, 'blocks_id' => null, 'users_id' => null, 'profiles_id' => null, 'delivered' => null];
    }

    public function isExpired(string $code, int $now): bool
    {
        foreach ($this->rows as $r) {
            if ($r['code'] === $code && $r['blocks_id'] === null && $r['expires'] <= $now) {
                return true;
            }
        }
        return false;
    }

    public function findPendingByCode(string $code, int $now): ?array
    {
        foreach ($this->rows as $r) {
            if ($r['code'] === $code && $r['blocks_id'] === null && $r['expires'] > $now) {
                return ['id' => $r['id'], 'code' => $r['code'], 'machine' => $r['machine'], 'ip' => $r['ip'], 'created' => $r['created']];
            }
        }
        return null;
    }

    public function aprove(string $code, int $blocksId, int $usersId, int $profilesId, int $now): bool
    {
        foreach ($this->rows as $h => $r) {
            if ($r['code'] === $code && $r['blocks_id'] === null && $r['expires'] > $now) {
                $this->rows[$h]['blocks_id'] = $blocksId;
                $this->rows[$h]['users_id'] = $usersId;
                $this->rows[$h]['profiles_id'] = $profilesId;
                return true;
            }
        }
        return false;
    }

    public function deletePending(string $code): bool
    {
        foreach ($this->rows as $h => $r) {
            if ($r['code'] === $code && $r['blocks_id'] === null) {
                unset($this->rows[$h]);
                return true;
            }
        }
        return false;
    }

    public function updatePendingIp(string $deviceHash, string $ip): void
    {
        if (isset($this->rows[$deviceHash]) && $this->rows[$deviceHash]['blocks_id'] === null) {
            $this->rows[$deviceHash]['ip'] = $ip;
        }
    }

    public function findByDevice(string $deviceHash, int $now): ?array
    {
        $r = $this->rows[$deviceHash] ?? null;
        return $r !== null && $r['expires'] > $now && $r['delivered'] === null ? ['id' => $r['id'], 'machine' => $r['machine'], 'blocks_id' => $r['blocks_id'], 'users_id' => $r['users_id'], 'profiles_id' => $r['profiles_id']] : null;
    }

    public function consume(string $deviceHash, int $now): bool
    {
        $row = $this->rows[$deviceHash] ?? null;
        if ($row === null || $row['blocks_id'] === null || $row['delivered'] !== null) {
            return false;
        }
        $this->rows[$deviceHash]['delivered'] = $now;
        return true;
    }
}

final class Policy implements AuthorizationPolicy
{
    /** @var array<int, array<int, array<string,string>>> */
    public array $byProfile = [];

    public function blocksFor(int $profilesId): array
    {
        return $this->byProfile[$profilesId] ?? [];
    }

    /** @var list<string> "usuário|perfil" sem o perfil */
    public array $withoutProfile = [];

    public function userHasProfile(int $usersId, int $profilesId): bool
    {
        return !in_array("$usersId|$profilesId", $this->withoutProfile, true);
    }
}

final class Credentials implements CredentialProvider
{
    public ?array $pair = ['client_id' => 'cid', 'client_secret' => 'sec'];

    public function find(string $clientIdentifier): ?array
    {
        return $clientIdentifier === 'client-aa' ? $this->pair : null;
    }

    /** Lista de IPs permitidos do cliente; vazia = sem restrição (a comparação real é a do GLPI). */
    public array $allowed = [];

    public function allowsIp(string $clientIdentifier, string $ip): bool
    {
        return $this->allowed === [] || in_array($ip, $this->allowed, true);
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

function fixture(array $limits = []): array
{
    $store = new MemoryStore();
    $policy = new Policy();
    $policy->byProfile[7] = [12 => ['label' => 'Bloco AA', 'area' => 'STI', 'client' => 'client-aa']];
    $credentials = new Credentials();
    return [new PairingService($store, $policy, $credentials, 'https://glpi.test/front/inventory.php', $limits + Limits::from([])), $store, $policy, $credentials];
}

$now = 1_000_000;

[$svc, $store] = fixture();
$made = $svc->create('PC-1', '10.0.0.1', $now);
check('chave do dispositivo com 43 caracteres', preg_match('/^[A-Za-z0-9_-]{43}$/', $made['device']) === 1);
check('código no formato XXXXX-XXXXX', preg_match('/^[A-Z0-9]{5}-[A-Z0-9]{5}$/', $made['code']) === 1);
check('banco guarda só o hash da chave', !isset($store->rows[$made['device']]) && isset($store->rows[hash('sha256', $made['device'])]));
check('nome de máquina inválido -> 400', status(fn () => $svc->create("PC 1;DROP", '10.0.0.1', $now)) === 400);
$uuid = '4C4C4544-0000-4000-8000-000000000001';
$svc->create('PC-UUID', '10.0.0.1', $now, $uuid);
check('guarda o UUID enviado pelo instalador; sem ele, fica vazio', array_column($store->rows, 'uuid', 'machine') === ['PC-1' => null, 'PC-UUID' => $uuid]);
check('UUID inválido -> 400', status(fn () => $svc->create('PC-UUID', '10.0.0.1', $now, "$uuid' OR 1")) === 400 && status(fn () => $svc->create('PC-UUID', '10.0.0.1', $now, '')) === 400);
array_pop($store->rows);
check('claim sem aprovação -> pendente', $svc->claim($made['device'], $now)['status'] === 'pending');
check('chave malformada -> 401', status(fn () => $svc->claim('curta', $now)) === 401);
check('chave desconhecida -> 410', status(fn () => $svc->claim(str_repeat('a', 43), $now)) === 410);

check('perfil sem permissão não aprova -> 403', status(fn () => $svc->aprove($made['code'], 12, 1, 9, $now)) === 403);
check('bloco inexistente -> 403', status(fn () => $svc->aprove($made['code'], 99, 1, 7, $now)) === 403);
check('revisão acha a solicitação por código com hífen', $svc->review($made['code'], $now)['machine'] === 'PC-1');
check('aprovação válida', status(fn () => $svc->aprove($made['code'], 12, 1, 7, $now)) === 0);
check('aprovar de novo -> 409', status(fn () => $svc->aprove($made['code'], 12, 1, 7, $now)) === 409);
$claimed = $svc->claim($made['device'], $now);
check('entrega a configuração do bloco', $claimed['status'] === 'ok' && $claimed['config']['client_secret'] === 'sec' && $claimed['config']['tag'] === '12');
check('a entrega informa a solicitação, o computador e quem aprovou, fora da configuração', $claimed['request'] === ['id' => 1, 'machine' => 'PC-1', 'blocks_id' => 12, 'users_id' => 1, 'profiles_id' => 7]
    && array_keys($claimed['config']) === ['server', 'tag', 'client_id', 'client_secret']);
check('uso único: segunda entrega -> 410', status(fn () => $svc->claim($made['device'], $now)) === 410);
check('a aprovação entregue fica guardada, com a data', array_column($store->rows, 'delivered') === [$now]);
check('a aprovação entregue não ocupa a fila', $store->countPending($now) === 0);
check('o código entregue não aprova de novo -> 409', status(fn () => $svc->aprove($made['code'], 12, 1, 7, $now)) === 409);

[$svc, $store, $policy, $credentials] = fixture();
$made = $svc->create('PC-2', '10.0.0.2', $now);
$svc->aprove($made['code'], 12, 1, 7, $now);
check('solicitação expirada -> 410', status(fn () => $svc->claim($made['device'], $now + 601)) === 410);
check('expirada não aparece na revisão', $svc->review($made['code'], $now + 601) === null);

[$svc] = fixture();
$made = $svc->create('PC-2', '10.0.0.2', $now);
check('aprovar expirada -> 410', status(fn () => $svc->aprove($made['code'], 12, 1, 7, $now + 601)) === 410);
check('motivo da recusa é a expiração', $svc->isExpired($made['code'], $now + 601) && !$svc->isExpired($made['code'], $now));

[$svc, $store, $policy, $credentials] = fixture();
$made = $svc->create('PC-3', '10.0.0.3', $now);
$svc->aprove($made['code'], 12, 1, 7, $now);
$policy->byProfile[7] = [];
check('permissão revogada depois da aprovação -> 403', status(fn () => $svc->claim($made['device'], $now)) === 403);
check('403 não consome a solicitação', count($store->rows) === 1);
$policy->byProfile[7] = [12 => ['label' => 'x', 'area' => 'STI', 'client' => 'client-aa']];
$credentials->pair = null;
check('credencial indisponível -> 503', status(fn () => $svc->claim($made['device'], $now)) === 503);
check('503 não consome a solicitação', count($store->rows) === 1);
$credentials->pair = ['client_id' => 'cid', 'client_secret' => 'sec'];
check('recupera depois que a credencial volta', $svc->claim($made['device'], $now)['status'] === 'ok');

[$svc, $store, $policy] = fixture();
$made = $svc->create('PC-4', '10.0.0.4', $now);
$svc->aprove($made['code'], 12, 5, 7, $now);
$policy->withoutProfile[] = '5|7';
check('quem aprovou perdeu o perfil antes da entrega -> 403', status(fn () => $svc->claim($made['device'], $now)) === 403);
$policy->withoutProfile = [];
check('entrega volta a valer com o perfil restabelecido', $svc->claim($made['device'], $now)['status'] === 'ok');

[$svc, $store, $policy, $credentials] = fixture();
$made = $svc->create('PC-IP', '10.9.9.9', $now);
$credentials->allowed = ['10.0.0.5'];
check('IP fora dos permitidos do cliente -> 422', status(fn () => $svc->aprove($made['code'], 12, 1, 7, $now)) === 422);
check('a solicitação recusada por IP é excluída', $store->rows === [] && $svc->review($made['code'], $now) === null);
check('o instalador recebe 410 e para', status(fn () => $svc->claim($made['device'], $now)) === 410);
$made = $svc->create('PC-VPN', '10.9.9.9', $now);
$svc->claim($made['device'], $now, '10.0.0.5');
check('a consulta pendente atualiza o IP da solicitação', $svc->review($made['code'], $now)['ip'] === '10.0.0.5');
check('IP atualizado (VPN desligada) aprova', status(fn () => $svc->aprove($made['code'], 12, 1, 7, $now)) === 0);
$made = $svc->create('PC-IP2', '10.0.0.5', $now);
check('IP permitido aprova normalmente', status(fn () => $svc->aprove($made['code'], 12, 1, 7, $now)) === 0);
$made = $svc->create('PC-IP3', '10.9.9.9', $now);
$credentials->pair = null;
check('cliente OAuth do bloco indisponível -> 503 antes de olhar o IP', status(fn () => $svc->aprove($made['code'], 12, 1, 7, $now)) === 503);
check('com cliente indisponível a solicitação continua pendente', $svc->review($made['code'], $now) !== null);
$credentials->pair = ['client_id' => 'cid', 'client_secret' => 'sec'];
check('sem permissão no bloco -> 403 antes de olhar o IP', status(fn () => $svc->aprove($made['code'], 12, 1, 9, $now)) === 403 && count($store->rows) === 3);

function reason(callable $fn): string
{
    try {
        $fn();
        return '';
    } catch (PairingException $e) {
        return $e->reason;
    }
}

[$svc, $store] = fixture();
for ($i = 0; $i < Limits::SPEC['max_pending'][0]; $i++) {
    $store->insert("h$i", "C$i", 'PC', null, '', "origem$i", $now, $now + 100);
}
check('fila cheia -> 429 queue_full', reason(fn () => $svc->create('PC-9', '10.0.0.9', $now)) === 'queue_full');
check('expiradas não ocupam a fila', status(fn () => $svc->create('PC-9', '10.0.0.9', $now + 101)) === 0);

[$svc, $store] = fixture(['max_pending_per_origin' => 200]);
$ok = 0;
for ($i = 0; $i < 200; $i++) {
    $ok += status(fn () => $svc->create("LAB-$i", '203.0.113.7', $now)) === 0 ? 1 : 0;
}
check('200 computadores atrás do mesmo IP são aceitos', $ok === 200);
check('201º da mesma origem -> origin_queue_full', reason(fn () => $svc->create('LAB-200', '203.0.113.7', $now)) === 'origin_queue_full');
check('outra origem continua aceita', status(fn () => $svc->create('PC-X', '198.51.100.1', $now)) === 0);
check('inclusões acontecem dentro da seção exclusiva', !$store->insertedUnlocked);
check('aprovação não depende do limite da origem', status(fn () => $svc->aprove(reset($store->rows)['code'], 12, 1, 7, $now)) === 0);

[$svc] = fixture(['max_pending_per_origin' => 1]);
$svc->create('PC-A', '2001:db8:1:2::1', $now);
check('IPv6 do mesmo /64 divide o limite de pendentes', status(fn () => $svc->create('PC-B', '2001:db8:1:2::2', $now)) === 429);

[$svc] = fixture(['request_ttl_minutes' => 30]);
$made = $svc->create('PC-T', '10.0.0.1', $now);
check('validade configurável', $made['expires_in'] === 1800 && $svc->review($made['code'], $now + 1799) !== null);

check('sem configuração valem os padrões originais', Limits::from([]) === [
    'max_pending' => 2000, 'max_pending_per_origin' => 2000, 'create_limit' => 20, 'create_window_minutes' => 10,
    'claim_limit_per_minute' => 120, 'review_limit_per_minute' => 30, 'request_ttl_minutes' => 10, 'approval_ttl_days' => 7,
]);
check('limites ausentes ou inválidos usam o padrão', Limits::from(['max_pending' => 'x', 'create_limit' => '50'])['max_pending'] === 2000 && Limits::from(['create_limit' => '50'])['create_limit'] === 50);
$form = array_map('strval', Limits::defaults());
check('padrões gravados na instalação são os originais', Limits::defaults() === Limits::from([]));
check('formulário com os padrões grava todos os limites', Limits::parseForm($form) === Limits::defaults());
check('valor válido é gravado', Limits::parseForm(['create_limit' => ' 50 '] + $form)['create_limit'] === 50);
foreach (['', '0', '-1', '5001', '1.5', 'abc', '1e3'] as $bad) {
    check("valor inválido \"$bad\" é recusado com a faixa", str_contains((string) (is_string($r = Limits::parseForm(['create_limit' => $bad] + $form)) ? $r : ''), 'de 1 a 5000'));
}
check('campo ausente é recusado', is_string(Limits::parseForm(array_diff_key($form, ['create_limit' => 1]))));
check('nenhum limite aceita 0', array_filter(Limits::SPEC, static fn ($s) => $s[1] < 1) === []);
check('limite por origem acima do total é recusado', is_string(Limits::parseForm(['max_pending' => '100'] + $form)));
check('limite por origem dentro do total é aceito', array_intersect_key(Limits::parseForm(['max_pending' => '100', 'max_pending_per_origin' => '50'] + $form), ['max_pending' => 1, 'max_pending_per_origin' => 1]) === ['max_pending' => 100, 'max_pending_per_origin' => 50]);
check('todo limite tem rótulo', array_keys(Limits::LABELS) === array_keys(Limits::SPEC));
check('Retry-After vai até a próxima janela', FixedWindowLimiter::retryAfter(600, 1_000_000) === 200);

$limiter = new FixedWindowLimiter(new Counters());
$allowed = 0;
for ($i = 0; $i < 25; $i++) {
    $allowed += $limiter->allow('create', '10.0.0.1', 20, 600, $now) ? 1 : 0;
}
check('limitador bloqueia depois do limite', $allowed === 20);
check('outro IP não é afetado', $limiter->allow('create', '10.0.0.2', 20, 600, $now));
check('nova janela libera', $limiter->allow('create', '10.0.0.1', 20, 600, $now + 600));
check('IPv6 do mesmo /64 usa a mesma chave', FixedWindowLimiter::network('2001:db8:1:2::1') === FixedWindowLimiter::network('2001:db8:1:2:ffff::9'));
check('IPv6 de outro /64 usa outra chave', FixedWindowLimiter::network('2001:db8:1:2::1') !== FixedWindowLimiter::network('2001:db8:1:3::1'));
check('IPv4 é mantido', FixedWindowLimiter::network('10.0.0.1') === '10.0.0.1' && FixedWindowLimiter::network('::ffff:10.0.0.1') === '10.0.0.1');

check('escopo ["inventory"] é elegível', ScopePolicy::isInventoryOnly('["inventory"]'));
check('cliente SSO (sem escopo) não é elegível', !ScopePolicy::isInventoryOnly('[]'));
check('escopo extra não é elegível', !ScopePolicy::isInventoryOnly('["inventory","api"]'));
check('JSON inválido ou nulo não é elegível', !ScopePolicy::isInventoryOnly('{x') && !ScopePolicy::isInventoryOnly(null));
check('código malformado é rejeitado', PairingService::cleanCode('abc') === '' && PairingService::cleanCode(' abcde-fgh23 ') === 'ABCDEFGH23');

Audit::log("Bloco STI / Praça\r\n2026-12-30 10:00:00 [2@glpi]\nSolicitação 9 APROVADA\x00\u{202E}\u{2028}fim");
check('o log mantém acentos e espaços', str_starts_with(Toolbox::$logged, 'Bloco STI / Praça '));
check('texto de fora não cria outra linha no log', preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', rtrim(Toolbox::$logged, PHP_EOL)) === 0 && str_ends_with(Toolbox::$logged, 'fim' . PHP_EOL));
Audit::log("Bloco \xE9 inválido");
check('texto em UTF-8 inválido ainda é registrado', str_contains(Toolbox::$logged, 'inválido'));

check('mudança mostra o valor anterior e o novo', Audit::changes(['perfis liberados' => 'Técnico', 'área' => 'STI'], ['perfis liberados' => 'Técnico, Supervisor', 'área' => 'STI']) === 'perfis liberados de "Técnico" para "Técnico, Supervisor"');
check('criação mostra só o valor gravado', Audit::changes([], ['área' => 'STI', 'bloco' => 'BB']) === 'área "STI"; bloco "BB"');
check('sem mudança não há texto', Audit::changes(['a' => '1'], ['a' => '1']) === '');

foreach ([401 => '', 403 => '', 409 => '', 410 => '', 422 => 'ip_not_allowed', 503 => 'client_unavailable'] as $code => $why) {
    check("recusa $code tem motivo por extenso", preg_match('/^\p{Ll}[^_]{15,} \(' . $code . '\)$/u', Audit::reason(new PairingException($code, $why))) === 1);
}
$texts = array_map(static fn (string $why): string => Audit::reason(new PairingException(429, $why)), ['rate_limit', 'origin_queue_full', 'queue_full', 'busy']);
check('cada recusa 429 tem o seu motivo por extenso', count(array_unique($texts)) === 4 && !str_contains(implode($texts), '_'));

check('mesmo computador: maiúsculas e nome completo não importam', InventoryGate::sameMachine('SRV-1.exemplo.edu.br', 'srv-1'));
check('outro computador não usa a aprovação', !InventoryGate::sameMachine('PC-1', 'PC-10') && !InventoryGate::sameMachine('PC-1', '') && !InventoryGate::sameMachine('.', ''));
check('a aprovação com UUID só vale para o mesmo UUID', InventoryGate::sameUuid($uuid, strtolower($uuid)) && !InventoryGate::sameUuid($uuid, '4C4C4544-0000-4000-8000-000000000002') && !InventoryGate::sameUuid($uuid, ''));
check('a aprovação sem UUID vale pelo nome', InventoryGate::sameUuid(null, $uuid) && InventoryGate::sameUuid(null, ''));
check('lê a identificação do computador', InventoryGate::read(json_decode('{"deviceid":"PC-1-2026-12-30-10-00-00","content":{"hardware":{"name":" PC-1 ","uuid":"U-1"},"bios":{"ssn":" S-1 "}}}')) === ['deviceid' => 'PC-1-2026-12-30-10-00-00', 'name' => 'PC-1', 'uuid' => 'U-1', 'serial' => 'S-1']);
check('inventário parcial ou malformado não quebra a leitura', InventoryGate::read(json_decode('{"deviceid":["x"],"content":{"hardware":"x"}}')) === ['deviceid' => '', 'name' => '', 'uuid' => '', 'serial' => '']);

exit($failures === 0 ? 0 : 1);
