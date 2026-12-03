<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

final class PairingException extends \RuntimeException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct('HTTP ' . $status, $status);
    }
}
