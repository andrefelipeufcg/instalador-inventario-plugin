<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

final class Audit
{
    /** Nunca registrar secrets, chaves de dispositivo ou códigos completos. */
    public static function log(string $event, array $context = []): void
    {
        $parts = [];
        foreach ($context as $key => $value) {
            $parts[] = $key . '=' . preg_replace('/[^\w.:\-]/', '_', (string) $value);
        }
        \Toolbox::logInFile('instaladorinventarioplugin', $event . ' ' . implode(' ', $parts) . PHP_EOL);
    }
}
