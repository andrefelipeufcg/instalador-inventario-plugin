<?php

namespace GlpiPlugin\Instaladorinventarioplugin\Db;

use GlpiPlugin\Instaladorinventarioplugin\CounterStore;

final class DbCounterStore implements CounterStore
{
    public const TABLE = 'glpi_plugin_instaladorinventarioplugin_hits';

    public function increment(string $bucket, string $subject, int $windowStart): int
    {
        global $DB;
        $DB->doQuery(sprintf(
            'INSERT INTO `%s` (`bucket`, `subject`, `window_start`, `hits`) VALUES (%s, %s, %d, 1) '
            . 'ON DUPLICATE KEY UPDATE `hits` = `hits` + 1',
            self::TABLE,
            $DB->quote($bucket),
            $DB->quote($subject),
            $windowStart,
        ));
        $row = $DB->request([
            'FROM' => self::TABLE,
            'WHERE' => ['bucket' => $bucket, 'subject' => $subject, 'window_start' => $windowStart],
        ])->current();

        return (int) ($row['hits'] ?? 1);
    }

    public function purgeBefore(int $timestamp): void
    {
        global $DB;
        $DB->delete(self::TABLE, ['window_start' => ['<', $timestamp]]);
    }
}
