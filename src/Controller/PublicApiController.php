<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Instaladorinventarioplugin\Audit;
use GlpiPlugin\Instaladorinventarioplugin\FixedWindowLimiter;
use GlpiPlugin\Instaladorinventarioplugin\PairingException;
use GlpiPlugin\Instaladorinventarioplugin\Services;
use GlpiPlugin\Instaladorinventarioplugin\Settings;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Rotas anônimas usadas pelo instalador. Elas nunca entregam credenciais sem uma aprovação
 * prévia de técnico autenticado e só aceitam a chave aleatória do dispositivo.
 */
final class PublicApiController extends AbstractController
{
    private const MAX_BODY = 4096;

    #[Route('/api/requests', name: 'api_requests', methods: ['GET', 'POST'])]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
    public function create(Request $request): Response
    {
        $limits = Settings::limits();

        return $this->guard($request, 'create', $limits['create_limit'], $limits['create_window_minutes'] * 60, function (int $now) use ($request): array {
            $data = $this->jsonBody($request);
            $machine = is_array($data) ? ($data['machine'] ?? null) : null;
            $uuid = is_array($data) ? ($data['uuid'] ?? null) : null;
            if (!is_string($machine) || ($uuid !== null && !is_string($uuid))) {
                throw new PairingException(400);
            }
            $created = Services::pairing()->create($machine, (string) $request->getClientIp(), $now, $uuid);
            $pending = Services::pairing()->review($created['code'], $now);
            Audit::log(sprintf('Solicitação %d CRIADA pelo computador %s, IP %s. Aguarda aprovação até %s.',
                $pending['id'] ?? 0, $machine, $request->getClientIp(), date('d/m/Y H:i:s', $now + $created['expires_in'])));

            return [201, $created];
        });
    }

    #[Route('/api/claim', name: 'api_claim', methods: ['GET', 'POST'])]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
    public function claim(Request $request): Response
    {
        return $this->guard($request, 'claim', Settings::limits()['claim_limit_per_minute'], 60, function (int $now) use ($request): array {
            // O corpo vem primeiro: Apache + PHP-FPM costuma descartar o cabeçalho Authorization.
            $data = $this->jsonBody($request);
            $device = is_array($data) && is_string($data['device'] ?? null) ? $data['device'] : '';
            if ($device === '') {
                $auth = (string) $request->headers->get('Authorization', '');
                $device = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
            }
            if ($device === '') {
                throw new PairingException(401);
            }
            $result = Services::pairing()->claim($device, $now, (string) $request->getClientIp());
            if ($result['status'] === 'pending') {
                return [202, ['status' => 'pending']];
            }
            $row = $result['request'];
            Audit::log(sprintf('Solicitação %d ENTREGUE ao computador %s, IP %s, que recebeu a configuração do agente. Bloco: %s. Aprovada por %s.',
                $row['id'], $row['machine'], $request->getClientIp(), Audit::block($row['blocks_id']), Audit::user($row['users_id'], $row['profiles_id'])));

            return [200, $result['config']];
        });
    }

    /** @param callable(int): array{0:int, 1:array<string,mixed>} $handler */
    private function guard(Request $request, string $bucket, int $limit, int $window, callable $handler): JsonResponse
    {
        $now = time();
        $ip = (string) ($request->getClientIp() ?? 'unknown');
        try {
            if (!$request->isMethod('POST')) {
                // Evita o 500 do roteador para método errado.
                throw new PairingException(405);
            }
            if (!Settings::enabled()) {
                throw new PairingException(503);
            }
            if (!Services::limiter()->allow($bucket, FixedWindowLimiter::network($ip), $limit, $window, $now)) {
                throw new PairingException(429, 'rate_limit', FixedWindowLimiter::retryAfter($window, $now));
            }
            [$status, $body] = $handler($now);
        } catch (PairingException $e) {
            if (in_array($e->status, [401, 403, 429], true)) {
                $this->logRefusal($ip, $bucket, $e, $now);
            }
            [$status, $body] = [$e->status, ['error' => $e->status] + ($e->reason === '' ? [] : ['reason' => $e->reason])];
            $retryAfter = $e->retryAfter;
        }
        $response = new JsonResponse($body, $status);
        if (!empty($retryAfter)) {
            $response->headers->set('Retry-After', (string) $retryAfter);
        }
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /** Uma linha por origem e motivo a cada 10 minutos; a fila cheia é registrada uma vez, sem separar por origem. */
    private function logRefusal(string $ip, string $route, PairingException $e, int $now): void
    {
        $origin = $e->reason === 'queue_full' ? '' : FixedWindowLimiter::network($ip);
        if (Services::limiter()->allow('log', md5("$route|{$e->status}|{$e->reason}|$origin"), 1, 600, $now)) {
            Audit::log(sprintf('Chamada do instalador RECUSADA ao %s. IP %s. Motivo: %s.',
                $route === 'create' ? 'pedir a instalação' : 'consultar a aprovação', $ip, Audit::reason($e)));
        }
    }

    private function jsonBody(Request $request): mixed
    {
        $contentType = strtolower((string) $request->headers->get('Content-Type', ''));
        if (!str_starts_with($contentType, 'application/json')) {
            throw new PairingException(415);
        }
        $raw = $request->getContent();
        if (strlen($raw) > self::MAX_BODY) {
            throw new PairingException(413);
        }
        try {
            return json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new PairingException(400);
        }
    }
}
