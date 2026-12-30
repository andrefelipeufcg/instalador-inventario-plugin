<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

use GlpiPlugin\Instaladorinventarioplugin\Db\AdminRepository;

/** Log em português: cada linha se entende sozinha, com o nome gravado na hora e o id entre parênteses. */
final class Audit
{
    private const REASONS = [
        401 => 'a chave do dispositivo está ausente ou é inválida',
        403 => 'o perfil não está autorizado no bloco, o bloco está desativado ou quem aprovou perdeu o perfil',
        409 => 'o código é inválido ou a solicitação já foi aprovada ou excluída',
        410 => 'a solicitação expirou',
        'ip_not_allowed' => 'o IP não está entre os permitidos do cliente OAuth do bloco; a solicitação foi excluída',
        'client_unavailable' => 'o cliente OAuth do bloco está inexistente, inativo ou sem o grant "Client credentials"; a solicitação continua pendente',
        'rate_limit' => 'chamadas demais da mesma origem em pouco tempo',
        'origin_queue_full' => 'a origem atingiu o limite de solicitações pendentes',
        'queue_full' => 'o limite de solicitações pendentes foi atingido',
        'busy' => 'o banco de dados está ocupado',
    ];

    /** Nunca registrar secrets, chaves de dispositivo ou códigos completos. */
    public static function log(string $message): void
    {
        // Nomes vêm de fora: quebras de linha e caracteres invisíveis não podem forjar outra linha.
        $line = preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', mb_scrub($message, 'UTF-8'));
        \Toolbox::logInFile('instaladorinventarioplugin', $line . PHP_EOL);
    }

    public static function reason(PairingException $e): string
    {
        return sprintf('%s (%d)', self::REASONS[$e->reason] ?? self::REASONS[$e->status] ?? 'motivo não previsto', $e->status);
    }

    /**
     * O que mudou entre duas leituras; vazio se nada mudou.
     *
     * @param array<string, string|int> $before rótulo => valor; vazio na criação
     * @param array<string, string|int> $after
     */
    public static function changes(array $before, array $after): string
    {
        $changes = [];
        foreach (array_diff_assoc($after, $before) as $label => $value) {
            $changes[] = isset($before[$label]) ? "$label de \"$before[$label]\" para \"$value\"" : "$label \"$value\"";
        }

        return implode('; ', $changes);
    }

    /** Lê do banco, e não da sessão: a entrega ao computador e a limpeza não têm usuário conectado. */
    public static function user(int $usersId, int $profilesId = 0): string
    {
        global $DB;
        $user = $DB->request(['SELECT' => ['name', 'realname', 'firstname'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $usersId]])->current();
        $name = $user ? trim($user['firstname'] . ' ' . $user['realname']) : '';
        $text = $user ? sprintf('%s (login %s, id %d)', $name === '' ? $user['name'] : $name, $user['name'], $usersId) : "usuário removido (id $usersId)";
        if ($profilesId === 0) {
            return $text;
        }

        return sprintf('%s, perfil %s (id %d)', $text, (new AdminRepository())->profiles()[$profilesId] ?? 'removido', $profilesId);
    }

    public static function block(int $id): string
    {
        $block = (new AdminRepository())->findBlock($id);

        return $block ? "{$block['area']} / {$block['label']} (id $id)" : "inexistente (id $id)";
    }
}
