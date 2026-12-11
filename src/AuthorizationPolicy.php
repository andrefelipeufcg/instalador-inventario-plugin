<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

interface AuthorizationPolicy
{
    /**
     * Blocos ativos que o perfil pode autorizar, indexados pela etiqueta.
     *
     * @return array<string, array{label:string, area:string, area_label:string, client:string}>
     */
    public function blocksFor(int $profilesId): array;

    /** Usuário ativo que ainda tem o perfil em alguma entidade. */
    public function userHasProfile(int $usersId, int $profilesId): bool;
}
