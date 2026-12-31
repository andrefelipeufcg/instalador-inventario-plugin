<?php

namespace GlpiPlugin\Instaladorinventarioplugin;

/** Limites das rotas públicas e da consulta de código. A instalação grava os padrões na configuração. */
final class Limits
{
    /** chave => [padrão, mínimo, máximo] */
    public const SPEC = [
        'max_pending' => [2000, 10, 20000],
        'max_pending_per_origin' => [2000, 1, 20000],
        'create_limit' => [20, 1, 5000],
        'create_window_minutes' => [10, 1, 60],
        'claim_limit_per_minute' => [120, 20, 10000],
        'review_limit_per_minute' => [30, 5, 600],
        'request_ttl_minutes' => [10, 5, 60],
        'approval_ttl_days' => [7, 1, 90],
    ];

    public const LABELS = [
        'max_pending' => 'Limite de solicitações pendentes',
        'max_pending_per_origin' => 'Solicitações pendentes por origem',
        'create_limit' => 'Novas solicitações por origem no período',
        'create_window_minutes' => 'Período das novas solicitações (minutos)',
        'claim_limit_per_minute' => 'Consultas por origem a cada minuto',
        'review_limit_per_minute' => 'Consultas de código por técnico a cada minuto',
        'request_ttl_minutes' => 'Validade da solicitação (minutos)',
        'approval_ttl_days' => 'Prazo para o primeiro inventário (dias)',
    ];

    /** Valores gravados; o que estiver ausente ou fora da faixa volta ao padrão. */
    public static function from(array $values): array
    {
        $limits = [];
        foreach (self::SPEC as $key => [$default]) {
            $limits[$key] = self::parse($key, $values[$key] ?? null) ?? $default;
        }

        return $limits;
    }

    /**
     * Formulário -> todos os limites validados, ou a mensagem de erro.
     *
     * @return array<string,int>|string
     */
    public static function parseForm(array $input): array|string
    {
        $limits = [];
        foreach (self::SPEC as $key => [, $min, $max]) {
            $value = self::parse($key, trim((string) ($input[$key] ?? '')));
            if ($value === null) {
                return sprintf('%s: informe um número inteiro de %d a %d.', self::LABELS[$key], $min, $max);
            }
            $limits[$key] = $value;
        }

        return $limits['max_pending_per_origin'] > $limits['max_pending']
            ? 'O limite de pendentes por origem não pode passar do limite de solicitações pendentes.'
            : $limits;
    }

    /** @return array<string,int> */
    public static function defaults(): array
    {
        return array_map(static fn (array $spec): int => $spec[0], self::SPEC);
    }

    private static function parse(string $key, mixed $value): ?int
    {
        [, $min, $max] = self::SPEC[$key];
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $number === false ? null : $number;
    }
}
