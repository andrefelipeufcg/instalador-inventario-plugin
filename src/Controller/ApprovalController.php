<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Instaladorinventarioplugin\Audit;
use GlpiPlugin\Instaladorinventarioplugin\Csrf;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbPolicy;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbRequestStore;
use GlpiPlugin\Instaladorinventarioplugin\PairingException;
use GlpiPlugin\Instaladorinventarioplugin\PairingService;
use GlpiPlugin\Instaladorinventarioplugin\Services;
use GlpiPlugin\Instaladorinventarioplugin\Settings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Tela do técnico: conferir o computador e escolher a área e o bloco. */
final class ApprovalController extends AbstractController
{
    public const PATH = '/aprove';

    #[Route(self::PATH, name: 'aprove', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_CENTRAL_ACCESS)]
    public function show(Request $request): Response
    {
        $choices = (new DbPolicy())->blocksFor($this->profileId());
        $code = PairingService::cleanCode((string) $request->query->get('codigo'));
        $pending = null;
        $message = null;
        if ($code !== '' && $choices !== []) {
            if (!Services::limiter()->allow('review', 'u' . $this->userId(), Settings::limits()['review_limit_per_minute'], 60, time())) {
                $message = 'Muitas consultas seguidas. Aguarde um minuto.';
            } else {
                $pending = Services::pairing()->review($code, time());
                $message = $pending === null ? $this->unavailable($code) : null;
            }
        }

        return $this->page($choices, $code, $pending, (string) $request->query->get('area'), $message);
    }

    #[Route(self::PATH, name: 'aprove_submit', methods: ['POST'])]
    #[SecurityStrategy(Firewall::STRATEGY_CENTRAL_ACCESS)]
    public function submit(Request $request): Response
    {
        if (!Csrf::valid((string) $request->request->get('csrf'))) {
            throw new AccessDeniedHttpException();
        }
        $choices = (new DbPolicy())->blocksFor($this->profileId());
        if ((string) $request->request->get('action') === 'delete') {
            if (!\Session::haveRight('config', UPDATE) || $choices === []) {
                throw new AccessDeniedHttpException();
            }
            $code = PairingService::cleanCode((string) $request->request->get('codigo'));
            $deleted = $code !== '' && (new DbRequestStore())->deletePending($code);
            if ($deleted) {
                Audit::log('request_deleted', ['user' => $this->userId(), 'profile' => $this->profileId()]);
            }
            $message = $deleted ? 'Solicitação removida da fila.' : 'Código inválido, aprovado ou expirado.';

            return $this->page($choices, '', null, '', $message);
        }
        $message = null;
        $tag = (string) $request->request->get('destination');
        $code = (string) $request->request->get('codigo');
        $reviewed = Services::pairing()->review($code, time());
        try {
            Services::pairing()->aprove($code, $tag, $this->userId(), $this->profileId(), time());
            Audit::log('aprove', ['user' => $this->userId(), 'profile' => $this->profileId(), 'tag' => $tag,
                'machine' => $reviewed['machine'] ?? '', 'ip' => $reviewed['ip'] ?? '']);
        } catch (PairingException $e) {
            $message = match ($e->status) {
                409 => 'Código inválido, aprovado ou expirado.',
                410 => $this->unavailable($code),
                default => 'Seu perfil não pode autorizar este bloco.',
            };
            Audit::log('approval_refused', ['user' => $this->userId(), 'tag' => $tag, 'status' => $e->status]);
        }

        return $this->page($choices, '', null, '', $message, authorizationRegistered: $message === null);
    }

    private function unavailable(string $code): string
    {
        return Services::pairing()->isExpired($code, time())
            ? 'Esta solicitação expirou. Inicie novamente a instalação no computador.'
            : 'Código inválido, aprovado ou expirado.';
    }

    /** @param array<string, array<string,string>> $choices */
    private function page(array $choices, string $code, ?array $pending, string $area, ?string $message, bool $authorizationRegistered = false): Response
    {
        global $CFG_GLPI;

        $areas = [];
        foreach ($choices as $block) {
            $areas[$block['area']] = $block['area_label'];
        }
        $area = isset($areas[$area]) ? $area : null;
        $leaves = array_filter($choices, static fn (array $b): bool => $b['area'] === $area);
        $canConfigure = \Session::haveRight('config', UPDATE);
        $showQueue = $canConfigure && $choices !== [] && $pending === null && !$authorizationRegistered;

        $response = $this->render('@instaladorinventarioplugin/aprove.html.twig', [
            'choices' => $choices, 'code' => $code, 'pending' => $pending, 'message' => $message,
            'authorization_registered' => $authorizationRegistered,
            'show_pending_installations' => $showQueue,
            'pending_installations' => $showQueue ? (new DbRequestStore())->listPending(time()) : [],
            'areas' => $areas, 'area' => $area, 'leaves' => $leaves,
            'action_url' => Settings::webPath(self::PATH),
            'back_url' => $canConfigure
                ? Settings::webPath('/admin')
                : $CFG_GLPI['root_doc'] . '/front/central.php',
            'csrf' => Csrf::token(), 'glpi_csrf' => Csrf::glpiToken(),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function profileId(): int
    {
        return (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
    }

    private function userId(): int
    {
        return (int) \Session::getLoginUserID();
    }
}
