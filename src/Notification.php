<?php

namespace GlpiPlugin\Advancednotifier;

use CommonDBTM;
use CommonITILActor;
use CommonITILObject;
use CronTask;
use Session;
use Ticket;
use Change;
use Problem;
use ProjectTask;
use ITILFollowup;
use User;
use Toolbox;
use QueryExpression;

/**
 * Persistent store for in-app bell notifications. setup.php wires this
 * into GLPI's item_add / item_update hooks.
 */
class Notification extends CommonDBTM
{
    public static $rightname = '';
    public $dohistory        = false;

    // Slugs double as CSS modifier and i18n key — keep short.
    const EVENT_ASSIGNED       = 'assigned';
    const EVENT_CREATED        = 'created';
    const EVENT_COMMENTED      = 'commented';
    const EVENT_TASK_ADDED     = 'task_added';
    const EVENT_SOLUTION       = 'solution';
    const EVENT_SOLUTION_REFUSED = 'solution_refused';
    const EVENT_TRANSFERRED    = 'transferred';
    const EVENT_STATUS_CHANGED = 'status_changed';
    const EVENT_UPDATED        = 'updated';
    const EVENT_VALIDATION     = 'validation';
    const EVENT_MENTION        = 'mention';
    const EVENT_DEADLINE       = 'deadline';

    /** A blanket itemtype opt-out must not silence these: both name you directly. */
    private const CHANNEL_FILTER_EXEMPT = [self::EVENT_MENTION, self::EVENT_DEADLINE];

    const CHANNEL_DIRECT = 'direct';
    const CHANNEL_GROUP  = 'group';
    const CHANNEL_ENTITY = 'entity';
    const CHANNEL_OTHER  = 'other';
    const CHANNEL_NEW    = 'new';

    private const CHANNELS = [self::CHANNEL_DIRECT, self::CHANNEL_GROUP, self::CHANNEL_ENTITY, self::CHANNEL_OTHER, self::CHANNEL_NEW];
    public const QUEUES = ['new', 'mine', 'team', 'other', 'resolved', 'closed', 'ended'];
    private const PARENTS = ['Ticket', 'Change', 'Problem', 'ProjectTask'];
    private static array $visibleItems = [];
    private static array $visibleSources = [];
    private static array $pendingSolutions = [];

    public static function notePendingSolution(CommonDBTM $solution): void
    {
        if (($solution->input['itemtype'] ?? '') === 'Ticket') {
            self::$pendingSolutions[(int)($solution->input['items_id'] ?? 0)] = true;
        }
    }

    public static function queueLabels(): array
    {
        return [
            'new' => __('New', 'advancednotifier'), 'mine' => __('Mine', 'advancednotifier'), 'team' => __('Team', 'advancednotifier'),
            'other' => __('Others', 'advancednotifier'), 'resolved' => __('Resolved', 'advancednotifier'),
            'closed' => __('Closed', 'advancednotifier'), 'ended' => __('Ended', 'advancednotifier'),
        ];
    }

    private static function category(array $row, int $users_id): string
    {
        $ticket = self::visibleItem($row['itemtype'], (int)$row['items_id']);
        if (!$ticket instanceof Ticket) {
            return ($row['channel'] ?? '') === self::CHANNEL_GROUP ? 'team' : 'mine';
        }
        $status = (int)$ticket->fields['status'];
        if ($status === Ticket::SOLVED || $status === Ticket::CLOSED) {
            return $status === Ticket::SOLVED ? 'resolved' : 'closed';
        }
        if (self::isUnassignedTicket($ticket)) {
            return 'new';
        }
        if ($ticket->isUser(CommonITILActor::ASSIGN, $users_id)) {
            return 'mine';
        }
        foreach (self::membershipGroups($users_id) as $id) {
            if ($ticket->isGroup(CommonITILActor::ASSIGN, $id)) {
                return 'team';
            }
        }
        return 'other';
    }

    /** Right whose UPDATE bit marks a technician for the entity channel. */
    private const ENTITY_WATCH_RIGHTS = [
        'Ticket'  => 'ticket',
        'Change'  => 'change',
        'Problem' => 'problem',
    ];

    /** Right whose READALL bit lets a user open any item of the type in an entity. */
    private const READALL_RIGHTS = [
        'Ticket'      => 'ticket',
        'Change'      => 'change',
        'Problem'     => 'problem',
        'ProjectTask' => 'project',
    ];

    /** Core's READALL / SEEPRIVATE bits, inlined for the hook context. */
    private const READALL    = 1024;
    private const SEEPRIVATE = 1024;

    private const DEDUP_WINDOW_SECONDS = 60;

    // Leftovers are picked up on the next run.
    private const DEADLINE_SCAN_LIMIT = 500;

    public static function getTypeName($nb = 0): string
    {
        return _n('Notification', 'Notifications', $nb, 'advancednotifier');
    }

    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_advancednotifier_notifications';
    }

    /** @return string[] */
    public static function getEventSlugs(): array
    {
        return [
            self::EVENT_ASSIGNED,
            self::EVENT_CREATED,
            self::EVENT_COMMENTED,
            self::EVENT_TASK_ADDED,
            self::EVENT_SOLUTION,
            self::EVENT_SOLUTION_REFUSED,
            self::EVENT_TRANSFERRED,
            self::EVENT_STATUS_CHANGED,
            self::EVENT_UPDATED,
            self::EVENT_VALIDATION,
            self::EVENT_MENTION,
            self::EVENT_DEADLINE,
        ];
    }

    public static function getEventLabel(string $slug): string
    {
        switch ($slug) {
            case self::EVENT_ASSIGNED:       return __('Assignment', 'advancednotifier');
            case self::EVENT_CREATED:        return __('Creation', 'advancednotifier');
            case self::EVENT_COMMENTED:      return __('New comment', 'advancednotifier');
            case self::EVENT_TASK_ADDED:     return __('New task', 'advancednotifier');
            case self::EVENT_SOLUTION:       return __('Solution proposed', 'advancednotifier');
            case self::EVENT_SOLUTION_REFUSED: return __('Solution refused', 'advancednotifier');
            case self::EVENT_TRANSFERRED:    return __('Transferred to another entity', 'advancednotifier');
            case self::EVENT_STATUS_CHANGED: return __('Status changed', 'advancednotifier');
            case self::EVENT_UPDATED:        return __('Item updated', 'advancednotifier');
            case self::EVENT_VALIDATION:     return __('Approval', 'advancednotifier');
            case self::EVENT_MENTION:        return __('Mention', 'advancednotifier');
            case self::EVENT_DEADLINE:       return __('Deadline', 'advancednotifier');
        }
        return $slug;
    }

    // ------------------------------------------------------------------ preferences
    //
    // A view filter, not a subscription: every event is stored regardless,
    // so flipping a flag back on resurfaces history. Missing row = all on.

    public static function getDefaultPreferences(): array
    {
        $defaults = [
            'notify_ticket_direct'      => 1,
            'notify_ticket_group'       => 1,
            'notify_change_direct'      => 1,
            'notify_change_group'       => 1,
            'notify_problem_direct'     => 1,
            'notify_problem_group'      => 1,
            'notify_projecttask_direct' => 1,
            'notify_projecttask_group'  => 1,
            // Opt-in: every new item in an entity can be a lot of bells.
            'notify_ticket_entity'      => 0,
            'notify_change_entity'      => 0,
            'notify_problem_entity'     => 0,
        ];

        foreach (self::getEventSlugs() as $slug) {
            $defaults['notify_event_' . $slug] = 1;
        }

        // Opt-in: the browser prompts for permission, and an unrequested
        // sound in a shared office is rude.
        $defaults['desktop_enabled'] = 0;
        $defaults['sound_enabled']   = 0;
        $defaults['read_on_open']    = 1;
        $defaults += [
            'notify_others' => 0,
            'show_resolved' => 1,
            'show_closed' => 1,
            'combine_ended' => 0,
            'message_style' => 0,
            'sound_new' => 1,
            'sound_mine' => 1,
            'sound_team' => 1,
            'sound_other' => 1,
            'sound_ended' => 0,
        ];

        return $defaults;
    }

    private static array $prefsCache = [];

    private static bool $schemaEnsured = false;

    // Safety net for installs that never re-ran the plugin installer.
    private static function ensurePreferencesTable(): bool
    {
        global $DB;

        if ($DB->tableExists('glpi_plugin_advancednotifier_preferences')) {
            return true;
        }

        $charset   = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();

        $columns = '';
        foreach (self::getDefaultPreferences() as $col => $default) {
            $columns .= "`{$col}` TINYINT NOT NULL DEFAULT " . (int)$default . ",\n            ";
        }

        // Raw DDL: interpolate only hardcoded identifiers, never input.
        $query = "CREATE TABLE IF NOT EXISTS `glpi_plugin_advancednotifier_preferences` (
            `users_id` INT UNSIGNED NOT NULL,
            {$columns}`date_mod` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";

        return (bool)$DB->doQuery($query);
    }

    public static function getPreferences(int $users_id): array
    {
        global $DB;

        if (isset(self::$prefsCache[$users_id])) {
            return self::$prefsCache[$users_id];
        }

        $prefs = self::getDefaultPreferences();
        if ($users_id <= 0) {
            return self::$prefsCache[$users_id] = $prefs;
        }

        $row = null;
        if ($DB->tableExists('glpi_plugin_advancednotifier_preferences')) {
            $row = $DB->request([
                'FROM'  => 'glpi_plugin_advancednotifier_preferences',
                'WHERE' => ['users_id' => $users_id],
                'LIMIT' => 1,
            ])->current();
        }
        if (!$row) {
            return self::$prefsCache[$users_id] = array_merge($prefs, EntityDefaults::forUser($users_id));
        }
        foreach ($prefs as $k => $_default) {
            if (array_key_exists($k, $row)) {
                $prefs[$k] = $k === 'message_style' ? max(0, min(2, (int)$row[$k])) : (int)!empty($row[$k]);
            }
        }
        return self::$prefsCache[$users_id] = $prefs;
    }

    public static function savePreferences(int $users_id, array $input): bool
    {
        global $DB;

        if ($users_id <= 0) {
            return false;
        }

        if (!self::ensurePreferencesTable()) {
            return false;
        }

        $row = ['users_id' => $users_id];
        foreach (array_keys(self::getDefaultPreferences()) as $col) {
            if (!array_key_exists($col, $input)) {
                continue;
            }
            if (!$DB->fieldExists('glpi_plugin_advancednotifier_preferences', $col)) {
                continue;
            }
            $row[$col] = $col === 'message_style' ? max(0, min(2, (int)$input[$col])) : (int)!empty($input[$col]);
        }
        $row['date_mod'] = new QueryExpression('NOW()');

        $table = 'glpi_plugin_advancednotifier_preferences';
        $where = ['users_id' => $users_id];
        $exists = $DB->request(['SELECT' => ['users_id'], 'FROM' => $table, 'WHERE' => $where])->current();
        if (!$exists) {
            foreach (self::getPreferences($users_id) as $column => $value) {
                if (!isset($row[$column]) && $DB->fieldExists($table, $column)) {
                    $row[$column] = $value;
                }
            }
        }
        $ok = $exists ? $DB->update($table, $row, $where) : $DB->insert($table, $row);
        unset(self::$prefsCache[$users_id]);
        return (bool)$ok;
    }

    public static function flushPreferencesCache(): void
    {
        self::$prefsCache = [];
    }

    /** Null when the user has opted out of nothing. */
    private static function prefFilterExpression(int $users_id): ?QueryExpression
    {
        $prefs = self::getPreferences($users_id);

        $typeMap = [
            'ticket'      => 'Ticket',
            'change'      => 'Change',
            'problem'     => 'Problem',
            'projecttask' => 'ProjectTask',
        ];

        $exempt = "'" . implode("', '", self::CHANNEL_FILTER_EXEMPT) . "'";

        // Table-qualified: this lands in a query that joins glpi_users.
        // Every interpolated value is a constant or a key of $typeMap.
        $t        = '`' . self::getTable() . '`';
        $itemCol  = $t . '.`itemtype`';
        $chanCol  = $t . '.`channel`';
        $eventCol = $t . '.`event`';

        // Pre-channel rows carry channel='' and cannot be backfilled, so a
        // partial opt-out leaves them visible.
        $disabled = [];
        foreach ($typeMap as $slug => $itemtype) {
            $channels = [];
            $off      = [];
            foreach (self::CHANNELS as $channel) {
                // Unassigned tickets are the entity-wide "new" queue; the
                // "New in my entities" toggle controls both channels.
                $key = 'notify_' . $slug . '_'
                    . ($channel === self::CHANNEL_NEW ? self::CHANNEL_ENTITY : $channel);
                if (!array_key_exists($key, $prefs)) {
                    continue;
                }
                $channels[] = $channel;
                if (empty($prefs[$key])) {
                    $off[] = "'{$channel}'";
                }
            }

            if (empty($off)) {
                continue;
            }
            if (count($off) === count($channels)) {
                $clause = "{$itemCol} = '{$itemtype}'";
            } else {
                $clause = "{$itemCol} = '{$itemtype}' AND {$chanCol} IN (" . implode(', ', $off) . ')';
            }
            $disabled[] = "({$clause} AND {$eventCol} NOT IN ({$exempt}))";
        }

        $eventsOff = [];
        foreach (self::getEventSlugs() as $eventSlug) {
            if (empty($prefs['notify_event_' . $eventSlug])) {
                $eventsOff[] = "'{$eventSlug}'";
            }
        }
        if (!empty($eventsOff)) {
            $disabled[] = '(' . $eventCol . ' IN (' . implode(', ', $eventsOff) . '))';
        }

        if (empty($disabled)) {
            return null;
        }

        return new QueryExpression('NOT (' . implode(' OR ', $disabled) . ')');
    }

    // ------------------------------------------------------------------ event dispatch

    public static function handleItemEvent($item): void
    {
        if (!is_object($item) || !isset($item->fields['id'])) {
            return;
        }

        $type = $item::getType();

        if (in_array($type, ['Ticket', 'Change', 'Problem'], true)) {
            self::handleItilParent($item);
            return;
        }

        if ($type === 'ProjectTask') {
            self::handleProjectTask($item);
            return;
        }

        if ($type === 'ITILFollowup') {
            self::handleFollowup($item);
            return;
        }

        if (in_array($type, ['TicketTask', 'ChangeTask', 'ProblemTask'], true)) {
            self::handleItilTask($item);
            return;
        }

        if ($type === 'ITILSolution') {
            self::handleSolution($item);
            return;
        }

        if (in_array($type, ['TicketValidation', 'ChangeValidation'], true)) {
            self::handleValidation($item);
            return;
        }

        $itilUserMap = [
            'Ticket_User'  => ['parent' => 'Ticket',  'fk' => 'tickets_id'],
            'Change_User'  => ['parent' => 'Change',  'fk' => 'changes_id'],
            'Problem_User' => ['parent' => 'Problem', 'fk' => 'problems_id'],
        ];
        if (isset($itilUserMap[$type])) {
            self::handleItilUserLink($item, $itilUserMap[$type]['parent'], $itilUserMap[$type]['fk']);
            return;
        }

        $itilGroupMap = [
            'Group_Ticket'  => ['parent' => 'Ticket',  'fk' => 'tickets_id'],
            'Change_Group'  => ['parent' => 'Change',  'fk' => 'changes_id'],
            'Group_Problem' => ['parent' => 'Problem', 'fk' => 'problems_id'],
        ];
        if (isset($itilGroupMap[$type])) {
            self::handleItilGroupLink($item, $itilGroupMap[$type]['parent'], $itilGroupMap[$type]['fk']);
            return;
        }

        if ($type === 'ProjectTaskTeam') {
            self::handleProjectTaskTeamLink($item);
            return;
        }
    }

    private static function handleItilParent(CommonDBTM $item): void
    {
        $type = $item::getType();
        $id   = (int)$item->fields['id'];
        // CommonDBTM leaves $item->updates empty on item_add.
        $isCreate = empty($item->updates ?? []);

        $updates = $item->updates ?? [];
        $watchedFields = ['status', 'content', 'name', 'priority', 'urgency', 'users_id_lastupdater'];
        $relevant = array_intersect($updates, $watchedFields);

        $targets = self::collectActorsForItil($item);
        unset($targets[self::currentActorId()]);

        $base = self::baseFor($item, $type, $id);

        if (!$isCreate && $type === 'Ticket' && in_array('entities_id', $updates, true)) {
            self::notifyTransfer($item, (int)$base['entities_id']);
            return;
        }

        $mentioned = [];
        if ($isCreate || in_array('content', $relevant, true)) {
            $mentioned = self::dispatchMentions($item, $base, $targets);
            $targets   = array_diff_key($targets, $mentioned);
        }

        if ($isCreate) {
            if ($type === 'Ticket' && self::isUnassignedTicket($item)) {
                $new = self::entityTechnicians((int)$base['entities_id']);
                $new = array_diff_key($new, $targets, $mentioned);
                unset($new[self::currentActorId()]);
                self::dispatch($new, $base + [
                    'event' => self::EVENT_CREATED,
                    'message' => __('New unassigned ticket', 'advancednotifier'),
                ]);
                $watchers = array_diff_key(self::collectEntityWatchers($type, (int)$base['entities_id']), $new);
            } else {
                $watchers = self::collectEntityWatchers($type, (int)$base['entities_id']);
                $targets += self::otherTechnicians($base, $targets + $mentioned + $watchers);
            }
            unset($watchers[self::currentActorId()]);
            $watchers = array_diff_key($watchers, $mentioned);

            // Someone in both sets gets the channel they have switched on,
            // or the read-time filter would hide the only row they got.
            $slug = strtolower($type);
            foreach (array_keys(array_intersect_key($watchers, $targets)) as $uid) {
                $prefs = self::getPreferences($uid);
                if (!empty($prefs['notify_' . $slug . '_' . $targets[$uid]])) {
                    unset($watchers[$uid]);
                } else {
                    unset($targets[$uid]);
                }
            }

            if (!empty($targets)) {
                self::dispatch($targets, $base + [
                    'event'   => self::EVENT_CREATED,
                    'message' => __('New item concerning you', 'advancednotifier'),
                ]);
            }
            if (!empty($watchers)) {
                self::dispatch($watchers, $base + [
                    'event'   => self::EVENT_CREATED,
                    'message' => __('New item in an entity you watch', 'advancednotifier'),
                ]);
            }
            return;
        }

        if (in_array('status', $relevant, true) && $type === 'Ticket' && (int)$item->fields['status'] === Ticket::SOLVED) {
            if (isset(self::$pendingSolutions[$id])) {
                unset(self::$pendingSolutions[$id]);
                return;
            }
            $event = self::EVENT_SOLUTION;
            $message = __('Ticket solved', 'advancednotifier');
        } elseif (in_array('status', $relevant, true)) {
            $event   = self::EVENT_STATUS_CHANGED;
            $message = __('Status changed', 'advancednotifier');
        } elseif (!empty($relevant)) {
            $event   = self::EVENT_UPDATED;
            $message = __('Item updated', 'advancednotifier');
        } else {
            return;
        }

        self::dispatch($targets + self::otherTechnicians($base, $targets + $mentioned), $base + ['event' => $event, 'message' => $message]);
    }

    public static function isUnassignedTicket(CommonDBTM $item): bool
    {
        return $item instanceof Ticket
            && !$item->countUsers(\CommonITILActor::ASSIGN)
            && !$item->countGroups(\CommonITILActor::ASSIGN)
            && !$item->countSuppliers(\CommonITILActor::ASSIGN)
            && !in_array((int)$item->fields['status'], [Ticket::SOLVED, Ticket::CLOSED], true);
    }

    /**
     * The acting human user id, or 0 for GLPI cron/inventory contexts.
     *
     * getLoginUserID() defaults to forcing a human id, which can leak the
     * logged-in user who triggered web cron into background actions. The
     * non-forced variant exposes GLPI's string cron/inventory marker.
     */
    private static function currentActorId(): int
    {
        $uid = Session::getLoginUserID(false);
        if (is_int($uid)) {
            return $uid > 0 ? $uid : 0;
        }
        return is_string($uid) && ctype_digit($uid) ? (int)$uid : 0;
    }

    private static function entityTechnicians(int $entity): array
    {
        return array_fill_keys(self::usersWithRightInEntity('ticket', Ticket::READALL, $entity), self::CHANNEL_NEW);
    }

    private static function otherTechnicians(array $base, array $existing): array
    {
        global $DB;
        if ($base['itemtype'] !== 'Ticket') {
            return [];
        }
        $table = 'glpi_plugin_advancednotifier_preferences';
        if (!$DB->fieldExists($table, 'notify_others')) {
            return [];
        }
        $candidates = self::usersWithRightInEntity('ticket', Ticket::STEAL, (int)$base['entities_id']);
        unset($candidates[self::currentActorId()]);
        $candidates = array_diff_key($candidates, $existing);
        if (!$candidates) {
            return [];
        }
        $targets = [];
        foreach ($DB->request(['SELECT' => ['users_id'], 'FROM' => $table,
            'WHERE' => ['users_id' => array_values($candidates), 'notify_others' => 1]]) as $row) {
            $targets[(int)$row['users_id']] = self::CHANNEL_OTHER;
        }
        return $targets;
    }

    public static function transferred(array $params): void
    {
        if (($params['type'] ?? '') !== 'Ticket') {
            return;
        }
        $ticket = new Ticket();
        if ($ticket->getFromDB((int)$params['newID'])) {
            self::notifyTransfer($ticket, (int)$ticket->fields['entities_id']);
        }
    }

    private static function notifyTransfer(CommonDBTM $item, int $entity): void
    {
        global $DB;
        $base = self::baseFor($item, 'Ticket', (int)$item->fields['id']);
        // Old snapshots are hidden immediately; do not expose old details in the new entity.
        $DB->delete(self::getTable(), ['itemtype' => 'Ticket', 'items_id' => $base['items_id'], 'NOT' => ['entities_id' => $entity]]);
        $targets = self::collectActorsForItil($item)
            + self::collectEntityWatchers('Ticket', $entity)
            + self::entityTechnicians($entity);
        unset($targets[self::currentActorId()]);
        self::dispatch($targets, $base + ['event' => self::EVENT_TRANSFERRED, 'message' => __('Ticket transferred to your entity', 'advancednotifier')]);
    }

    private static function handleProjectTask(CommonDBTM $item): void
    {
        $id       = (int)$item->fields['id'];
        $isCreate = empty($item->updates);

        // ProjectTask uses its own team junction, not the ITIL actor pattern.
        $targets = self::collectProjectTaskMembers($id);
        unset($targets[self::currentActorId()]);

        $base = self::baseFor($item, 'ProjectTask', $id);

        $mentioned = [];
        if ($isCreate || in_array('content', $item->updates ?? [], true)) {
            $mentioned = self::dispatchMentions($item, $base, $targets);
            $targets   = array_diff_key($targets, $mentioned);
        }

        if (empty($targets)) {
            return;
        }

        if ($isCreate) {
            $event   = self::EVENT_CREATED;
            $message = __('New project task concerning you', 'advancednotifier');
        } else {
            $updates = $item->updates ?? [];
            if (empty($updates)) {
                return;
            }
            if (in_array('projectstates_id', $updates, true) || in_array('percent_done', $updates, true)) {
                $event   = self::EVENT_STATUS_CHANGED;
                $message = __('Status changed', 'advancednotifier');
            } else {
                $event   = self::EVENT_UPDATED;
                $message = __('Project task updated', 'advancednotifier');
            }
        }

        self::dispatch($targets, $base + ['event' => $event, 'message' => $message]);
    }

    private static function handleFollowup(CommonDBTM $item): void
    {
        $parent = self::resolvePolymorphicParent($item);
        if ($parent === null) {
            return;
        }

        $base = self::baseFor($parent, $parent::getType(), (int)$parent->fields['id'], $item);

        $targets = self::collectActorsForItil($parent);
        unset($targets[self::currentActorId()]);

        $private = self::privateAudience($item, (int)$base['entities_id']);
        if ($private !== null) {
            $private = array_intersect_key($private, self::collectAssignedActorsForItil($parent));
            $targets = array_intersect_key($targets, $private);
        }

        $mentioned = self::dispatchMentions($item, $base, $targets, $private);
        $targets   = array_diff_key($targets, $mentioned);

        if ($private === null) {
            $targets += self::otherTechnicians($base, $targets + $mentioned);
        }

        self::dispatch($targets, $base + [
            'event'   => self::EVENT_COMMENTED,
            'message' => __('New comment', 'advancednotifier'),
        ]);
    }

    private static function handleItilTask(CommonDBTM $item): void
    {
        $type = $item::getType();
        $map  = [
            'TicketTask'  => ['parent' => 'Ticket',  'fk' => 'tickets_id'],
            'ChangeTask'  => ['parent' => 'Change',  'fk' => 'changes_id'],
            'ProblemTask' => ['parent' => 'Problem', 'fk' => 'problems_id'],
        ];
        if (!isset($map[$type])) {
            return;
        }

        $parentType = $map[$type]['parent'];
        $parentId   = (int)($item->fields[$map[$type]['fk']] ?? 0);
        if ($parentId === 0) {
            return;
        }

        $parent = new $parentType();
        if (!$parent->getFromDB($parentId)) {
            return;
        }

        $base = self::baseFor($parent, $parentType, $parentId, $item);

        $targets = self::collectActorsForItil($parent);

        // 'direct' so a group-only opt-out cannot silence the named tech.
        if (!empty($item->fields['users_id_tech'])) {
            $targets[(int)$item->fields['users_id_tech']] = 'direct';
        }

        unset($targets[self::currentActorId()]);

        $private = self::privateAudience($item, (int)$base['entities_id']);
        if ($private !== null) {
            $targets = array_intersect_key($targets, $private);
        }

        $mentioned = self::dispatchMentions($item, $base, $targets, $private);
        $targets   = array_diff_key($targets, $mentioned);

        if ($private === null) {
            $targets += self::otherTechnicians($base, $targets + $mentioned);
        }

        self::dispatch($targets, $base + [
            'event'   => self::EVENT_TASK_ADDED,
            'message' => __('New task', 'advancednotifier'),
        ]);
    }

    private static function handleSolution(CommonDBTM $item): void
    {
        $parent = self::resolvePolymorphicParent($item);
        if ($parent === null) {
            return;
        }

        $base = self::baseFor($parent, $parent::getType(), (int)$parent->fields['id'], $item);

        $updates = $item->updates ?? [];
        if (!empty($updates)) {
            // Only a transition to refused is a refusal, not an arbitrary edit.
            if (!in_array('status', $updates, true)
                || (int)($item->fields['status'] ?? 0) !== \CommonITILValidation::REFUSED) {
                return;
            }
            $targets = self::collectAssignedActorsForItil($parent);
            unset($targets[self::currentActorId()]);
            if ($targets) {
                self::dispatch($targets, $base + [
                    'event'   => self::EVENT_SOLUTION_REFUSED,
                    'message' => __('Solution refused', 'advancednotifier'),
                ]);
            }
            return;
        }

        $targets = self::collectActorsForItil($parent);
        unset($targets[self::currentActorId()]);

        $mentioned = self::dispatchMentions($item, $base, $targets);
        $targets   = array_diff_key($targets, $mentioned);
        $targets += self::otherTechnicians($base, $targets + $mentioned);

        self::dispatch($targets, $base + [
            'event'   => self::EVENT_SOLUTION,
            'message' => __('Solution proposed', 'advancednotifier'),
        ]);
    }

    /** ITILFollowup / ITILSolution both point at their parent the same way. */
    private static function resolvePolymorphicParent(CommonDBTM $item): ?CommonDBTM
    {
        $parentType = (string)($item->fields['itemtype'] ?? '');
        $parentId   = (int)($item->fields['items_id'] ?? 0);

        if ($parentType === '' || $parentId === 0 || !class_exists($parentType)) {
            return null;
        }
        if (!in_array($parentType, ['Ticket', 'Change', 'Problem'], true)) {
            return null;
        }

        $parent = new $parentType();
        if (!$parent->getFromDB($parentId)) {
            return null;
        }
        return $parent;
    }

    /**
     * On add: ping the validator(s). On status change: ping the requester
     * back. Filed against the parent so per-type preferences still apply.
     */
    private static function handleValidation(CommonDBTM $item): void
    {
        $type = $item::getType();
        $map  = [
            'TicketValidation' => ['parent' => 'Ticket', 'fk' => 'tickets_id'],
            'ChangeValidation' => ['parent' => 'Change', 'fk' => 'changes_id'],
        ];
        if (!isset($map[$type])) {
            return;
        }

        $parentType = $map[$type]['parent'];
        $parentId   = (int)($item->fields[$map[$type]['fk']] ?? 0);
        if ($parentId <= 0) {
            return;
        }

        $parent = new $parentType();
        if (!$parent->getFromDB($parentId)) {
            return;
        }

        $isCreate = empty($item->updates ?? []);
        $actor    = self::currentActorId();
        $base     = self::baseFor($parent, $parentType, $parentId, $item);

        if ($isCreate) {
            $targets = self::collectValidationTargets($item);
            unset($targets[$actor]);
            if (empty($targets)) {
                return;
            }

            self::dispatch($targets, $base + [
                'event'   => self::EVENT_VALIDATION,
                'message' => __('Approval requested', 'advancednotifier'),
            ]);
            return;
        }

        $updates = $item->updates ?? [];
        if (!in_array('status', $updates, true)) {
            return;
        }

        $requester = (int)($item->fields['users_id'] ?? 0);
        $targets = self::collectActorsForItil($parent);
        if ($requester > 0) {
            $targets[$requester] = self::CHANNEL_DIRECT;
        }
        unset($targets[$actor]);
        self::dispatch($targets, $base + [
            'event'   => self::EVENT_VALIDATION,
            'message' => __('Approval status changed', 'advancednotifier'),
        ]);
    }

    // GLPI 10.0.7+ uses itemtype_target/items_id_target; older installs
    // only have users_id_validate.
    private static function collectValidationTargets(CommonDBTM $item): array
    {
        $targets    = [];
        $targetType = (string)($item->fields['itemtype_target'] ?? '');
        $targetId   = (int)($item->fields['items_id_target'] ?? 0);

        if ($targetType !== '' && $targetId > 0) {
            if ($targetType === 'User') {
                $targets[$targetId] = 'direct';
            } elseif ($targetType === 'Group') {
                foreach (self::membersOfGroups([$targetId]) as $uid) {
                    $targets[$uid] = 'group';
                }
            }
        }

        if (empty($targets)) {
            $legacy = (int)($item->fields['users_id_validate'] ?? 0);
            if ($legacy > 0) {
                $targets[$legacy] = 'direct';
            }
        }

        return $targets;
    }

    // Only ASSIGN (CommonITILActor::ASSIGN = 2): requesters and observers
    // are noise here. Inlined to avoid an import in hook context.
    private static function handleItilUserLink(CommonDBTM $item, string $parentType, string $fk): void
    {
        $linkType = (int)($item->fields['type'] ?? 0);
        if ($linkType !== 2) {
            return;
        }

        $targetUser = (int)($item->fields['users_id'] ?? 0);
        $parentId   = (int)($item->fields[$fk] ?? 0);
        if ($targetUser <= 0 || $parentId <= 0) {
            return;
        }

        if ($targetUser === self::currentActorId()) {
            return;
        }

        $parent = new $parentType();
        if (!$parent->getFromDB($parentId)) {
            return;
        }

        self::dispatch([$targetUser => 'direct'], self::baseFor($parent, $parentType, $parentId, $item) + [
            'event'   => self::EVENT_ASSIGNED,
            'message' => __('You have been assigned', 'advancednotifier'),
        ]);
    }

    private static function handleItilGroupLink(CommonDBTM $item, string $parentType, string $fk): void
    {
        $linkType = (int)($item->fields['type'] ?? 0);
        if ($linkType !== CommonITILActor::ASSIGN
            && !($linkType === CommonITILActor::REQUESTER && Config::get('requester_groups_enabled'))) {
            return;
        }

        $groupId  = (int)($item->fields['groups_id'] ?? 0);
        $parentId = (int)($item->fields[$fk] ?? 0);
        if ($groupId <= 0 || $parentId <= 0) {
            return;
        }

        $parent = new $parentType();
        if (!$parent->getFromDB($parentId)) {
            return;
        }

        $actor   = self::currentActorId();
        $targets = [];
        foreach (self::membersOfGroups([$groupId]) as $uid) {
            if ($uid !== $actor) {
                $targets[$uid] = 'group';
            }
        }

        if (empty($targets)) {
            return;
        }

        self::dispatch($targets, self::baseFor($parent, $parentType, $parentId, $item) + [
            'event'   => self::EVENT_ASSIGNED,
            'group_id' => $groupId,
            'message' => $linkType === CommonITILActor::ASSIGN
                ? __('Your group has been assigned', 'advancednotifier') : __('Your group has been added as requester', 'advancednotifier'),
        ]);
    }

    private static function handleProjectTaskTeamLink(CommonDBTM $item): void
    {
        $taskId     = (int)($item->fields['projecttasks_id'] ?? 0);
        $memberType = (string)($item->fields['itemtype'] ?? '');
        $memberId   = (int)($item->fields['items_id'] ?? 0);
        if ($taskId <= 0 || $memberId <= 0) {
            return;
        }

        $task = new ProjectTask();
        if (!$task->getFromDB($taskId)) {
            return;
        }

        $actor   = self::currentActorId();
        $targets = [];

        if ($memberType === 'User') {
            if ($memberId !== $actor) {
                $targets[$memberId] = 'direct';
            }
        } elseif ($memberType === 'Group') {
            foreach (self::membersOfGroups([$memberId]) as $uid) {
                if ($uid !== $actor) {
                    $targets[$uid] = 'group';
                }
            }
        }

        if (empty($targets)) {
            return;
        }

        self::dispatch($targets, self::baseFor($task, 'ProjectTask', $taskId) + [
            'event'   => self::EVENT_ASSIGNED,
            'message' => __('You have been added to a project task', 'advancednotifier'),
        ]);
    }

    // ------------------------------------------------------------------ mentions

    /**
     * Returns the mentioned users so the caller can subtract them from the
     * generic recipients — being named beats being an actor.
     *
     * A mention only reaches someone who could already open the item: an
     * actor, or a READALL holder in its entity. Otherwise any author could
     * leak a title to any user by typing their login.
     *
     * @param  array<int, string>    $actors
     * @param  array<int, int>|null  $private audience of a private source, null when public
     * @return array<int, string>
     */
    private static function dispatchMentions(CommonDBTM $source, array $base, array $actors, ?array $private = null): array
    {
        if (!Config::get('mentions_enabled')) {
            return [];
        }

        $content = Mention::contentOf($source);
        if ($content === '') {
            return [];
        }

        $actor   = self::currentActorId();
        $targets = [];
        foreach (Mention::extract($content) as $uid) {
            if ($uid > 0 && $uid !== $actor) {
                $targets[$uid] = 'direct';
            }
        }

        if (empty($targets)) {
            return [];
        }

        $readAll = isset(self::READALL_RIGHTS[$base['itemtype']])
            ? self::usersWithRightInEntity(self::READALL_RIGHTS[$base['itemtype']], self::READALL, (int)$base['entities_id'])
            : [];
        foreach (array_keys($targets) as $uid) {
            $visible = isset($actors[$uid]) || isset($readAll[$uid]);
            if (!$visible || ($private !== null && !isset($private[$uid]))) {
                unset($targets[$uid]);
            }
        }

        if (empty($targets)) {
            return [];
        }

        self::dispatch($targets, $base + [
            'event'   => self::EVENT_MENTION,
            'message' => __('You were mentioned', 'advancednotifier'),
        ]);

        return $targets;
    }

    // ------------------------------------------------------------------ actor collection

    /**
     * [user_id => channel]. Direct beats group when both apply, so a
     * group-only opt-out cannot silence a personal actor.
     */
    private static function collectActorsForItil(CommonDBTM $item, bool $assignedOnly = false): array
    {
        global $DB;

        $type = $item::getType();
        $id   = (int)$item->fields['id'];

        $linkMap = self::itilLinkMap();
        if (!isset($linkMap[$type]) || $id <= 0) {
            return [];
        }

        $users  = [];
        $groups = [];
        $where = [$linkMap[$type]['fk'] => $id];

        $rs = $DB->request([
            'SELECT' => ['users_id'],
            'FROM'   => $linkMap[$type]['users'],
            'WHERE'  => $assignedOnly ? $where + ['type' => CommonITILActor::ASSIGN] : $where,
        ]);
        foreach ($rs as $row) {
            $uid = (int)$row['users_id'];
            if ($uid > 0) {
                $users[$uid] = 'direct';
            }
        }

        $rs = $DB->request([
            'SELECT' => ['groups_id'],
            'FROM'   => $linkMap[$type]['groups'],
            'WHERE'  => $where + [
                'type' => !$assignedOnly && Config::get('requester_groups_enabled')
                    ? [CommonITILActor::ASSIGN, CommonITILActor::REQUESTER] : CommonITILActor::ASSIGN,
            ],
        ]);
        foreach ($rs as $row) {
            $gid = (int)$row['groups_id'];
            if ($gid > 0) {
                $groups[$gid] = $gid;
            }
        }

        foreach (self::membersOfGroups(array_values($groups)) as $uid) {
            if (!isset($users[$uid])) {
                $users[$uid] = 'group';
            }
        }

        return $users;
    }

    /** Notify only assigned users and members of assigned groups. */
    private static function collectAssignedActorsForItil(CommonDBTM $item): array
    {
        return self::collectActorsForItil($item, true);
    }

    /** @return array<int, string> [user_id => 'entity'] */
    private static function collectEntityWatchers(string $type, int $entities_id): array
    {
        global $DB;

        if (!Config::get('entity_watch_enabled') || !isset(self::ENTITY_WATCH_RIGHTS[$type])) {
            return [];
        }

        $prefTable = 'glpi_plugin_advancednotifier_preferences';
        if (!$DB->tableExists($prefTable) || !$DB->fieldExists($prefTable, EntityDefaults::column(strtolower($type)))) {
            return [];
        }

        $slug = strtolower($type);

        $rs = $DB->request([
            'SELECT'     => ['glpi_profiles_users.users_id'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_profiles_users',
            'INNER JOIN' => [
                'glpi_profilerights' => ['ON' => [
                    'glpi_profilerights'  => 'profiles_id',
                    'glpi_profiles_users' => 'profiles_id',
                ]],
            ],
            'LEFT JOIN'  => [
                $prefTable => ['ON' => [
                    $prefTable            => 'users_id',
                    'glpi_profiles_users' => 'users_id',
                ]],
            ] + EntityDefaults::watcherJoin(),
            'WHERE'      => [
                'glpi_profilerights.name' => self::ENTITY_WATCH_RIGHTS[$type],
                new QueryExpression('(`glpi_profilerights`.`rights` & ' . UPDATE . ') = ' . UPDATE),
                ['AND' => [self::profileEntityScope($entities_id)]],
                ['AND' => [EntityDefaults::watcherCriteria($slug, $prefTable)]],
            ],
        ]);

        $users = [];
        foreach ($rs as $row) {
            $uid = (int)$row['users_id'];
            if ($uid > 0) {
                $users[$uid] = self::CHANNEL_ENTITY;
            }
        }
        return $users;
    }

    /** Profile assignments that reach the entity, directly or through a recursive ancestor. */
    private static function profileEntityScope(int $entities_id): array
    {
        $ancestors = array_values(array_map('intval', getAncestorsOf('glpi_entities', $entities_id)));

        $scope = ['glpi_profiles_users.entities_id' => $entities_id];
        if (!empty($ancestors)) {
            $scope = ['OR' => [
                $scope,
                [
                    'glpi_profiles_users.entities_id'  => $ancestors,
                    'glpi_profiles_users.is_recursive' => 1,
                ],
            ]];
        }
        return $scope;
    }

    /** @return array<int, int> active users holding $bit on $right in the entity */
    private static function usersWithRightInEntity(string $right, int $bit, int $entities_id): array
    {
        global $DB;

        $rs = $DB->request([
            'SELECT'     => ['glpi_profiles_users.users_id'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_profiles_users',
            'INNER JOIN' => [
                'glpi_profilerights' => ['ON' => [
                    'glpi_profilerights'  => 'profiles_id',
                    'glpi_profiles_users' => 'profiles_id',
                ]],
            ],
            'WHERE'      => [
                'glpi_profilerights.name' => $right,
                new QueryExpression('(`glpi_profilerights`.`rights` & ' . $bit . ') = ' . $bit),
            ] + self::profileEntityScope($entities_id),
        ]);

        $users = [];
        foreach ($rs as $row) {
            $uid = (int)$row['users_id'];
            if ($uid > 0) {
                $users[$uid] = $uid;
            }
        }
        return $users;
    }

    /**
     * Who may see a private followup/task, mirroring core: SEEPRIVATE holders
     * plus, for tasks, the assigned tech and tech group.
     *
     * @return array<int, int>|null null when the source is not private
     */
    private static function privateAudience(CommonDBTM $source, int $entities_id): ?array
    {
        if (empty($source->fields['is_private'])) {
            return null;
        }

        $class = get_class($source);
        $right = property_exists($class, 'rightname') ? (string)$class::$rightname : '';
        $bit   = defined($class . '::SEEPRIVATE') ? (int)constant($class . '::SEEPRIVATE') : self::SEEPRIVATE;

        $users = $right !== '' ? self::usersWithRightInEntity($right, $bit, $entities_id) : [];

        if (!empty($source->fields['users_id_tech'])) {
            $uid = (int)$source->fields['users_id_tech'];
            $users[$uid] = $uid;
        }
        if (!empty($source->fields['groups_id_tech'])) {
            foreach (self::membersOfGroups([(int)$source->fields['groups_id_tech']]) as $uid) {
                $users[$uid] = $uid;
            }
        }

        return $users;
    }

    private static function itilLinkMap(): array
    {
        return [
            'Ticket'  => ['users' => 'glpi_tickets_users',  'groups' => 'glpi_groups_tickets',  'fk' => 'tickets_id'],
            'Change'  => ['users' => 'glpi_changes_users',  'groups' => 'glpi_changes_groups',  'fk' => 'changes_id'],
            'Problem' => ['users' => 'glpi_problems_users', 'groups' => 'glpi_groups_problems', 'fk' => 'problems_id'],
        ];
    }

    /**
     * @param  int[] $groupIds
     * @return int[] distinct member ids, empty for an empty input
     */
    private static function membersOfGroups(array $groupIds): array
    {
        global $DB;

        $groupIds = array_values(array_filter(array_map('intval', $groupIds)));
        if (empty($groupIds)) {
            return [];
        }

        $groupIds = self::expandGroups($groupIds);
        $rs = $DB->request([
            'SELECT'          => ['users_id'],
            'DISTINCT'        => true,
            'FROM'            => 'glpi_groups_users',
            'WHERE'           => ['groups_id' => $groupIds],
        ]);

        $users = [];
        foreach ($rs as $row) {
            $uid = (int)$row['users_id'];
            if ($uid > 0) {
                $users[$uid] = $uid;
            }
        }
        return array_values($users);
    }

    private static function expandGroups(array $ids): array
    {
        global $DB;
        if (!$ids) {
            return $ids;
        }
        // GLPI 11 has a per-group flag; on 10 use the instance setting.
        $nativeFlag = $DB->fieldExists('glpi_groups', 'recursive_membership');
        if (!$nativeFlag && !Config::get('nested_groups_enabled')) {
            return $ids;
        }
        $where = ['id' => $ids];
        if ($nativeFlag) {
            $where['recursive_membership'] = 1;
        }
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_groups',
            'WHERE' => $where]) as $group) {
            $ids = array_merge($ids, array_values(getSonsOf('glpi_groups', (int)$group['id'])));
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    private static function collectProjectTaskMembers(int $taskId): array
    {
        global $DB;

        $users  = [];
        $groups = [];

        $rs = $DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => 'glpi_projecttaskteams',
            'WHERE'  => ['projecttasks_id' => $taskId],
        ]);
        foreach ($rs as $row) {
            if ($row['itemtype'] === 'User') {
                $uid = (int)$row['items_id'];
                if ($uid > 0) {
                    $users[$uid] = 'direct';
                }
            } elseif ($row['itemtype'] === 'Group') {
                $gid = (int)$row['items_id'];
                if ($gid > 0) {
                    $groups[$gid] = $gid;
                }
            }
        }

        foreach (self::membersOfGroups(array_values($groups)) as $uid) {
            if (!isset($users[$uid])) {
                $users[$uid] = 'group';
            }
        }

        return $users;
    }

    private static function formatItemTitle(CommonDBTM $item): string
    {
        $type = $item::getType();
        $id   = (int)$item->fields['id'];
        $name = (string)($item->fields['name'] ?? '');
        if ($name === '') {
            $name = '#' . $id;
        }
        $name = Toolbox::substr($name, 0, 180);
        return sprintf('[%s #%d] %s', $type, $id, $name);
    }

    /** Shared title / url / entity payload for every event on an item. */
    private static function baseFor(CommonDBTM $item, string $itemtype, int $items_id, ?CommonDBTM $source = null): array
    {
        return [
            'itemtype'    => $itemtype,
            'items_id'    => $items_id,
            'entities_id' => (int)($item->fields['entities_id'] ?? 0),
            'title'       => self::formatItemTitle($item),
            'url'         => $itemtype::getFormURLWithID($items_id, false),
            'source_itemtype' => $source ? $source::getType() : $itemtype,
            'source_items_id' => $source ? (int)$source->fields['id'] : $items_id,
        ];
    }

    // ------------------------------------------------------------------ insert / read / cleanup

    // Lazy migration for installs that never re-ran the plugin installer.
    // Once-per-request, no-op after the first call.
    private static function ensureNotificationsSchema(): void
    {
        global $DB;

        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        if (!$DB->tableExists(self::getTable())) {
            return;
        }

        $columns = [
            'channel'       => "VARCHAR(10) NOT NULL DEFAULT '' AFTER `event`",
            'entities_id'   => "INT UNSIGNED NOT NULL DEFAULT 0 AFTER `actor_users_id`",
            'snoozed_until' => "TIMESTAMP NULL DEFAULT NULL AFTER `is_read`",
            'source_itemtype' => "VARCHAR(100) NOT NULL DEFAULT ''",
            'source_items_id' => "INT UNSIGNED NOT NULL DEFAULT 0",
            'delivery_key' => "VARCHAR(64) NULL DEFAULT NULL",
        ];

        foreach ($columns as $column => $definition) {
            if ($DB->fieldExists(self::getTable(), $column)) {
                continue;
            }
            // Raw DDL: interpolate only hardcoded identifiers, never input.
            $DB->doQuery(
                'ALTER TABLE `' . self::getTable() . '` ADD COLUMN `' . $column . '` ' . $definition
            );
        }
    }

    /** Single-recipient wrapper over dispatch(). */
    public static function insert(array $data): void
    {
        $users_id = (int)($data['users_id'] ?? 0);
        if ($users_id <= 0) {
            return;
        }
        $channel = (string)($data['channel'] ?? '');
        unset($data['users_id'], $data['channel']);

        self::dispatch([$users_id => $channel], $data);
    }

    /**
     * Three queries regardless of group size: recipient check, dedup scan,
     * one multi-row insert.
     *
     * @param array<int, string> $targets [user_id => channel]
     */
    public static function dispatch(array $targets, array $payload): void
    {
        $itemtype = (string)($payload['itemtype'] ?? '');
        $items_id = (int)($payload['items_id'] ?? 0);
        $event    = (string)($payload['event'] ?? '');

        if (empty($targets) || $itemtype === '' || $items_id === 0 || $event === '') {
            return;
        }

        if (!Config::isEventEnabled($event)) {
            return;
        }

        self::ensureNotificationsSchema();
        $payload['actor_users_id'] = $payload['actor_users_id'] ?? self::currentActorId();
        $payload['delivery_key'] = $payload['delivery_key'] ?? hash('sha256', serialize([
            $itemtype, $items_id, $event, $payload['actor_users_id'], $payload['entities_id'] ?? 0,
            $payload['source_itemtype'] ?? '', $payload['source_items_id'] ?? 0,
            $payload['message'] ?? '', intdiv(time(), self::DEDUP_WINDOW_SECONDS),
        ]));
        if (Config::get('outbox_enabled')) {
            try {
                if (Outbox::enqueue($targets, $payload)) {
                    return;
                }
            } catch (\Throwable $exception) {
                // The same delivery key makes the direct fallback safe if enqueue already committed.
            }
            Outbox::log('enqueue_failed');
        }
        try {
            self::deliverNow($targets, $payload);
        } catch (\Throwable $exception) {
            Outbox::log('direct_delivery_failed');
            Toolbox::logInFile('notifier', 'In-app notification delivery failed.' . PHP_EOL);
        }
    }

    public static function deliverNow(array $targets, array $payload): void
    {
        global $DB;
        $itemtype = (string)$payload['itemtype'];
        $items_id = (int)$payload['items_id'];
        $event = (string)$payload['event'];
        if (!in_array($itemtype, self::PARENTS, true) || !Config::isEventEnabled($event)) {
            return;
        }
        if ($DB->inTransaction()) {
            // A queued event must not resurrect a deleted or transferred ticket.
            $parent = new $itemtype();
            if (!$parent->getFromDB($items_id) || !empty($parent->fields['is_deleted'])
                || (int)($parent->fields['entities_id'] ?? 0) !== (int)$payload['entities_id']) {
                return;
            }
            $sourceType = (string)($payload['source_itemtype'] ?? $itemtype);
            $sourceId = (int)($payload['source_items_id'] ?? $items_id);
            if ($sourceType !== $itemtype || $sourceId !== $items_id) {
                $source = getItemForItemtype($sourceType);
                if (!$source || !$source->getFromDB($sourceId)) {
                    return;
                }
            }
        }

        $userIds = [];
        foreach (array_keys($targets) as $uid) {
            $uid = (int)$uid;
            if ($uid > 0) {
                $userIds[$uid] = $uid;
            }
        }
        if (empty($userIds)) {
            return;
        }

        // Groups routinely still contain disabled accounts.
        $userIds = self::filterActiveUsers($userIds);
        if (empty($userIds)) {
            return;
        }

        // A single form save fires several hooks.
        $recent = $DB->request([
            'SELECT' => ['users_id'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'users_id' => array_values($userIds),
                'itemtype' => $itemtype,
                'items_id' => $items_id,
                'event'    => $event,
                'source_itemtype' => (string)($payload['source_itemtype'] ?? $itemtype),
                'source_items_id' => (int)($payload['source_items_id'] ?? $items_id),
                'is_read'  => 0,
                new QueryExpression(
                    '`date_creation` > NOW() - INTERVAL ' . self::DEDUP_WINDOW_SECONDS . ' SECOND'
                ),
            ],
        ]);
        foreach ($recent as $row) {
            unset($userIds[(int)$row['users_id']]);
        }
        if (empty($userIds)) {
            return;
        }

        $actor   = (int)($payload['actor_users_id'] ?? 0);
        $entity  = (int)($payload['entities_id'] ?? 0);
        $title   = (string)($payload['title'] ?? '');
        $message = (string)($payload['message'] ?? '');
        $url     = (string)($payload['url'] ?? '');

        $rows = [];
        foreach ($userIds as $uid) {
            $rows[] = [
                'users_id'       => $uid,
                'actor_users_id' => $actor,
                'entities_id'    => $entity,
                'itemtype'       => $itemtype,
                'items_id'       => $items_id,
                'event'          => $event,
                'channel'        => (string)($targets[$uid] ?? ''),
                'title'          => $title,
                'message'        => $message,
                'url'            => $url,
                'is_read'        => 0,
                'source_itemtype' => (string)($payload['source_itemtype'] ?? $itemtype),
                'source_items_id' => (int)($payload['source_items_id'] ?? $items_id),
                'delivery_key' => $payload['delivery_key'] ?? null,
            ];
        }

        self::bulkInsert($rows);
    }

    /** @param array<int,int> $userIds @return array<int,int> */
    private static function filterActiveUsers(array $userIds): array
    {
        global $DB;

        $rs = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_users',
            'WHERE'  => [
                'id'         => array_values($userIds),
                'is_active'  => 1,
                'is_deleted' => 0,
            ],
        ]);

        $active = [];
        foreach ($rs as $row) {
            $id = (int)$row['id'];
            $active[$id] = $id;
        }
        return $active;
    }

    /**
     * MySQL stamps the dates so they stay comparable with the NOW()-based
     * dedup and retention windows even if PHP and the DB clocks differ.
     */
    private static function bulkInsert(array $rows): void
    {
        global $DB;

        if (empty($rows)) {
            return;
        }

        $columns = array_keys($rows[0]);
        $quoted  = array_map(static fn($c) => $DB->quoteName($c), $columns);
        $quoted[] = $DB->quoteName('date_creation');
        $quoted[] = $DB->quoteName('date_mod');

        $tuples = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($columns as $column) {
                $values[] = self::quoteValue($row[$column]);
            }
            $values[] = 'NOW()';
            $values[] = 'NOW()';
            $tuples[] = '(' . implode(', ', $values) . ')';
        }

        // Raw multi-row insert the builder cannot express; every value goes through quoteValue().
        $ok = $DB->doQuery(
            'INSERT INTO ' . $DB->quoteName(self::getTable())
            . ' (' . implode(', ', $quoted) . ') VALUES ' . implode(', ', $tuples)
            . ' ON DUPLICATE KEY UPDATE `id` = `id`'
        );
        if (!$ok) {
            throw new \RuntimeException('notification_insert_failed');
        }
    }

    /** Quote a literal using the connection's SQL escaping, not identifier quoting. */
    private static function quoteValue($value): string
    {
        global $DB;

        if ($value === null) {
            return 'NULL';
        }
        if (is_int($value) || is_bool($value)) {
            return (string)(int)$value;
        }

        $value = (string)$value;

        if (method_exists($DB, 'escape')) {
            return "'" . $DB->escape($value) . "'";
        }

        throw new \RuntimeException('Database connection does not support SQL escaping');
    }

    /** Ownership, preferences, entity visibility and the snooze window. */
    private static function feedCriteria(int $users_id, bool $unreadOnly = false): array
    {
        $table = self::getTable();

        // Qualified: getForUser() joins glpi_users, which has its own
        // entities_id and date columns.
        $where = [$table . '.users_id' => $users_id];

        if ($unreadOnly) {
            $where[$table . '.is_read'] = 0;
        }

        $filter = self::prefFilterExpression($users_id);
        if ($filter !== null) {
            $where[] = $filter;
        }

        // Hidden from the badge too, which is the point of snoozing.
        $where[] = new QueryExpression(
            '(`' . $table . '`.`snoozed_until` IS NULL OR `' . $table . '`.`snoozed_until` <= NOW())'
        );

        $entityRestrict = getEntitiesRestrictCriteria($table, 'entities_id');
        if (!empty($entityRestrict)) {
            $where[] = $entityRestrict;
        }
        $prefs = self::getPreferences($users_id);
        $hiddenStatuses = [];
        foreach (['show_resolved' => Ticket::SOLVED, 'show_closed' => Ticket::CLOSED] as $setting => $status) {
            if (!$prefs[$setting]) {
                $hiddenStatuses[] = $status;
            }
        }
        if ($hiddenStatuses) {
            $statuses = implode(', ', $hiddenStatuses);
            $where[] = new QueryExpression("(`{$table}`.`itemtype` <> 'Ticket' OR NOT EXISTS "
                . "(SELECT 1 FROM `glpi_tickets` WHERE `id` = `{$table}`.`items_id` AND `status` IN ({$statuses})))");
        }

        return $where;
    }

    /**
     * Classify existing personal notifications by the ticket's current state.
     * These filters never broaden the set of notifications a user can read.
     */
    private static function queueExpression(int $users_id, string $queue): ?QueryExpression
    {
        if ($queue === '') {
            return null;
        }
        if (!in_array($queue, self::QUEUES, true)
            || $users_id <= 0
            || ($queue === 'other' && !Session::haveRight('ticket', Ticket::STEAL))) {
            return new QueryExpression('1 = 0');
        }

        $table = self::getTable();
        $ticket = '`' . $table . '`.`items_id`';
        $assignedUser = "EXISTS (SELECT 1 FROM `glpi_tickets_users` AS `nu` WHERE `nu`.`tickets_id` = {$ticket} AND `nu`.`type` = 2 AND `nu`.`users_id` = {$users_id})";
        $groups = $queue === 'team' || $queue === 'other'
            ? implode(',', array_merge([0], self::membershipGroups($users_id))) : '0';
        $assignedGroup = "EXISTS (SELECT 1 FROM `glpi_groups_tickets` AS `ng` WHERE `ng`.`tickets_id` = {$ticket} AND `ng`.`type` = 2 AND `ng`.`groups_id` IN ({$groups}))";
        $anyAssignment = self::ticketAssignmentExpression($ticket);

        $condition = match ($queue) {
            'new' => "NOT ({$anyAssignment}) AND `nt`.`status` NOT IN (5, 6)",
            'mine' => "{$assignedUser} AND `nt`.`status` NOT IN (5, 6)",
            'team' => "{$assignedGroup} AND NOT ({$assignedUser}) AND `nt`.`status` NOT IN (5, 6)",
            'other' => "NOT ({$assignedUser}) AND NOT ({$assignedGroup}) AND ({$anyAssignment}) AND `nt`.`status` NOT IN (5, 6)",
            'resolved' => '`nt`.`status` = 5',
            'closed' => '`nt`.`status` = 6',
            'ended' => '`nt`.`status` IN (5, 6)',
        };

        return new QueryExpression(
            '`' . $table . "`.`itemtype` = 'Ticket' AND EXISTS "
            . "(SELECT 1 FROM `glpi_tickets` AS `nt` WHERE `nt`.`id` = {$ticket} AND `nt`.`is_deleted` = 0 AND ({$condition}))"
        );
    }

    private static function ticketAssignmentExpression(string $ticketId): string
    {
        return "EXISTS (SELECT 1 FROM `glpi_tickets_users` AS `nau` WHERE `nau`.`tickets_id` = {$ticketId} AND `nau`.`type` = 2 AND `nau`.`users_id` > 0)"
            . " OR EXISTS (SELECT 1 FROM `glpi_groups_tickets` AS `nag` WHERE `nag`.`tickets_id` = {$ticketId} AND `nag`.`type` = 2)"
            . " OR EXISTS (SELECT 1 FROM `glpi_suppliers_tickets` AS `nas` WHERE `nas`.`tickets_id` = {$ticketId} AND `nas`.`type` = 2)";
    }

    /** Surface recent unassigned tickets even when no creation hook recorded a notification. */
    private static function recentUnassigned(int $users_id, string $search = '', string $type = '', string $queue = '', array $filters = [], int $onlyId = 0): array
    {
        global $DB;
        $prefs = self::getPreferences($users_id);
        if (!in_array($type, ['', 'Ticket'], true) || !in_array($queue, ['', 'new'], true)
            || $users_id !== (int)Session::getLoginUserID() || !self::canSeeNewTickets()
            || empty($prefs['notify_ticket_entity'])
            || !$prefs['notify_event_created'] || !Config::isEventEnabled(self::EVENT_CREATED)) {
            return [];
        }
        $table = self::getTable();
        $where = ['glpi_tickets.is_deleted' => 0, 'NOT' => ['glpi_tickets.status' => [Ticket::SOLVED, Ticket::CLOSED]]];
        $entityScope = getEntitiesRestrictCriteria('glpi_tickets', 'entities_id');
        if ($entityScope) {
            $where[] = $entityScope;
        }
        $where[] = new QueryExpression('`glpi_tickets`.`date_creation` >= NOW() - INTERVAL 7 DAY');
        $where[] = new QueryExpression('NOT (' . self::ticketAssignmentExpression('`glpi_tickets`.`id`') . ')');
        $where[] = new QueryExpression("NOT EXISTS (SELECT 1 FROM `{$table}` AS `seen` WHERE `seen`.`users_id` = {$users_id}"
            . " AND `seen`.`itemtype` = 'Ticket' AND `seen`.`items_id` = `glpi_tickets`.`id`)");
        if ($search !== '') {
            $literal = strtr(Text::unsanitize($search), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $where[] = new QueryExpression('`glpi_tickets`.`name` LIKE ' . self::quoteValue('%' . $literal . '%') . " ESCAPE '!'");
        }
        if ($onlyId > 0) {
            $where['glpi_tickets.id'] = $onlyId;
        }
        if (!empty($filters['status'])) {
            $where[] = ['glpi_tickets.status' => (int)$filters['status']];
        }
        foreach (['from' => '>=', 'until' => '<'] as $key => $operator) {
            $date = (string)($filters[$key] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                $where[] = ['glpi_tickets.date_creation' => [$operator, $date]];
            }
        }
        $rows = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'entities_id', new QueryExpression('UNIX_TIMESTAMP(`date_creation`) AS `created_ts`')],
            'FROM' => 'glpi_tickets', 'WHERE' => $where, 'ORDER' => ['date_creation DESC', 'id DESC'], 'LIMIT' => 100,
        ]) as $row) {
            $id = (int)$row['id'];
            $ticket = self::visibleItem('Ticket', $id);
            if ($ticket && self::isUnassignedTicket($ticket)) {
                $rows[] = [
                    'id' => -$id, 'users_id' => $users_id, 'entities_id' => (int)$row['entities_id'],
                    'itemtype' => 'Ticket', 'items_id' => $id, 'event' => self::EVENT_CREATED,
                    'title' => self::formatItemTitle($ticket), 'message' => __('New unassigned ticket', 'advancednotifier'),
                    'url' => Ticket::getFormURLWithID($id, false), 'is_read' => 0, 'channel' => self::CHANNEL_NEW,
                    'created_ts' => (int)$row['created_ts'],
                ];
            }
        }
        return $rows;
    }

    private static function canSeeNewTickets(): bool
    {
        return Session::getCurrentInterface() === 'central'
            && Session::haveRightsOr('ticket', [Ticket::READALL, Ticket::READASSIGN, Ticket::OWN]);
    }

    private static function listCriteria(int $users_id, string $search, string $type, bool $unreadOnly, string $queue = '', array $filters = []): array
    {
        $table = self::getTable();
        $where = self::feedCriteria($users_id, $unreadOnly);
        $queueFilter = self::queueExpression($users_id, $queue);
        if ($queueFilter !== null) {
            $where[] = $queueFilter;
        }
        $status = (int)($filters['status'] ?? 0);
        if ($status > 0) {
            $where[] = new QueryExpression(
                "`{$table}`.`itemtype` = 'Ticket' AND EXISTS (SELECT 1 FROM `glpi_tickets` WHERE `id` = `{$table}`.`items_id` AND `status` = {$status})"
            );
        }
        foreach (['from' => '>=', 'until' => '<'] as $key => $operator) {
            $date = (string)($filters[$key] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                $where[] = [$table . '.date_creation' => [$operator, $date]];
            }
        }
        if ($type === 'mention') {
            $where[$table . '.event'] = 'mention';
        } elseif (in_array($type, ['Ticket', 'Change', 'Problem', 'ProjectTask'], true)) {
            $where[$table . '.itemtype'] = $type;
        }
        $search = trim($search);
        if ($search !== '') {
            $literal = strtr(Text::unsanitize($search), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $like = self::quoteValue('%' . $literal . '%');
            $where[] = new QueryExpression("(`{$table}`.`title` LIKE {$like} ESCAPE '!' OR `{$table}`.`message` LIKE {$like} ESCAPE '!')");
        }

        return $where;
    }

    private static function membershipGroups(int $users_id): array
    {
        global $DB;
        static $cache = [];
        if (isset($cache[$users_id])) {
            return $cache[$users_id];
        }
        $groups = $ancestors = [];
        $nativeFlag = $DB->fieldExists('glpi_groups', 'recursive_membership');
        foreach ($DB->request(['SELECT' => ['groups_id'], 'FROM' => 'glpi_groups_users',
            'WHERE' => ['users_id' => $users_id]]) as $row) {
            $id = (int)$row['groups_id'];
            $groups[] = $id;
            if ($nativeFlag || Config::get('nested_groups_enabled')) {
                $ancestors = array_merge($ancestors, array_values(getAncestorsOf('glpi_groups', $id)));
            }
        }
        if ($ancestors && $nativeFlag) {
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_groups',
                'WHERE' => ['id' => array_values(array_unique($ancestors)), 'recursive_membership' => 1]]) as $row) {
                $groups[] = (int)$row['id'];
            }
        } elseif ($ancestors) {
            $groups = array_merge($groups, array_map('intval', $ancestors));
        }
        return $cache[$users_id] = array_values(array_unique($groups));
    }

    public static function visibleItem(string $type, int $id): ?CommonDBTM
    {
        if ($id <= 0 || !in_array($type, self::PARENTS, true)) {
            return null;
        }
        $key = $type . ':' . $id;
        if (!array_key_exists($key, self::$visibleItems)) {
            $item = new $type();
            self::$visibleItems[$key] = $item->can($id, READ) && empty($item->fields['is_deleted']) ? $item : null;
        }
        return self::$visibleItems[$key];
    }

    private static function isRowVisible(int $users_id, array $row): bool
    {
        if ($users_id !== (int)Session::getLoginUserID() || (int)$row['users_id'] !== $users_id) {
            return false;
        }
        $item = self::visibleItem($row['itemtype'], (int)$row['items_id']);
        if (!$item || (int)($item->fields['entities_id'] ?? 0) !== (int)$row['entities_id']) {
            return false;
        }
        if (($row['channel'] ?? '') === self::CHANNEL_OTHER
            && (!Session::haveRight('ticket', Ticket::STEAL) || !self::getPreferences($users_id)['notify_others'])) {
            return false;
        }
        $type = $row['source_itemtype'] ?? '';
        $id = (int)($row['source_items_id'] ?? 0);
        if ($type === '' || ($type === $row['itemtype'] && $id === (int)$row['items_id'])) {
            return true;
        }
        if ($id <= 0 || !in_array($type, ['ITILFollowup', 'ITILSolution', 'TicketTask', 'ChangeTask',
            'ProblemTask', 'TicketValidation', 'ChangeValidation', 'Ticket_User', 'Change_User',
            'Problem_User', 'Group_Ticket', 'Change_Group', 'Group_Problem'], true)) {
            return false;
        }
        $key = $type . ':' . $id;
        if (!array_key_exists($key, self::$visibleSources)) {
            $source = new $type();
            self::$visibleSources[$key] = $source->getFromDB($id)
                && (empty($source->fields['is_private']) || $source->can($id, READ));
        }
        return self::$visibleSources[$key];
    }

    private static function visibleRows(int $users_id, array $where, int $want = 1000, bool $actor = false): array
    {
        global $DB;
        self::ensureNotificationsSchema();
        $table = self::getTable();
        $query = [
            'SELECT'    => [
                $table . '.*',
                'glpi_users.firstname AS actor_firstname',
                'glpi_users.realname AS actor_realname',
                'glpi_users.name AS actor_login',
                'glpi_users.picture AS actor_picture',
                new QueryExpression('UNIX_TIMESTAMP(`' . $table . '`.`date_creation`) AS `created_ts`'),
            ],
            'FROM'      => $table,
            'LEFT JOIN' => [
                'glpi_users' => [
                    'ON' => [
                        'glpi_users' => 'id',
                        $table       => 'actor_users_id',
                    ],
                ],
            ],
            'WHERE'     => $where,
            // id DESC breaks ties so paging stays stable across requests.
            'ORDER'     => [$table . '.date_creation DESC', $table . '.id DESC'],
            'LIMIT'     => 100,
        ];
        if (!$actor) {
            unset($query['LEFT JOIN']);
            $query['SELECT'] = [$table . '.*'];
        }
        $visible = [];
        // Keep polling work bounded even for accounts with a very large history.
        for ($start = 0; $start < 1000 && count($visible) < $want; $start += 100) {
            $rows = $DB->request($query + ['START' => $start]);
            foreach ($rows as $row) {
                if (self::isRowVisible($users_id, $row)) {
                    $visible[] = $row;
                }
            }
            if (count($rows) < 100) {
                break;
            }
        }
        return $visible;
    }

    public static function getForUser(int $users_id, int $limit = 25, int $offset = 0, string $search = '', string $type = '', bool $unreadOnly = false, string $queue = '', array $filters = []): array
    {
        $where = self::listCriteria($users_id, $search, $type, $unreadOnly, $queue, $filters);
        $rows = [];
        $raw = array_merge(self::visibleRows($users_id, $where, $offset + $limit, true),
            self::recentUnassigned($users_id, $search, $type, $queue, $filters));
        usort($raw, static fn(array $a, array $b): int => [(int)$b['created_ts'], (int)$b['id']] <=> [(int)$a['created_ts'], (int)$a['id']]);
        $caps = [];
        foreach (array_slice($raw, $offset, $limit) as $row) {
            $key = $row['itemtype'] . ':' . (int)$row['items_id'];
            if (!isset($caps[$key])) {
                $item = QuickAction::supports($row['itemtype']) ? new $row['itemtype']() : null;
                if ($item instanceof CommonDBTM && $item->getFromDB((int)$row['items_id'])) {
                    $caps[$key] = QuickAction::capabilities($item);
                } else {
                    $caps[$key] = ['can_update' => false, 'can_take' => false, 'can_followup' => false];
                }
            }
            $isSystem = (int)($row['actor_users_id'] ?? 0) === 0;
            $rows[] = [
                'id'         => (int)$row['id'],
                'itemtype'   => $row['itemtype'],
                'items_id'   => (int)$row['items_id'],
                'event'      => $row['event'],
                'title'      => $row['title'],
                'message'    => $row['message'],
                'url'        => $row['url'],
                'is_read'    => (bool)$row['is_read'],
                'channel'    => $row['channel'],
                'category'   => self::category($row, $users_id),
                'actor_name'   => $isSystem ? '' : self::formatActorName($row),
                'actor_avatar' => $isSystem ? '' : self::actorAvatarUrl($row),
                'is_system'    => $isSystem,
                // Epoch: browser and database need not share a timezone.
                'created_ts' => (int)($row['created_ts'] ?? 0),
                'can_update'   => $caps[$key]['can_update'],
                'can_take'     => $caps[$key]['can_take'],
                'can_followup' => $caps[$key]['can_followup'],
            ];
            if (!empty($filters['details'])) {
                $last = array_key_last($rows);
                $rows[$last]['detail'] = self::sourceDetail($row);
            }
        }
        return $rows;
    }

    private static function sourceDetail(array $row): string
    {
        $type = (string)($row['source_itemtype'] ?? '');
        $id = (int)($row['source_items_id'] ?? 0);
        if (!$id || !in_array($type, ['ITILFollowup', 'ITILSolution', 'TicketTask', 'ChangeTask', 'ProblemTask'], true)) {
            return (string)$row['message'];
        }
        $source = new $type();
        if (!$source->can($id, READ)) {
            return (string)$row['message'];
        }
        $detail = mb_substr(Text::toPlain((string)($source->fields['content'] ?? '')), 0, 120);
        return $detail === '' ? (string)$row['message'] : $detail;
    }

    private static function formatActorName(array $row): string
    {
        $full = trim(($row['actor_firstname'] ?? '') . ' ' . ($row['actor_realname'] ?? ''));
        if ($full !== '') {
            return $full;
        }
        return (string)($row['actor_login'] ?? '');
    }

    /** Thumbnail URL for the actor's GLPI profile picture, '' when they have none. */
    private static function actorAvatarUrl(array $row): string
    {
        $picture = (string)($row['actor_picture'] ?? '');
        if ($picture === '') {
            return '';
        }
        return (string)User::getThumbnailURLForPicture($picture);
    }

    public static function countUnread(int $users_id): int
    {
        return self::countVisible($users_id, '', '', true);
    }

    /** What the badge shows. Mirrors the JS-side groupKey(). */
    public static function countUnreadGroups(int $users_id): int
    {
        return self::unreadSummary($users_id)['unread_groups'];
    }

    public static function unreadSummary(int $users_id): array
    {
        $rows = array_merge(self::visibleRows($users_id, self::feedCriteria($users_id, true)), self::recentUnassigned($users_id));
        $groups = $byQueue = [];
        foreach ($rows as $row) {
            $key = $row['itemtype'] . ':' . $row['items_id'];
            $groups[$key] = true;
            if ($row['itemtype'] === 'Ticket') {
                $byQueue[self::category($row, $users_id)][$key] = true;
            }
        }
        return ['unread' => count($rows), 'unread_groups' => count($groups), 'unread_by_queue' => array_map('count', $byQueue)];
    }

    public static function countVisible(int $users_id, string $search = '', string $type = '', bool $unreadOnly = false, string $queue = ''): int
    {
        return count(self::visibleRows($users_id, self::listCriteria($users_id, $search, $type, $unreadOnly, $queue)))
            + count(self::recentUnassigned($users_id, $search, $type, $queue));
    }

    /**
     * ETag source. Unfiltered on purpose — it only has to move whenever
     * the feed could have, and the snooze count makes it move as timers
     * expire without any row being touched.
     */
    public static function stateSignature(int $users_id): string
    {
        global $DB;

        self::ensureNotificationsSchema();

        $rs = $DB->request([
            'SELECT' => [
                new QueryExpression('COUNT(*) AS `total`'),
                new QueryExpression('COALESCE(MAX(`date_mod`), 0) AS `latest`'),
                new QueryExpression('SUM(`is_read` = 0) AS `unread`'),
                new QueryExpression('SUM(`snoozed_until` IS NOT NULL AND `snoozed_until` > NOW()) AS `snoozed`'),
            ],
            'FROM'   => self::getTable(),
            'WHERE'  => ['users_id' => $users_id],
        ]);
        $row = $rs->current() ?: [];

        $parts = [
            $row['total']   ?? 0,
            $row['latest']  ?? 0,
            $row['unread']  ?? 0,
            $row['snoozed'] ?? 0,
            Note::signature($users_id),
            // Switching entity changes what is visible without touching a row.
            implode(',', (array)($_SESSION['glpiactiveentities'] ?? [])),
        ];

        return substr(md5(implode('|', $parts)), 0, 16);
    }

    public static function markRead(int $id, int $users_id, bool $onOpen = false): bool
    {
        if ($onOpen && !self::getPreferences($users_id)['read_on_open']) {
            return true;
        }
        if ($id < 0) {
            return self::saveUnassignedRead($users_id, -$id) > 0;
        }
        return self::setReadState($id, $users_id, 1);
    }

    private static function saveUnassignedRead(int $users_id, int $ticketId): int
    {
        global $DB;
        $rows = self::recentUnassigned($users_id, '', 'Ticket', 'new', [], $ticketId);
        if (!$rows) {
            return 0;
        }
        $row = $rows[0];
        unset($row['id'], $row['created_ts']);
        $row['is_read'] = 1;
        $row['delivery_key'] = hash('sha256', 'unassigned-read:' . $ticketId);
        $row['title'] = mb_substr($row['title'], 0, 255);
        self::bulkInsert([$row]);
        $stored = $DB->request(['SELECT' => ['id'], 'FROM' => self::getTable(),
            'WHERE' => ['users_id' => $users_id, 'delivery_key' => $row['delivery_key']]])->current();
        return (int)($stored['id'] ?? 0);
    }

    public static function markUnread(int $id, int $users_id): bool
    {
        return self::setReadState($id, $users_id, 0);
    }

    private static function setReadState(int $id, int $users_id, int $isRead): bool
    {
        global $DB;

        if ($id <= 0 || $users_id <= 0) {
            return false;
        }
        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id, 'users_id' => $users_id]])->current();
        if (!$row || !self::isRowVisible($users_id, $row)) {
            return false;
        }
        return (bool)$DB->update(
            self::getTable(),
            ['is_read' => $isRead, 'date_mod' => new QueryExpression('NOW()')],
            ['id' => $id, 'users_id' => $users_id]
        );
    }

    // Only undo matching unread rows.
    public static function markAllRead(int $users_id, string $search = '', string $type = '', array &$changed = [], string $queue = '', array $filters = []): bool
    {
        global $DB;

        $changed = [];
        if ($users_id <= 0) {
            return false;
        }
        self::ensureNotificationsSchema();
        $rows = self::visibleRows($users_id, self::listCriteria($users_id, $search, $type, true, $queue, $filters));
        foreach ($rows as $row) {
            $changed[] = (int)$row['id'];
        }
        if ($changed && !self::setManyRead($users_id, $changed, true)) {
            return false;
        }
        foreach (self::recentUnassigned($users_id, $search, $type, $queue, $filters) as $row) {
            $id = self::saveUnassignedRead($users_id, (int)$row['items_id']);
            if ($id > 0) {
                $changed[] = $id;
            }
        }
        return true;
    }

    public static function setManyRead(int $users_id, array $ids, bool $read): bool
    {
        global $DB;

        $ids = array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0);
        if ($users_id <= 0 || !$ids) {
            return false;
        }
        if (!$read) {
            $ids = array_column(self::visibleRows($users_id, ['users_id' => $users_id, 'id' => array_values($ids)]), 'id');
            if (!$ids) {
                return false;
            }
        }
        return (bool)$DB->update(
            self::getTable(),
            ['is_read' => (int)$read, 'date_mod' => new QueryExpression('NOW()')],
            ['users_id' => $users_id, 'id' => array_values($ids), 'is_read' => (int)!$read]
        );
    }

    /** Ownership is in the WHERE: nobody can snooze another user's row. */
    public static function snooze(int $id, int $users_id, int $minutes): bool
    {
        global $DB;

        if ($id === 0 || $users_id <= 0 || $minutes <= 0) {
            return false;
        }

        self::ensureNotificationsSchema();

        if ($id < 0) {
            $id = self::saveUnassignedRead($users_id, -$id);
        }
        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id, 'users_id' => $users_id]])->current();
        if (!$row || !self::isRowVisible($users_id, $row)) {
            return false;
        }
        return (bool)$DB->update(
            self::getTable(),
            [
                'snoozed_until' => new QueryExpression('NOW() + INTERVAL ' . (int)$minutes . ' MINUTE'),
                'is_read'       => 0,
                'date_mod'      => new QueryExpression('NOW()'),
            ],
            ['id' => $id, 'users_id' => $users_id]
        );
    }

    /** Every unread row for one item, used by the group-level actions. */
    public static function snoozeItem(int $users_id, string $itemtype, int $items_id, int $minutes): bool
    {
        global $DB;

        if ($users_id <= 0 || $itemtype === '' || $items_id <= 0 || $minutes <= 0) {
            return false;
        }

        self::ensureNotificationsSchema();

        $where = ['users_id' => $users_id, 'itemtype' => $itemtype, 'items_id' => $items_id, 'is_read' => 0];
        $ids = array_column(self::visibleRows($users_id, $where), 'id');
        if (!$ids) {
            return $itemtype === 'Ticket' && self::snooze(-$items_id, $users_id, $minutes);
        }
        return (bool)$DB->update(
            self::getTable(),
            [
                'snoozed_until' => new QueryExpression('NOW() + INTERVAL ' . (int)$minutes . ' MINUTE'),
                'date_mod'      => new QueryExpression('NOW()'),
            ],
            $where + ['id' => $ids]
        );
    }

    // Also covers direct links and search results.
    public static function markItemAsSeen($params): void
    {
        global $DB;

        if (!is_array($params) || !isset($params['item']) || !is_object($params['item'])) {
            return;
        }
        $item = $params['item'];
        $type = $item::getType();

        if (!in_array($type, ['Ticket', 'Change', 'Problem', 'ProjectTask'], true)) {
            return;
        }

        $id = (int)($item->fields['id'] ?? 0);
        if ($id <= 0) {
            return;
        }

        // Ticket-list reply markers clear on open regardless of the bell's
        // read-on-open preference.
        ReplyTracker::markSeenForItem($item);

        $users_id = (int)Session::getLoginUserID();
        if ($users_id <= 0 || !self::getPreferences($users_id)['read_on_open']) {
            return;
        }

        self::ensureNotificationsSchema();

        $DB->update(
            self::getTable(),
            ['is_read' => 1, 'date_mod' => new QueryExpression('NOW()')],
            [
                'users_id' => $users_id,
                'itemtype' => $type,
                'items_id' => $id,
                'is_read'  => 0,
            ]
        );
        if ($item instanceof Ticket && self::isUnassignedTicket($item)) {
            self::saveUnassignedRead($users_id, $id);
        }
    }

    // item_purge: the item is gone for good, so are its bells.
    public static function cleanForItem($item): void
    {
        global $DB;
        if (!is_object($item) || !isset($item->fields['id'])) {
            return;
        }
        $type = $item::getType();
        $id = (int)$item->fields['id'];
        $DB->delete(self::getTable(), ['OR' => [
            ['itemtype' => $type, 'items_id' => $id],
            ['source_itemtype' => $type, 'source_items_id' => $id],
        ]]);
        Outbox::discard($type, $id);
        if ($type === 'Ticket') {
            ReplyTracker::cleanupForTicket($id);
        }

        foreach (self::itilLinkMap() as $parentType => $map) {
            if (!in_array($item::getTable(), [$map['users'], $map['groups']], true)) {
                continue;
            }
            $parentId = (int)($item->fields[$map['fk']] ?? 0);
            $parent = new $parentType();
            if ($parentId <= 0 || !$parent->getFromDB($parentId)) {
                return;
            }
            $removed = !empty($item->fields['users_id']) ? [(int)$item->fields['users_id']]
                : self::membersOfGroups([(int)($item->fields['groups_id'] ?? 0)]);
            $removed = array_diff($removed, array_keys(self::collectActorsForItil($parent)));
            if ($removed) {
                $DB->delete(self::getTable(), [
                    'itemtype' => $parentType, 'items_id' => $parentId, 'users_id' => array_values($removed),
                    'channel' => [self::CHANNEL_DIRECT, self::CHANNEL_GROUP],
                ]);
            }
            return;
        }
    }

    public static function cleanForUser($item): void
    {
        global $DB;
        $id = (int)$item->fields['id'];
        foreach ([self::getTable(), 'glpi_plugin_advancednotifier_preferences', Note::getTable()] as $table) {
            if ($DB->tableExists($table)) {
                $DB->delete($table, ['users_id' => $id]);
            }
        }
        $DB->update(self::getTable(), ['actor_users_id' => 0], ['actor_users_id' => $id]);
        Outbox::discardPendingFor('actor_users_id', $id);
        ReplyTracker::cleanupForUser($id);
    }

    public static function cleanForGroup(CommonDBTM $group): void
    {
        Outbox::discardPendingFor('groups_id', (int)$group->fields['id']);
    }

    /**
     * item_delete: a binned item can be restored, so mark read rather than
     * delete. The badge stops nagging, the history survives.
     */
    public static function silenceForItem($item): void
    {
        global $DB;
        if (!is_object($item) || !isset($item->fields['id'])) {
            return;
        }

        self::ensureNotificationsSchema();
        Outbox::discard($item::getType(), (int)$item->fields['id']);

        $DB->update(
            self::getTable(),
            ['is_read' => 1, 'date_mod' => new QueryExpression('NOW()')],
            [
                'itemtype' => $item::getType(),
                'items_id' => (int)$item->fields['id'],
                'is_read'  => 0,
            ]
        );
    }

    // ------------------------------------------------------------------ cron

    public static function cronInfo($name): array
    {
        switch ($name) {
            case 'NotifierCleanup':
                return ['description' => __('Purge old in-app notifications', 'advancednotifier')];
            case 'NotifierDeadline':
                return ['description' => __('Notify assignees about approaching resolution deadlines', 'advancednotifier')];
        }
        return [];
    }

    /** Unread rows get three times the configured age before they go too. */
    public static function cronNotifierCleanup(CronTask $task): int
    {
        global $DB;

        self::ensureNotificationsSchema();

        $table = self::getTable();
        $deleted = Outbox::cleanup();
        foreach ([0 => Config::get('retention_unread_days'), 1 => Config::get('retention_days')] as $read => $days) {
            if ($days && $DB->doQuery("DELETE FROM `{$table}` WHERE `is_read` = {$read} AND `date_creation` < NOW() - INTERVAL {$days} DAY LIMIT 2000")) {
                $deleted += $DB->affectedRows();
            }
        }
        if ($DB->doQuery("DELETE FROM `{$table}` WHERE EXISTS (SELECT 1 FROM `glpi_users` WHERE `id` = `{$table}`.`users_id` AND (`is_active` = 0 OR `is_deleted` = 1)) LIMIT 2000")) {
            $deleted += $DB->affectedRows();
        }

        $deleted += Note::purgeDone();

        if ($deleted > 0) {
            $task->addVolume($deleted);
            return 1;
        }
        return 0;
    }

    /** Once approaching, once breached, per assignee per item. */
    public static function cronNotifierDeadline(CronTask $task): int
    {
        if (!Config::get('deadline_enabled') || !Config::isEventEnabled(self::EVENT_DEADLINE)) {
            return 0;
        }

        self::ensureNotificationsSchema();

        $lead     = max(1, Config::get('deadline_lead_minutes'));
        $produced = 0;

        foreach (['Ticket', 'Change', 'Problem'] as $itemtype) {
            $produced += self::scanDeadlines($itemtype, $lead);
        }

        if ($produced > 0) {
            $task->addVolume($produced);
            return 1;
        }
        return 0;
    }

    private static function scanDeadlines(string $itemtype, int $leadMinutes): int
    {
        global $DB;

        $table   = $itemtype::getTable();
        $linkMap = self::itilLinkMap();
        if (!isset($linkMap[$itemtype])) {
            return 0;
        }

        // Pending pauses the SLA (the resolution deadline is deferred), so
        // waiting items must not fire deadline notifications.
        $excluded = array_merge(
            $itemtype::getSolvedStatusArray(),
            $itemtype::getClosedStatusArray(),
            [$itemtype::WAITING]
        );

        // Each negation is its own nested group: two 'NOT' keys in one
        // flat array would silently collapse into the last one.
        $rs = $DB->request([
            'SELECT' => ['id', 'name', 'entities_id', 'time_to_resolve'],
            'FROM'   => $table,
            'WHERE'  => [
                'is_deleted' => 0,
                ['NOT' => ['status' => $excluded]],
                ['NOT' => ['time_to_resolve' => null]],
                new QueryExpression(
                    '`time_to_resolve` <= NOW() + INTERVAL ' . (int)$leadMinutes . ' MINUTE'
                ),
            ],
            'ORDER'  => ['time_to_resolve ASC'],
            'LIMIT'  => self::DEADLINE_SCAN_LIMIT,
        ]);

        $items = [];
        foreach ($rs as $row) {
            $items[(int)$row['id']] = $row;
        }
        if (empty($items)) {
            return 0;
        }

        if (count($items) === self::DEADLINE_SCAN_LIMIT) {
            Toolbox::logInFile(
                'notifier',
                sprintf(
                    "Deadline scan for %s hit the %d item cap; remaining items are handled next run.\n",
                    $itemtype,
                    self::DEADLINE_SCAN_LIMIT
                )
            );
        }

        $itemIds   = array_keys($items);
        $assignees = self::collectAssigneesBulk($itemtype, $itemIds);
        $existing  = self::existingDeadlineRows($itemtype, $itemIds);

        $now      = time();
        $produced = 0;

        foreach ($items as $id => $row) {
            if (empty($assignees[$id])) {
                continue;
            }

            $due = strtotime((string)$row['time_to_resolve']);
            if ($due === false) {
                continue;
            }

            $breached = $due <= $now;
            // A row only counts inside the current window, so moving
            // time_to_resolve re-arms both phases.
            $since   = $breached ? $due : $due - ($leadMinutes * 60);
            $message = $breached
                ? __('Resolution deadline passed', 'advancednotifier')
                : __('Resolution deadline approaching', 'advancednotifier');

            $targets = [];
            foreach ($assignees[$id] as $uid => $channel) {
                $seenAt = $existing[$id][$uid] ?? null;
                if ($seenAt !== null && $seenAt >= $since) {
                    continue;
                }
                $targets[$uid] = $channel;
            }

            if (empty($targets)) {
                continue;
            }

            $title = sprintf(
                '[%s #%d] %s',
                $itemtype,
                $id,
                Toolbox::substr((string)($row['name'] ?? ('#' . $id)), 0, 180)
            );

            self::dispatch($targets, [
                'itemtype'    => $itemtype,
                'items_id'    => $id,
                'entities_id' => (int)$row['entities_id'],
                'event'       => self::EVENT_DEADLINE,
                'title'       => $title,
                'message'     => $message,
                'url'         => $itemtype::getFormURLWithID($id, false),
                // Cron-generated event: never attribute it to whichever
                // account happened to own the cron session.
                'actor_users_id' => 0,
                'delivery_key' => hash('sha256', implode(':', ['deadline', $itemtype, $id, $due, (int)$breached])),
            ]);

            $produced += count($targets);
        }

        return $produced;
    }

    /**
     * @param  int[] $itemIds
     * @return array<int, array<int, string>> [items_id => [users_id => channel]]
     */
    private static function collectAssigneesBulk(string $itemtype, array $itemIds): array
    {
        global $DB;

        $map = self::itilLinkMap()[$itemtype] ?? null;
        if ($map === null || empty($itemIds)) {
            return [];
        }
        $fk = $map['fk'];

        $result = [];

        $rs = $DB->request([
            'SELECT' => [$fk, 'users_id'],
            'FROM'   => $map['users'],
            'WHERE'  => [$fk => $itemIds, 'type' => 2],
        ]);
        foreach ($rs as $row) {
            $uid = (int)$row['users_id'];
            if ($uid > 0) {
                $result[(int)$row[$fk]][$uid] = 'direct';
            }
        }

        $groupsByItem = [];
        $allGroups    = [];
        $rs = $DB->request([
            'SELECT' => [$fk, 'groups_id'],
            'FROM'   => $map['groups'],
            'WHERE'  => [$fk => $itemIds, 'type' => 2],
        ]);
        foreach ($rs as $row) {
            $gid = (int)$row['groups_id'];
            if ($gid > 0) {
                $groupsByItem[(int)$row[$fk]][$gid] = $gid;
                $allGroups[$gid] = $gid;
            }
        }

        if (!empty($allGroups)) {
            $membersByGroup = $expandedGroups = [];
            $allMemberGroups = [];
            foreach ($allGroups as $gid) {
                $expandedGroups[$gid] = self::expandGroups([$gid]);
                $allMemberGroups = array_merge($allMemberGroups, $expandedGroups[$gid]);
            }
            $rs = $DB->request([
                'SELECT' => ['groups_id', 'users_id'],
                'FROM'   => 'glpi_groups_users',
                'WHERE'  => ['groups_id' => array_values(array_unique($allMemberGroups))],
            ]);
            foreach ($rs as $row) {
                $uid = (int)$row['users_id'];
                if ($uid > 0) {
                    $membersByGroup[(int)$row['groups_id']][] = $uid;
                }
            }

            foreach ($groupsByItem as $itemId => $groups) {
                foreach ($groups as $gid) {
                    foreach ($expandedGroups[$gid] as $memberGroup) {
                        foreach ($membersByGroup[$memberGroup] ?? [] as $uid) {
                            if (!isset($result[$itemId][$uid])) {
                                $result[$itemId][$uid] = self::CHANNEL_GROUP;
                            }
                        }
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Newest deadline row per (item, user) as an epoch, so the caller can
     * tell which phase was already announced.
     *
     * @param  int[] $itemIds
     * @return array<int, array<int, int>>
     */
    private static function existingDeadlineRows(string $itemtype, array $itemIds): array
    {
        global $DB;

        if (empty($itemIds)) {
            return [];
        }

        $rs = $DB->request([
            'SELECT' => [
                'items_id',
                'users_id',
                new QueryExpression('MAX(UNIX_TIMESTAMP(`date_creation`)) AS `seen_at`'),
            ],
            'FROM'    => self::getTable(),
            'WHERE'   => [
                'itemtype' => $itemtype,
                'items_id' => $itemIds,
                'event'    => self::EVENT_DEADLINE,
            ],
            'GROUPBY' => ['items_id', 'users_id'],
        ]);

        $seen = [];
        foreach ($rs as $row) {
            $seen[(int)$row['items_id']][(int)$row['users_id']] = (int)$row['seen_at'];
        }
        return $seen;
    }
}
