<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Instaladorinventarioplugin\Audit;
use GlpiPlugin\Instaladorinventarioplugin\Csrf;
use GlpiPlugin\Instaladorinventarioplugin\Db\AdminRepository;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbPolicy;
use GlpiPlugin\Instaladorinventarioplugin\Db\OAuthClients;
use GlpiPlugin\Instaladorinventarioplugin\Limits;
use GlpiPlugin\Instaladorinventarioplugin\Settings;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Configuração: interruptor, blocos (área e bloco -> cliente OAuth) e perfis autorizados por bloco. */
final class AdminController extends AbstractController
{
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

        $clients = (new OAuthClients())->eligible();
        $permissions = $repository->permissionsByBlock();
        $currentClient = $editingBlock['oauthclients_identifier'] ?? '';
        $canCreateClient = \Session::haveRight(\OAuthClient::$rightname, CREATE);

        return $this->render('@instaladorinventarioplugin/admin.html.twig', [
            'enabled' => Settings::enabled(),
            'server_url' => Settings::inventoryUrl(),
            'refuse_unapproved' => Settings::refusesUnapproved(),
            'limits' => Settings::limits(),
            'limit_spec' => Limits::SPEC,
            'limit_labels' => Limits::LABELS,
            'blocks' => $repository->blocks(),
            'areas' => $repository->areas(),
            'permissions' => $permissions,
            'profiles' => $repository->profiles(),
            'super_admins' => DbPolicy::superAdminProfiles(),
            'selected_profiles' => array_column($editingBlock ? ($permissions[$editingBlock['id']] ?? []) : [], 'profiles_id'),
            'clients' => $clients,
            'client_ips' => array_column($clients, 'allowed_ips', 'id'),
            'client_dropdown' => $this->clientDropdown(
                $clients[$currentClient]['id'] ?? 0,
                $currentClient !== '' && !isset($clients[$currentClient]),
                $canCreateClient
            ),
            'editing_block' => $editingBlock,
            'adding' => $editingBlock === null && $request->query->has('new'),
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
        $action = (string) $input->get('action');
        $error = match ($action) {
            'save_settings' => $this->saveSettings($input->has('enabled'), trim((string) $input->get('server_url')), $input->has('refuse_unapproved')),
            'save_limits' => $this->saveLimits($input->all()),
            'reset_limits' => $this->applyLimits(Limits::defaults()),
            'save_block' => $this->saveBlock($repository, $input),
            'set_block_active' => $this->setBlockActive($repository, $input),
            'delete_block' => $this->deleteBlock($repository, $input),
            default => 'Ação desconhecida.',
        };
        if ($error !== null) {
            \Session::addMessageAfterRedirect($error, false, ERROR);
        } else {
            \Session::addMessageAfterRedirect('Configuração salva.');
        }

        // Volta à aba da ação; se o bloco não foi salvo, o formulário reabre.
        $query = '';
        if ($error !== null && $action === 'save_block') {
            $editId = $this->blockId($input);
            $query = $editId !== false ? '?edit=' . $editId : '?new=1';
        }
        $tab = match ($action) {
            'save_settings' => 'geral',
            'save_limits', 'reset_limits' => 'limites',
            default => 'blocos',
        };

        return new RedirectResponse(Settings::webPath('/admin' . $query . '#' . $tab));
    }

    private function saveSettings(bool $enabled, string $serverUrl, bool $refuseUnapproved): ?string
    {
        if (!Settings::isValidInventoryUrl($serverUrl)) {
            return 'A URL de inventário precisa ser HTTPS, sem usuário, parâmetros ou fragmento.';
        }
        $read = static fn (): array => ['Aceitar solicitações' => Settings::enabled() ? 'sim' : 'não', 'URL de inventário' => Settings::inventoryUrl(),
            'Recusar computador novo sem aprovação' => Settings::refusesUnapproved() ? 'sim' : 'não'];
        $before = $read();
        Settings::save($enabled, $serverUrl, $refuseUnapproved);
        $this->logChange('Configuração geral ALTERADA', $before, $read());

        return null;
    }

    private function saveLimits(array $input): ?string
    {
        $limits = Limits::parseForm($input);
        if (is_string($limits)) {
            return $limits;
        }

        return $this->applyLimits($limits);
    }

    private function applyLimits(array $limits): ?string
    {
        $before = Settings::limits();
        Settings::saveLimits($limits);
        $this->logChange('Limites ALTERADOS', array_combine(Limits::LABELS, $before), array_combine(Limits::LABELS, $limits));

        return null;
    }

    /** Registra quem mudou e o valor anterior e o novo; salvar sem mudar nada não gera registro. */
    private function logChange(string $what, array $before, array $after): void
    {
        $changes = Audit::changes($before, $after);
        if ($changes !== '') {
            Audit::log(sprintf('%s por %s: %s.', $what, Audit::user((int) \Session::getLoginUserID()), $changes));
        }
    }

    /** @return array<string,string> o bloco como aparece no log; vazio se não existe */
    private function describeBlock(AdminRepository $repository, ?int $id): array
    {
        $block = $id === null ? null : $repository->findBlock($id);
        if ($block === null) {
            return [];
        }
        $name = static fn (string $itemtype, mixed $itemId): string => $itemId === null ? 'não definida'
            : (($item = new $itemtype())->getFromDB($itemId) ? $item->fields['completename'] : 'removida') . " (id $itemId)";

        return [
            'área' => $block['area'],
            'bloco' => $block['label'],
            'cliente OAuth' => (new OAuthClients())->eligible()[$block['oauthclients_identifier']]['name'] ?? 'indisponível',
            'entidade' => $name(\Entity::class, $block['entities_id']),
            'localização' => $name(\Location::class, $block['locations_id']),
            'perfis liberados' => implode(', ', array_column($repository->permissionsByBlock()[$id] ?? [], 'name')) ?: 'só Super-Admin',
            'situação' => $block['is_active'] ? 'ativo' : 'desativado',
        ];
    }

    private function saveBlock(AdminRepository $repository, InputBag $input): ?string
    {
        $id = $input->has('id') ? $this->blockId($input) : null;
        if ($id === false) {
            return 'ID de bloco inválido.';
        }
        $area = mb_substr(trim((string) $input->get('area')), 0, 255);
        $label = mb_substr(trim((string) $input->get('label')), 0, 255);
        $clientId = (int) $input->get('oauthclients_id');
        if ($area === '' || $label === '') {
            return 'Informe a área e o bloco.';
        }
        $client = array_key_first(array_filter((new OAuthClients())->eligible(), static fn ($c) => $c['id'] === $clientId));
        if ($client === null) {
            return 'Escolha um cliente OAuth ativo cujo único escopo seja "inventory".';
        }
        $profiles = array_map('intval', $input->all('profiles'));
        if (array_diff($profiles, array_keys($repository->profiles())) !== []) {
            return 'Perfil inexistente.';
        }
        $rules = ['entities_id' => $this->dropdownValue($input, \Entity::class), 'locations_id' => $this->dropdownValue($input, \Location::class)];
        if (in_array(false, $rules, true)) {
            return 'Entidade ou localização inexistente.';
        }
        if (($rules['entities_id'] !== null && !\Session::haveRight(\RuleImportEntity::$rightname, UPDATE))
            || ($rules['locations_id'] !== null && !\Session::haveRight(\RuleLocation::$rightname, UPDATE))) {
            return 'Seu perfil não pode alterar as regras de entidade ou de localização.';
        }

        $before = $this->describeBlock($repository, $id);
        $error = $repository->saveBlock($id, $area, $label, (string) $client, $rules, $profiles);
        // Também com erro: o bloco pode ter sido salvo sem as regras.
        if ($id !== null) {
            $this->logChange('Bloco ' . Audit::block($id) . ($before === [] ? ' CRIADO' : ' ALTERADO'), $before, $this->describeBlock($repository, $id));
        }

        return $error;
    }

    /** Item escolhido no dropdown do GLPI; null é "não definir" (-1 em entidades, onde 0 é a raiz; 0 nos demais). */
    private function dropdownValue(InputBag $input, string $itemtype): int|false|null
    {
        $name = $itemtype::getForeignKeyField();
        $value = filter_var($input->get($name), FILTER_VALIDATE_INT);
        if ($value === false || $value < ($itemtype === \Entity::class ? 0 : 1)) {
            return null;
        }

        return (new $itemtype())->getFromDB($value) ? $value : false;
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

        $before = $this->describeBlock($repository, $id);
        if (!$repository->setBlockActive($id, $input->get('is_active') === '1')) {
            return 'Não foi possível alterar o estado do bloco.';
        }
        $this->logChange('Bloco ' . Audit::block($id) . ' ALTERADO', $before, $this->describeBlock($repository, $id));

        return null;
    }

    private function deleteBlock(AdminRepository $repository, InputBag $input): ?string
    {
        $id = $this->blockId($input);
        if ($id === false || $repository->findBlock($id) === null) {
            return 'Bloco inexistente.';
        }
        $block = Audit::block($id);
        $repository->deleteBlock($id);
        Audit::log(sprintf('Bloco %s EXCLUÍDO por %s.', $block, Audit::user((int) \Session::getLoginUserID())));

        return null;
    }

    /**
     * Dropdown nativo do GLPI (busca e "i"), só com clientes elegíveis. O "+" nativo só existe para
     * CommonDropdown; aqui ele é acrescentado ao mesmo grupo de ícones e a largura do campo é recalculada.
     */
    private function clientDropdown(int $value, bool $unavailable, bool $canCreate): string
    {
        $html = \Dropdown::show(\OAuthClient::class, [
            'name' => 'oauthclients_id',
            'value' => $value,
            'rand' => 1,
            'width' => '100%',
            'display' => false,
            'required' => true,
            'emptylabel' => $unavailable ? 'Cliente atual indisponível — selecione outro' : 'Selecione',
            'condition' => ['is_active' => 1, 'scopes' => json_encode(['inventory']), 'grants' => ['LIKE', '%"client_credentials"%']],
            // Texto "Nome (IPs permitidos: ...)" montado no navegador a partir de client_ips (a lista aberta é ajustada no template).
            'templateSelection' => 'instaladorClientSelection',
        ]);
        $end = strrpos($html, '</div>');
        if (!$canCreate || $end === false) {
            return $html;
        }
        // Mesmo "+" que o GLPI 12 gera para CommonDropdown: o formulário nativo do cliente OAuth num modal.
        $label = htmlspecialchars(sprintf(__('Add a new %s'), \OAuthClient::getTypeName(1)), ENT_QUOTES);
        $plus = \Ajax::createIframeModalWindow('add_dropdown_oauthclients_id1', \OAuthClient::getFormURL(), ['display' => false])
            . '<button type="button" class="btn btn-outline-secondary" title="' . $label . '" data-bs-toggle="modal" data-bs-target="#add_dropdown_oauthclients_id1">'
            . '<i class="ti ti-plus" aria-hidden="true"></i><span class="visually-hidden">' . $label . '</span></button>';

        // O GLPI calcula a largura para 1 ícone ("i") e a grava escapada no JS do select2.
        $from = '(1 * 0.9em) + (18px * 1)';
        $to = '(2 * 0.9em) + (18px * 2)';

        return str_replace([$from, jsescape($from)], [$to, jsescape($to)], substr_replace($html, $plus, $end, 0));
    }
}
