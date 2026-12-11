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
use GlpiPlugin\Instaladorinventarioplugin\Limits;
use GlpiPlugin\Instaladorinventarioplugin\Settings;
use Symfony\Component\HttpFoundation\InputBag;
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
    public function show(Request $request): Response
    {
        global $CFG_GLPI;
        \Session::checkRight('config', UPDATE);
        $repository = new AdminRepository();
        $editId = $this->blockId($request->query, 'edit');
        $editingBlock = $editId !== false ? $repository->findBlock($editId) : null;
        if ($request->query->has('edit') && $editingBlock === null) {
            \Session::addMessageAfterRedirect('Bloco inexistente.', false, ERROR);

            return new RedirectResponse(Settings::webPath('/admin'));
        }

        return $this->render('@instaladorinventarioplugin/admin.html.twig', [
            'enabled' => Settings::enabled(),
            'server_url' => Settings::inventoryUrl(),
            'limits' => Settings::limits(),
            'limit_spec' => Limits::SPEC,
            'limit_labels' => Limits::LABELS,
            'blocks' => $repository->blocks(),
            'permissions' => $repository->permissionsByTag(),
            'profiles' => $repository->profiles(),
            'clients' => (new OAuthClients())->eligible(),
            'editing_block' => $editingBlock,
            'action_url' => Settings::webPath('/admin'),
            'approval_url' => Settings::webPath(ApprovalController::PATH),
            'back_url' => $CFG_GLPI['root_doc'] . '/front/central.php',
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
        $action = (string) $input->get('action');
        $error = match ($action) {
            'save_settings' => $this->saveSettings($input->has('enabled'), trim((string) $input->get('server_url'))),
            'save_limits' => $this->saveLimits($input->all()),
            'reset_limits' => $this->done(fn () => $this->applyLimits(Limits::defaults())),
            'save_block' => $this->saveBlock($repository, $input),
            'set_block_active' => $this->setBlockActive($repository, $input),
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

        $editId = $error !== null && $action === 'save_block' ? $this->blockId($input) : false;
        $suffix = $editId !== false ? '?edit=' . $editId . '#block-form' : '';

        return new RedirectResponse(Settings::webPath('/admin' . $suffix));
    }

    private function saveSettings(bool $enabled, string $serverUrl): ?string
    {
        if (!Settings::isValidInventoryUrl($serverUrl)) {
            return 'A URL de inventário precisa ser HTTPS, sem usuário, parâmetros ou fragmento.';
        }
        Settings::save($enabled, $serverUrl);

        return null;
    }

    private function saveLimits(array $input): ?string
    {
        $limits = Limits::parseForm($input);
        if (is_string($limits)) {
            return $limits;
        }
        $this->applyLimits($limits);

        return null;
    }

    /** Grava e registra no log quem alterou cada limite (o log do GLPI acrescenta data e usuário). */
    private function applyLimits(array $limits): void
    {
        $changed = array_diff_assoc($limits, Settings::limits());
        Settings::saveLimits($limits);
        Audit::log('limits_change', ['user' => \Session::getLoginUserID()] + $changed);
    }

    private function saveBlock(AdminRepository $repository, InputBag $input): ?string
    {
        $id = $input->has('id') ? $this->blockId($input) : null;
        if ($id === false) {
            return 'ID de bloco inválido.';
        }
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
        return $repository->saveBlock($id, $tag, mb_substr($label, 0, 255), $area, mb_substr($areaLabel, 0, 255), $client);
    }

    private function blockId(InputBag $input, string $key = 'id'): int|false
    {
        return filter_var($input->get($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }

    private function setBlockActive(AdminRepository $repository, InputBag $input): ?string
    {
        $id = $this->blockId($input);
        if ($id === false || $repository->findBlock($id) === null) {
            return 'Bloco inexistente.';
        }

        return $repository->setBlockActive($id, $input->get('is_active') === '1')
            ? null : 'Não foi possível alterar o estado do bloco.';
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
