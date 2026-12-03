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
        if (!$row || !ScopePolicy::isInventoryOnly($row['scopes'])) {
            return null;
        }
        // O GLPI guarda o secret cifrado com a glpicrypt.key; a leitura em texto só acontece na entrega.
        $secret = (string) (new \GLPIKey())->decrypt((string) $row['secret']);

        return $secret === '' ? null : ['client_id' => $row['identifier'], 'client_secret' => $secret];
    }

    /**
     * Clientes elegíveis para o administrador escolher. Nunca inclui o secret.
     *
     * @return array<string, array{name:string, allowed_ips:string}> identificador => dados exibíveis
     */
    public function eligible(): array
    {
        global $DB;
        $clients = [];
        foreach ($DB->request(['SELECT' => ['identifier', 'name', 'scopes', 'allowed_ips'], 'FROM' => 'glpi_oauthclients', 'WHERE' => ['is_active' => 1], 'ORDER' => 'name']) as $row) {
            if (ScopePolicy::isInventoryOnly($row['scopes'])) {
                $clients[$row['identifier']] = ['name' => $row['name'], 'allowed_ips' => trim((string) $row['allowed_ips'])];
            }
        }

        return $clients;
    }
}
