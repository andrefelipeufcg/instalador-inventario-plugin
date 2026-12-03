<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Instaladorinventarioplugin\Audit;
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
        return $this->guard($request, 'create', 20, 600, function (int $now) use ($request): array {
            $data = $this->jsonBody($request);
            $machine = is_array($data) ? ($data['machine'] ?? null) : null;
            if (!is_string($machine)) {
                throw new PairingException(400);
            }
            $created = Services::pairing()->create($machine, (string) $request->getClientIp(), $now);
            Audit::log('request_created', ['ip' => $request->getClientIp(), 'machine' => $machine]);

            return [201, $created];
        });
    }

    #[Route('/api/claim', name: 'api_claim', methods: ['GET', 'POST'])]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
    public function claim(Request $request): Response
    {
        return $this->guard($request, 'claim', 120, 60, function (int $now) use ($request): array {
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
            $result = Services::pairing()->claim($device, $now);
            if ($result['status'] === 'pending') {
                return [202, ['status' => 'pending']];
            }
            Audit::log('credential_delivered', ['ip' => $request->getClientIp(), 'tag' => $result['config']['tag']]);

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
            if (!Services::limiter()->allow($bucket, $ip, $limit, $window, $now)) {
                Audit::log('throttled', ['ip' => $ip, 'route' => $bucket]);
                throw new PairingException(429);
            }
            [$status, $body] = $handler($now);
        } catch (PairingException $e) {
            if (in_array($e->status, [401, 403, 429], true)) {
                Audit::log('denied', ['ip' => $ip, 'route' => $bucket, 'status' => $e->status]);
            }
            [$status, $body] = [$e->status, ['error' => $e->status]];
        }
        $response = new JsonResponse($body, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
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
