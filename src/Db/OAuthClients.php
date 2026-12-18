<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Db;

use GlpiPlugin\Instaladorinventarioplugin\CredentialProvider;
use GlpiPlugin\Instaladorinventarioplugin\ScopePolicy;

final class OAuthClients implements CredentialProvider
{
    public function find(string $clientIdentifier): ?array
    {
        global $DB;
        $row = $DB->request([
            'FROM' => 'glpi_oauthclients',
            'WHERE' => ['identifier' => $clientIdentifier, 'is_active' => 1],
        ])->current();
        if (!$row || !self::usable($row)) {
            return null;
        }
        // Leitura do cliente OAuth no momento da entrega.
        $secret = (string) (new \GLPIKey())->decrypt((string) $row['secret']);

        return $secret === '' ? null : ['client_id' => $row['identifier'], 'client_secret' => $secret];
    }

    public function allowsIp(string $clientIdentifier, string $ip): bool
    {
        global $DB;
        $row = $DB->request(['SELECT' => ['allowed_ips'], 'FROM' => 'glpi_oauthclients', 'WHERE' => ['identifier' => $clientIdentifier]])->current();
        if ($row === null) {
            return false;
        }
        $allowed = trim((string) $row['allowed_ips']);

        // Mesma regra do GLPI: lista separada por vírgulas, com IPs ou faixas CIDR.
        return $allowed === '' || \Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, array_map('trim', explode(',', $allowed)));
    }

    /**
     * Clientes elegíveis para o administrador escolher. Nunca inclui o secret.
     *
     * @return array<string, array{id:int, name:string, allowed_ips:string}> identificador => dados exibíveis
     */
    public function eligible(): array
    {
        global $DB;
        $clients = [];
        foreach ($DB->request(['SELECT' => ['id', 'identifier', 'name', 'scopes', 'grants', 'allowed_ips'], 'FROM' => 'glpi_oauthclients', 'WHERE' => ['is_active' => 1], 'ORDER' => 'name']) as $row) {
            if (self::usable($row)) {
                $clients[$row['identifier']] = ['id' => (int) $row['id'], 'name' => $row['name'], 'allowed_ips' => trim((string) $row['allowed_ips'])];
            }
        }

        return $clients;
    }

    /** Só o escopo inventory e o grant client_credentials, com que o agente pede o token; sem ele o inventário falharia. */
    private static function usable(array $row): bool
    {
        return ScopePolicy::isInventoryOnly($row['scopes'])
            && in_array('client_credentials', (array) (json_decode((string) $row['grants'], true) ?? []), true);
    }
}
