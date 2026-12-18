<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

interface CredentialProvider
{
    /** @return array{client_id:string, client_secret:string}|null Null se o cliente não existe ou não é elegível. */
    public function find(string $clientIdentifier): ?array;

    /** O GLPI aceita o inventário deste IP com o cliente? Lista vazia ou cliente inexistente: sem restrição. */
    public function allowsIp(string $clientIdentifier, string $ip): bool;
}
