<?php

namespace GlpiPlugin\Advancednotifier;

use CommonITILActor;
use Config as GlpiConfig;
use QueryExpression;
use Session;

/**
 * Remembers the last followup each user has seen on each ticket so ticket
 * lists can mark titles that received a reply from the other party since.
 *
 * Only public followups count. A requester/observer is notified by a
 * technician reply; an assigned technician (directly or through a group)
 * is notified by a requester/observer reply. Replies by other technicians
 * do not highlight the ticket for an assigned technician.
 */
class ReplyTracker
{
    public const TABLE = 'glpi_plugin_advancednotifier_ticket_views';
    public const BASELINE_KEY = 'reply_bold_baseline_id';
    private const MAX_TICKETS = 200;

    private static bool $ensured = false;
    private static ?int $baselineCache = null;

    public static function getTable(): string
    {
        return self::TABLE;
    }

    /**
     * Creates the tracking table and records the current highest followup id
     * as the starting point. Existing replies never highlight old tickets.
     */
    public static function install(): void
    {
        self::ensureSchema();
    }

    public static function ensureSchema(): bool
    {
        global $DB;

        if (self::$ensured) {
            return true;
        }

        if (!$DB->tableExists(self::TABLE)) {
            $default_charset   = \DBConnection::getDefaultCharset();
            $default_collation = \DBConnection::getDefaultCollation();
            $query = "CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                `users_id`         INT UNSIGNED NOT NULL DEFAULT 0,
                `tickets_id`       INT UNSIGNED NOT NULL DEFAULT 0,
                `last_followup_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `date_mod`         TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (`users_id`, `tickets_id`),
                KEY `tickets_id` (`tickets_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC";
            $DB->doQueryOrDie($query, $DB->error());
        }

        self::ensureBaseline();

        return self::$ensured = true;
    }

    private static function ensureBaseline(): int
    {
        if (self::$baselineCache !== null) {
            return self::$baselineCache;
        }

        $stored = GlpiConfig::getConfigurationValues(Config::CONTEXT);
        if (isset($stored[self::BASELINE_KEY]) && $stored[self::BASELINE_KEY] !== '' && $stored[self::BASELINE_KEY] !== null) {
            return self::$baselineCache = (int)$stored[self::BASELINE_KEY];
        }

        $baseline = self::latestFollowupId(0);
        GlpiConfig::setConfigurationValues(Config::CONTEXT, [self::BASELINE_KEY => $baseline]);

        return self::$baselineCache = $baseline;
    }

    /** Highest followup id overall (ticketId = 0) or for one ticket. */
    private static function latestFollowupId(int $ticketId = 0): int
    {
        global $DB;

        $sql = "SELECT MAX(`id`) AS `max_id` FROM `glpi_itilfollowups` WHERE `itemtype` = 'Ticket'";
        if ($ticketId > 0) {
            $sql .= ' AND `items_id` = ' . $ticketId;
        }
        $result = $DB->doQuery($sql);
        if ($result && ($row = $DB->fetchAssoc($result))) {
            return (int)($row['max_id'] ?? 0);
        }

        return 0;
    }

    /** Marks every reply currently on the ticket as seen for this user. */
    public static function markSeen(int $users_id, int $ticketId): void
    {
        global $DB;

        if ($users_id <= 0 || $ticketId <= 0) {
            return;
        }
        if (!self::ensureSchema()) {
            return;
        }

        $latest = self::latestFollowupId($ticketId);
        $DB->doQuery(
            'INSERT INTO `' . self::TABLE . '` (`users_id`, `tickets_id`, `last_followup_id`, `date_mod`)'
            . ' VALUES (' . $users_id . ', ' . $ticketId . ', ' . $latest . ', NOW())'
            . ' ON DUPLICATE KEY UPDATE `last_followup_id` = ' . $latest . ', `date_mod` = NOW()'
        );
    }

    /** pre_item_form hook: opening a ticket clears its marker. */
    public static function markSeenForItem($item): void
    {
        if (!is_object($item) || $item::getType() !== 'Ticket') {
            return;
        }
        $ticketId = (int)($item->fields['id'] ?? 0);
        $users_id = (int)Session::getLoginUserID();
        if ($ticketId > 0 && $users_id > 0) {
            self::markSeen($users_id, $ticketId);
        }
    }

    public static function decideUnread(bool $viewerIsReqObs, bool $viewerIsAssigned, bool $authorIsReqObs): bool
    {
        return ($viewerIsReqObs && !$authorIsReqObs)
            || ($viewerIsAssigned && $authorIsReqObs);
    }

    /**
     * Returns the subset of $ticketIds that have an unseen public reply from
     * the other party for $users_id.
     *
     * @param int[] $ticketIds
     * @return int[]
     */
    public static function getUnreadTicketIds(int $users_id, array $ticketIds): array
    {
        global $DB;

        if ($users_id <= 0 || !Config::get('reply_bold_enabled')) {
            return [];
        }

        $ids = [];
        foreach ($ticketIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $ids = array_slice(array_values($ids), 0, self::MAX_TICKETS);
        if (empty($ids)) {
            return [];
        }

        if (!self::ensureSchema()) {
            return [];
        }
        $baseline = self::ensureBaseline();

        $seen = [];
        foreach ($DB->request([
            'SELECT' => ['tickets_id', 'last_followup_id'],
            'FROM'   => self::TABLE,
            'WHERE'  => ['users_id' => $users_id, 'tickets_id' => $ids],
        ]) as $row) {
            $seen[(int)$row['tickets_id']] = (int)$row['last_followup_id'];
        }

        $candidates = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'items_id', 'users_id'],
            'FROM'   => 'glpi_itilfollowups',
            'WHERE'  => [
                'itemtype'   => 'Ticket',
                'items_id'   => $ids,
                'is_private' => 0,
                new QueryExpression('`id` > ' . $baseline),
            ],
            'ORDER'  => 'id ASC',
        ]) as $row) {
            $ticketId  = (int)$row['items_id'];
            $author    = (int)$row['users_id'];
            if ($author === $users_id) {
                continue;
            }
            $threshold = $seen[$ticketId] ?? $baseline;
            if ((int)$row['id'] <= $threshold) {
                continue;
            }
            $candidates[] = ['ticket' => $ticketId, 'author' => $author];
        }
        if (empty($candidates)) {
            return [];
        }

        // Actors on the tickets currently in view, keyed by followup actor type.
        // glpi_tickets_users / glpi_groups_tickets types use CommonITILActor:
        // REQUESTER = 1, ASSIGN = 2, OBSERVER = 3.
        $direct = [];
        foreach ($DB->request([
            'SELECT' => ['tickets_id', 'users_id', 'type'],
            'FROM'   => 'glpi_tickets_users',
            'WHERE'  => ['tickets_id' => $ids],
        ]) as $row) {
            $direct[(int)$row['tickets_id']][(int)$row['type']][(int)$row['users_id']] = true;
        }

        $groups = [];
        foreach ($DB->request([
            'SELECT' => ['tickets_id', 'groups_id', 'type'],
            'FROM'   => 'glpi_groups_tickets',
            'WHERE'  => ['tickets_id' => $ids],
        ]) as $row) {
            $groups[(int)$row['tickets_id']][(int)$row['type']][(int)$row['groups_id']] = true;
        }

        // Group memberships for the viewer and every followup author.
        $people = [$users_id => true];
        foreach ($candidates as $candidate) {
            if ($candidate['author'] > 0) {
                $people[$candidate['author']] = true;
            }
        }
        $memberOf = [];
        foreach ($DB->request([
            'SELECT' => ['users_id', 'groups_id'],
            'FROM'   => 'glpi_groups_users',
            'WHERE'  => ['users_id' => array_keys($people)],
        ]) as $row) {
            $memberOf[(int)$row['users_id']][(int)$row['groups_id']] = true;
        }

        $inGroups = static function (int $ticketId, int $type, int $userId) use ($groups, $memberOf): bool {
            foreach (array_keys($groups[$ticketId][$type] ?? []) as $groupId) {
                if (isset($memberOf[$userId][$groupId])) {
                    return true;
                }
            }
            return false;
        };

        $isReqObs = static function (int $ticketId, int $userId) use ($direct, $inGroups): bool {
            foreach ([CommonITILActor::REQUESTER, CommonITILActor::OBSERVER] as $type) {
                if (isset($direct[$ticketId][$type][$userId])) {
                    return true;
                }
                if ($inGroups($ticketId, $type, $userId)) {
                    return true;
                }
            }
            return false;
        };

        $isAssigned = static function (int $ticketId, int $userId) use ($direct, $inGroups): bool {
            return isset($direct[$ticketId][CommonITILActor::ASSIGN][$userId])
                || $inGroups($ticketId, CommonITILActor::ASSIGN, $userId);
        };

        $unread = [];
        foreach ($candidates as $candidate) {
            $ticketId = $candidate['ticket'];
            if (isset($unread[$ticketId])) {
                continue;
            }
            if (self::decideUnread(
                $isReqObs($ticketId, $users_id),
                $isAssigned($ticketId, $users_id),
                $isReqObs($ticketId, $candidate['author'])
            )) {
                $unread[$ticketId] = $ticketId;
            }
        }

        return array_values($unread);
    }

    public static function cleanupForTicket(int $ticketId): void
    {
        global $DB;

        if ($ticketId > 0 && $DB->tableExists(self::TABLE)) {
            $DB->delete(self::TABLE, ['tickets_id' => $ticketId]);
        }
    }

    public static function cleanupForUser(int $users_id): void
    {
        global $DB;

        if ($users_id > 0 && $DB->tableExists(self::TABLE)) {
            $DB->delete(self::TABLE, ['users_id' => $users_id]);
        }
    }
}
