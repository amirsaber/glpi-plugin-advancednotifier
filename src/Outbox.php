<?php

namespace GlpiPlugin\Advancednotifier;

use CronTask;
use QueryExpression;
use RuntimeException;

/** Optional durable delivery, with a lease for interrupted workers. */
final class Outbox
{
    public const TABLE = 'glpi_plugin_advancednotifier_outbox';
    public const DIAGNOSTICS = 'glpi_plugin_advancednotifier_diagnostics';

    public static function install(): void
    {
        global $DB;
        $charset = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();
        $DB->doQueryOrDie("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `job_key` CHAR(64) NOT NULL,
            `itemtype` VARCHAR(100) NOT NULL,
            `items_id` INT UNSIGNED NOT NULL,
            `source_itemtype` VARCHAR(100) NOT NULL,
            `source_items_id` INT UNSIGNED NOT NULL,
            `actor_users_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `groups_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `payload` LONGTEXT NOT NULL,
            `state` VARCHAR(12) NOT NULL DEFAULT 'queued',
            `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
            `available_at` TIMESTAMP NOT NULL,
            `lease` CHAR(32) DEFAULT NULL,
            `updated_at` TIMESTAMP NOT NULL,
            `last_error` VARCHAR(100) NOT NULL DEFAULT '',
            UNIQUE KEY `job_key` (`job_key`),
            KEY `schedule` (`state`, `available_at`),
            KEY `lease` (`lease`),
            KEY `item` (`itemtype`, `items_id`),
            KEY `source` (`source_itemtype`, `source_items_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}", $DB->error());
        $DB->doQueryOrDie("CREATE TABLE IF NOT EXISTS `" . self::DIAGNOSTICS . "` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `code` VARCHAR(100) NOT NULL,
            `job_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL,
            KEY `created_at` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}", $DB->error());
        $migration = new \Migration(PLUGIN_ADVANCEDNOTIFIER_VERSION);
        $migration->addField(self::TABLE, 'actor_users_id', 'INT UNSIGNED NOT NULL DEFAULT 0');
        $migration->addField(self::TABLE, 'groups_id', 'INT UNSIGNED NOT NULL DEFAULT 0');
        $migration->executeMigration();
    }

    public static function enqueue(array $targets, array $payload): bool
    {
        global $DB;
        if (!$DB->tableExists(self::TABLE)) {
            return false;
        }
        ksort($targets);
        $key = hash('sha256', $payload['delivery_key'] . ':' . json_encode($targets, JSON_THROW_ON_ERROR));
        $json = $DB->escape(json_encode([$targets, $payload], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $type = $DB->escape($payload['itemtype']);
        $source = $DB->escape((string)($payload['source_itemtype'] ?? $payload['itemtype']));
        $id = (int)$payload['items_id'];
        $sourceId = (int)($payload['source_items_id'] ?? $id);
        $actor = (int)($payload['actor_users_id'] ?? 0);
        $group = (int)($payload['group_id'] ?? 0);
        return (bool)$DB->doQuery('INSERT INTO `' . self::TABLE . '` '
            . '(`job_key`, `itemtype`, `items_id`, `source_itemtype`, `source_items_id`, `actor_users_id`, `groups_id`, `payload`, `available_at`, `updated_at`) '
            . "VALUES ('{$key}', '{$type}', {$id}, '{$source}', {$sourceId}, {$actor}, {$group}, '{$json}', NOW(), NOW()) "
            . 'ON DUPLICATE KEY UPDATE `id` = `id`');
    }

    public static function log(string $code, int $job = 0): void
    {
        global $DB;
        if ($DB->tableExists(self::DIAGNOSTICS)) {
            $DB->insert(self::DIAGNOSTICS, [
                'code' => $DB->escape($code), 'job_id' => $job, 'created_at' => new QueryExpression('NOW()'),
            ]);
        }
    }

    public static function cronInfo($name): array
    {
        return $name === 'NotifierWorker' ? ['description' => __('Deliver queued in-app notifications', 'advancednotifier')] : [];
    }

    public static function cronNotifierWorker(CronTask $task): int
    {
        global $DB;
        if (!$DB->tableExists(self::TABLE)) {
            return 0;
        }
        $lease = bin2hex(random_bytes(16));
        $limit = Config::get('outbox_batch_size');
        $table = self::TABLE;
        if (!$DB->doQuery("UPDATE `{$table}` SET `state` = 'processing', `lease` = '{$lease}', "
            . "`available_at` = NOW() + INTERVAL 5 MINUTE, `updated_at` = NOW() "
            . "WHERE `state` IN ('queued', 'processing') AND `available_at` <= NOW() ORDER BY `id` LIMIT {$limit}")) {
            return 0;
        }
        $jobs = $DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => ['lease' => $lease]]);
        $processed = 0;
        foreach ($jobs as $job) {
            $id = (int)$job['id'];
            $where = ['id' => $id, 'lease' => $lease];
            if (!$DB->beginTransaction()) {
                break;
            }
            $attempts = 0;
            try {
                $result = $DB->doQuery("SELECT `payload`, `attempts` FROM `{$table}` WHERE `id` = {$id} AND `lease` = '{$lease}' FOR UPDATE");
                if (!$result) {
                    throw new RuntimeException('claim_failed');
                }
                $row = $DB->fetchAssoc($result);
                if (!$row) {
                    $DB->rollback();
                    continue;
                }
                $attempts = (int)$row['attempts'] + 1;
                [$targets, $payload] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
                Notification::deliverNow($targets, $payload);
                if (!$DB->update($table, ['state' => 'processed', 'lease' => null, 'attempts' => $attempts,
                    'last_error' => '', 'updated_at' => new QueryExpression('NOW()')], $where) || !$DB->commit()) {
                    throw new RuntimeException('commit_failed');
                }
                $processed++;
            } catch (\Throwable $error) {
                $DB->rollback();
                $attempts = max(1, $attempts);
                $seconds = min(3600, 30 * (2 ** min(7, $attempts - 1)));
                $state = $attempts >= Config::get('outbox_max_attempts') ? 'dead' : 'queued';
                $DB->update($table, ['state' => $state, 'lease' => null, 'attempts' => $attempts,
                    'last_error' => 'delivery_failed', 'updated_at' => new QueryExpression('NOW()'),
                    'available_at' => new QueryExpression('NOW() + INTERVAL ' . $seconds . ' SECOND')], $where);
                self::log($state === 'dead' ? 'delivery_exhausted' : 'delivery_retry', $id);
            }
        }
        $task->addVolume($processed);
        return $processed > 0 ? 1 : 0;
    }

    public static function discard(string $type, int $id): void
    {
        global $DB;
        if ($DB->tableExists(self::TABLE)) {
            $DB->delete(self::TABLE, ['OR' => [
                ['itemtype' => $type, 'items_id' => $id],
                ['source_itemtype' => $type, 'source_items_id' => $id],
            ]]);
        }
    }

    public static function discardPendingFor(string $column, int $id): void
    {
        global $DB;
        if ($id > 0 && in_array($column, ['actor_users_id', 'groups_id'], true) && $DB->tableExists(self::TABLE)) {
            $DB->delete(self::TABLE, [$column => $id, 'state' => ['queued', 'processing']]);
        }
    }

    public static function cleanup(): int
    {
        global $DB;
        $removed = 0;
        foreach ([self::TABLE => 'outbox', self::DIAGNOSTICS => 'diagnostics'] as $table => $kind) {
            $days = Config::get('retention_' . $kind . '_days');
            if (!$days || !$DB->tableExists($table)) {
                continue;
            }
            $filter = $kind === 'outbox'
                ? "`state` IN ('processed', 'dead') AND `updated_at`"
                : '`created_at`';
            if ($DB->doQuery("DELETE FROM `{$table}` WHERE {$filter} < NOW() - INTERVAL {$days} DAY LIMIT 2000")) {
                $removed += $DB->affectedRows();
            }
        }
        return $removed;
    }

    public static function showStatus(): void
    {
        global $DB;
        if (!$DB->tableExists(self::TABLE)) {
            return;
        }
        $counts = [];
        foreach ($DB->request(['SELECT' => ['state', new QueryExpression('COUNT(*) AS total')],
            'FROM' => self::TABLE, 'GROUP' => 'state']) as $row) {
            $counts[] = htmlescape($row['state']) . ': ' . (int)$row['total'];
        }
        echo '<section class="card mt-3"><div class="card-body"><h2>' . __('Delivery diagnostics', 'advancednotifier') . '</h2>';
        echo '<p>' . implode(' · ', $counts) . '</p><ul>';
        foreach ($DB->request(['SELECT' => ['id', 'state', 'last_error', 'attempts', 'updated_at'],
            'FROM' => self::TABLE, 'WHERE' => ['NOT' => ['last_error' => '']],
            'ORDER' => 'updated_at DESC', 'LIMIT' => 10]) as $row) {
            echo '<li>#' . (int)$row['id'] . ' ' . htmlescape($row['state'] . ': ' . $row['last_error'])
                . ' (' . (int)$row['attempts'] . ')</li>';
        }
        if ($DB->tableExists(self::DIAGNOSTICS)) {
            foreach ($DB->request(['FROM' => self::DIAGNOSTICS, 'ORDER' => 'id DESC', 'LIMIT' => 15]) as $row) {
                echo '<li>' . htmlescape($row['created_at'] . ' ' . $row['code']) . ' #' . (int)$row['job_id'] . '</li>';
            }
        }
        echo '</ul></div></section>';
    }
}
