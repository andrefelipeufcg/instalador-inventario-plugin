<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Instaladorinventarioplugin\Audit;
use GlpiPlugin\Instaladorinventarioplugin\Csrf;
use GlpiPlugin\Instaladorinventarioplugin\Db\AdminRepository;
use GlpiPlugin\Instaladorinventarioplugin\Db\OAuthClients;
use GlpiPlugin\Instaladorinventarioplugin\Settings;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Configuração: interruptor, blocos (etiqueta -> cliente OAuth) e perfis autorizados por bloco. */
final class AdminController extends AbstractController
{
    private const SLUG = '/^[A-Za-z0-9_-]{1,64}\z/';

    #[Route('/admin', name: 'admin', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_CENTRAL_ACCESS)]
    public function show(): Response
    {
        \Session::checkRight('config', UPDATE);
        $repository = new AdminRepository();

        return $this->render('@instaladorinventarioplugin/admin.html.twig', [
            'enabled' => Settings::enabled(),
            'server_url' => Settings::inventoryUrl(),
            'blocks' => $repository->blocks(),
            'permissions' => $repository->permissionsByTag(),
            'profiles' => $repository->profiles(),
            'clients' => (new OAuthClients())->eligible(),
            'action_url' => Settings::webPath('/admin'),
            'approval_url' => Settings::webPath(ApprovalController::PATH),
            'csrf' => Csrf::token(), 'glpi_csrf' => Csrf::glpiToken(),
        ]);
    }

    #[Route('/admin', name: 'admin_submit', methods: ['POST'])]
    #[SecurityStrategy(Firewall::STRATEGY_CENTRAL_ACCESS)]
    public function submit(Request $request): Response
    {
        \Session::checkRight('config', UPDATE);
        if (!Csrf::valid((string) $request->request->get('csrf'))) {
            throw new AccessDeniedHttpException();
        }
        $repository = new AdminRepository();
        $input = $request->request;
        $tag = (string) $input->get('tag');
        $error = match ((string) $input->get('action')) {
            'save_settings' => $this->saveSettings($input->has('enabled'), trim((string) $input->get('server_url'))),
            'save_block' => $this->saveBlock($repository, $input),
            'delete_block' => $this->guardTag($repository, $tag) ?? $this->done(fn () => $repository->deleteBlock($tag)),
            'grant' => $this->grant($repository, (int) $input->get('profiles_id'), $tag, true),
            'revoke' => $this->grant($repository, (int) $input->get('profiles_id'), $tag, false),
            default => 'Ação desconhecida.',
        };
        if ($error !== null) {
            \Session::addMessageAfterRedirect($error, false, ERROR);
        } else {
            Audit::log('admin_change', ['user' => \Session::getLoginUserID(), 'action' => $input->get('action')]);
            \Session::addMessageAfterRedirect('Configuração salva.');
        }

        return new RedirectResponse(Settings::webPath('/admin'));
    }

    private function saveSettings(bool $enabled, string $serverUrl): ?string
    {
        if (!Settings::isValidInventoryUrl($serverUrl)) {
            return 'A URL de inventário precisa ser HTTPS, sem usuário, parâmetros ou fragmento.';
        }
        Settings::save($enabled, $serverUrl);

        return null;
    }

    private function saveBlock(AdminRepository $repository, \Symfony\Component\HttpFoundation\InputBag $input): ?string
    {
        $tag = (string) $input->get('tag');
        $area = (string) $input->get('area');
        $client = (string) $input->get('client');
        $label = trim((string) $input->get('label'));
        $areaLabel = trim((string) $input->get('area_label'));
        if (preg_match(self::SLUG, $tag) !== 1 || preg_match(self::SLUG, $area) !== 1 || $label === '' || $areaLabel === '') {
            return 'Etiqueta e área aceitam letras, números, "-" e "_"; os rótulos são obrigatórios.';
        }
        if (!array_key_exists($client, (new OAuthClients())->eligible())) {
            return 'Escolha um cliente OAuth ativo cujo único escopo seja "inventory".';
        }
        $repository->saveBlock($tag, mb_substr($label, 0, 255), $area, mb_substr($areaLabel, 0, 255), $client, $input->has('is_active'));

        return null;
    }

    private function guardTag(AdminRepository $repository, string $tag): ?string
    {
        return $repository->blockExists($tag) ? null : 'Bloco inexistente.';
    }

    private function grant(AdminRepository $repository, int $profilesId, string $tag, bool $grant): ?string
    {
        if (!isset($repository->profiles()[$profilesId]) || !$repository->blockExists($tag)) {
            return 'Perfil ou bloco inexistente.';
        }
        $grant ? $repository->grant($profilesId, $tag) : $repository->revoke($profilesId, $tag);

        return null;
    }

    private function done(callable $action): ?string
    {
        $action();

        return null;
    }
}
