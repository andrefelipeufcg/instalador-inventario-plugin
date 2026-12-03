<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

interface CredentialProvider
{
    /** @return array{client_id:string, client_secret:string}|null Null se o cliente não existe ou não é elegível. */
    public function find(string $clientIdentifier): ?array;
}
