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
            if ($choices === []) {
                throw new AccessDeniedHttpException();
            }
            $code = PairingService::cleanCode((string) $request->request->get('codigo'));
            // Lida antes de apagar; 0 inclui a que acabou de expirar, que também pode ser excluída.
            $pending = Services::pairing()->review($code, 0);
            $deleted = $pending !== null && (new DbRequestStore())->deletePending($code);
            if ($deleted) {
                Audit::log(sprintf('Solicitação %d EXCLUÍDA por %s. Computador: %s, IP %s, pedida em %s.', $pending['id'],
                    $this->actor(), $pending['machine'], $pending['ip'], date('d/m/Y H:i:s', $pending['created'])));
            }
            $message = $deleted ? 'Solicitação removida da fila.' : 'Código inválido, aprovado ou expirado.';

            return $this->page($choices, '', null, '', $message);
        }
        $message = null;
        $refused = false;
        $blockId = (int) $request->request->get('destination');
        $code = (string) $request->request->get('codigo');
        // 0 inclui a que acabou de expirar, para o log dizer qual era.
        $reviewed = Services::pairing()->review($code, 0);
        $subject = $reviewed === null ? 'Aprovação' : "Solicitação {$reviewed['id']}";
        $details = 'Bloco: ' . Audit::block($blockId) . '.' . ($reviewed === null ? '' : " Computador: {$reviewed['machine']}, IP {$reviewed['ip']}.");
        try {
            Services::pairing()->aprove($code, $blockId, $this->userId(), $this->profileId(), time());
            Audit::log("$subject APROVADA por {$this->actor()}. $details");
        } catch (PairingException $e) {
            $block = $choices[$blockId] ?? null;
            // A solicitação foi excluída: não há o que fazer nesta tela, que mostra só o resultado.
            $refused = $e->status === 422;
            $message = match ($e->status) {
                409 => 'Código inválido, aprovado ou expirado.',
                410 => $this->unavailable($code),
                422 => sprintf(
                    'O IP %s deste computador não está entre os IPs permitidos do cliente OAuth de %s / %s, então o GLPI recusaria o inventário. '
                    . 'A solicitação foi excluída e a instalação foi interrompida. Confira a área e o bloco, ou peça a um administrador para incluir o IP no cliente OAuth, e inicie a instalação de novo.',
                    $reviewed['ip'] ?? '',
                    $block['area'] ?? '',
                    $block['label'] ?? ''
                ),
                503 => sprintf(
                    'O cliente OAuth de %s / %s está inexistente, inativo ou sem o grant "Client credentials", então o computador não receberia as credenciais. '
                    . 'A solicitação continua pendente: escolha outro bloco ou peça a um administrador para corrigir o cliente OAuth do bloco.',
                    $block['area'] ?? '',
                    $block['label'] ?? ''
                ),
                default => 'Seu perfil não pode autorizar este bloco.',
            };
            Audit::log("$subject RECUSADA. Quem tentou aprovar: {$this->actor()}. $details Motivo: " . Audit::reason($e) . '.');
        }

        return $this->page($choices, '', null, '', $message, authorizationRegistered: $message === null, refused: $refused);
    }

    private function unavailable(string $code): string
    {
        return Services::pairing()->isExpired($code, time())
            ? 'Esta solicitação expirou. Inicie novamente a instalação no computador.'
            : 'Código inválido, aprovado ou expirado.';
    }

    /** @param array<int, array<string,string>> $choices */
    private function page(array $choices, string $code, ?array $pending, string $area, ?string $message, bool $authorizationRegistered = false, bool $refused = false): Response
    {
        global $CFG_GLPI;

        $areas = array_values(array_unique(array_column($choices, 'area')));
        $area = in_array($area, $areas, true) ? $area : null;
        $leaves = array_filter($choices, static fn (array $b): bool => $b['area'] === $area);
        $canConfigure = \Session::haveRight('config', UPDATE);
        $showQueue = $choices !== [] && $pending === null && !$authorizationRegistered && !$refused;

        $response = $this->render('@instaladorinventarioplugin/aprove.html.twig', [
            'choices' => $choices, 'code' => $code, 'pending' => $pending, 'message' => $message,
            'authorization_registered' => $authorizationRegistered, 'refused' => $refused,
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

    private function actor(): string
    {
        return Audit::user($this->userId(), $this->profileId());
    }

    private function userId(): int
    {
        return (int) \Session::getLoginUserID();
    }
}
