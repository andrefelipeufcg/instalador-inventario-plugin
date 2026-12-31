<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

use Glpi\Controller\InventoryController;
use Glpi\Error\ErrorHandler;
use Glpi\Inventory\Converter;
use GlpiPlugin\Instaladorinventarioplugin\Db\DbRequestStore;
use Symfony\Component\HttpFoundation\Request;

/** Um computador que ainda não está no GLPI só entra com uma aprovação do instalador. */
final class InventoryGate
{
    /** @var array{deviceid:string, name:string, uuid:string, serial:string, linked:int}|null computador do inventário em andamento */
    private static ?array $sent = null;

    public static function before(object $data): void
    {
        self::$sent = self::safely(static function () use ($data): array {
            $computer = self::read($data);

            // Lido agora: antes de gravar o computador, o GLPI já liga o agente a ele.
            return $computer + ['linked' => self::linkedComputer($computer['deviceid'])];
        });
    }

    /**
     * O GLPI chega aqui quando vai gravar o computador, depois de decidir pelas regras dele se cria ou atualiza.
     * A conferência fica aqui, e não antes, porque só as regras sabem se o computador é novo.
     * Só uma exceção cancela: o GLPI desfaz o inventário inteiro e devolve o texto ao agente.
     */
    public static function saving(\Computer $item): void
    {
        // Só o primeiro computador gravado é o do agente; os seguintes são as máquinas virtuais dele.
        [$computer, self::$sent] = [self::$sent, null];
        // Na lixeira conta como novo: o GLPI restauraria sozinho o computador que alguém excluiu.
        $new = $item->isNewItem() || $item->isDeleted();
        $refuses = static fn (): bool => ($new || !self::sameIdentity($computer, $item->fields)) && self::refuses($computer, $item);
        if ($computer !== null && self::safely($refuses) === true) {
            throw new \Exception('Computador sem aprovação. Rode o instalador do inventário e aprove o código no GLPI.');
        }
    }

    /** Com o inventário gravado, liga a aprovação ao computador: ela vale uma vez só. */
    public static function after(mixed $data): mixed
    {
        self::safely(static function () use ($data): void {
            $computer = self::read($data);
            $approvals = self::approvals($computer, self::sameNameApprovals($computer));
            $id = $approvals === [] ? 0 : self::linkedComputer($computer['deviceid']);
            if ($id > 0) {
                (new DbRequestStore())->linkApprovals($approvals, $id);
            }
        });

        return $data;
    }

    /**
     * Só vale para o que um agente envia: a importação de arquivo pela tela do GLPI fica de fora.
     * Uma falha nesta conferência não pode parar o inventário de todos os computadores.
     */
    private static function safely(callable $check): mixed
    {
        try {
            return InventoryController::$is_running ? $check() : null;
        } catch (\Throwable $e) {
            ErrorHandler::logCaughtException($e);

            return null;
        }
    }

    /** Sem número de série, o GLPI reconhece o computador só pelo nome; aqui é preciso mais uma prova. */
    private static function sameIdentity(array $computer, array $saved): bool
    {
        return $computer['linked'] === (int) $saved['id']
            || ($computer['serial'] !== '' && $computer['serial'] === (string) $saved['serial'])
            || ($computer['uuid'] !== '' && in_array(strtolower((string) $saved['uuid']), \ItemVirtualMachine::getUUIDRestrictCriteria($computer['uuid']), true));
    }

    private static function refuses(array $computer, \Computer $item): bool
    {
        global $GLPI_CACHE;
        $sameName = self::sameNameApprovals($computer);
        if (self::approvals($computer, $sameName) !== []) {
            return false;
        }
        $refuse = Settings::refusesUnapproved();
        // O agente tenta de novo sozinho: um registro por computador a cada 10 minutos basta.
        // No cache, e não no banco: a recusa desfaz o que foi gravado durante o inventário.
        $logged = 'instaladorinventarioplugin_' . md5($computer['deviceid']);
        if (!$GLPI_CACHE->has($logged)) {
            $GLPI_CACHE->set($logged, true, 600);
            Audit::log(sprintf('Inventário SEM APROVAÇÃO %s. O computador %s, IP %s, %s e %s.',
                $refuse ? 'RECUSADO' : 'ACEITO (a recusa está desligada na administração)', $computer['name'] ?: $computer['deviceid'], Request::createFromGlobals()->getClientIp(),
                match (true) {
                    $item->isNewItem() => 'não está no GLPI',
                    $item->isDeleted() => 'está na lixeira do GLPI',
                    default => 'tem só o nome em comum com um computador do GLPI',
                },
                self::reason($computer, $item, $sameName)));
        }

        return $refuse;
    }

    /** Por que nenhuma aprovação serve para este computador. */
    private static function reason(array $computer, \Computer $item, array $sameName): string
    {
        if ($sameName !== []) {
            return 'há um código aprovado com esse nome, mas ' . ($computer['uuid'] === ''
                ? 'o inventário veio sem UUID e não dá para confirmar que é o mesmo computador'
                : 'o instalador rodou em outro computador (UUID diferente)');
        }
        $last = (new DbRequestStore())->lastApproval($computer['name']);
        $days = Settings::limits()['approval_ttl_days'];

        return match (true) {
            // Não foi usada e também não serve mais: passou do prazo.
            $last !== null && $last['computers_id'] === null => sprintf('o código aprovado com esse nome passou do prazo de %d %s', $days, $days === 1 ? 'dia' : 'dias'),
            $item->isDeleted() => 'precisa de um novo código do instalador',
            $last !== null => 'o código aprovado com esse nome já foi usado; é preciso um novo',
            default => 'não foi aprovado pelo instalador',
        };
    }

    /** @return array{deviceid:string, name:string, uuid:string, serial:string} */
    public static function read(object $data): array
    {
        if ($data instanceof \SimpleXMLElement) {
            // Agentes antigos enviam XML; é a mesma conversão que o GLPI faz logo depois.
            $data = json_decode((new Converter())->convert($data->asXML()));
        }
        $text = static fn (mixed $value): string => is_string($value) ? trim($value) : '';

        return [
            'deviceid' => $text($data->deviceid ?? null),
            'name' => $text($data->content->hardware->name ?? null),
            'uuid' => $text($data->content->hardware->uuid ?? null),
            'serial' => $text($data->content->bios->ssn ?? null),
        ];
    }

    /** Só a primeira parte do nome: o instalador pode informar o nome completo, e o agente, o curto. */
    public static function sameMachine(string $a, string $b): bool
    {
        $short = static fn (string $name): string => mb_strtolower(explode('.', $name)[0]);

        return $short($a) !== '' && $short($a) === $short($b);
    }

    /** O instalador antigo, e o computador que não informa o UUID, pedem a aprovação só com o nome. */
    public static function sameUuid(?string $approved, string $sent): bool
    {
        return $approved === null || strcasecmp($approved, $sent) === 0;
    }

    /** Computador ligado ao agente; 0 se nenhum. */
    private static function linkedComputer(string $deviceId): int
    {
        global $DB;
        $agent = $DB->request(['SELECT' => ['items_id'], 'FROM' => 'glpi_agents', 'WHERE' => ['deviceid' => $deviceId, 'itemtype' => \Computer::class]])->current();

        return (int) ($agent['items_id'] ?? 0);
    }

    /** @return list<int> destas aprovações, as que são deste computador */
    private static function approvals(array $computer, array $sameName): array
    {
        return array_keys(array_filter($sameName, static fn (?string $uuid): bool => self::sameUuid($uuid, $computer['uuid'])));
    }

    /** @return array<int, ?string> aprovações ainda não usadas com o nome deste computador: id => UUID */
    private static function sameNameApprovals(array $computer): array
    {
        return (new DbRequestStore())->unusedApprovals($computer['name'], time() - Settings::limits()['approval_ttl_days'] * 86400);
    }
}
