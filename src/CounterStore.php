<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

interface CounterStore
{
    /** Incrementa e devolve o total da janela. */
    public function increment(string $bucket, string $subject, int $windowStart): int;

    public function purgeBefore(int $timestamp): void;
}
