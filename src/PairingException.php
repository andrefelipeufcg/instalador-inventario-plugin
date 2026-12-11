<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

final class PairingException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $reason = '',
        public readonly int $retryAfter = 0,
    ) {
        parent::__construct('HTTP ' . $status, $status);
    }
}
