<?php

use GlpiPlugin\Advancednotifier\Endpoint;
use GlpiPlugin\Advancednotifier\Notification;
use GlpiPlugin\Advancednotifier\QuickAction;
use GlpiPlugin\Advancednotifier\Text;
use GlpiPlugin\Advancednotifier\Config as NotifierConfig;

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}
Session::checkLoginUser();
$helpdesk = Session::getCurrentInterface() === 'helpdesk';
if ($helpdesk && !NotifierConfig::get('helpdesk_enabled')) {
    Html::displayRightError();
}

$user = (int)Session::getLoginUserID();
$prefs = Notification::getPreferences($user);
$queues = ['' => __('All', 'advancednotifier')] + Notification::queueLabels();
foreach ([
    'other' => !Session::haveRight('ticket', Ticket::STEAL),
    'resolved' => !$prefs['show_resolved'] || ($prefs['combine_ended'] && $prefs['show_closed']),
    'closed' => !$prefs['show_closed'] || ($prefs['combine_ended'] && $prefs['show_resolved']),
    'ended' => !$prefs['combine_ended'] || !$prefs['show_resolved'] || !$prefs['show_closed'],
] as $key => $hide) {
    if ($hide) {
        unset($queues[$key]);
    }
}
$queue = Endpoint::stringParam('queue', 20);
$queue = isset($queues[$queue]) ? $queue : '';
$search = Endpoint::stringParam('q');
$statuses = [0 => __('All statuses', 'advancednotifier')] + Ticket::getAllStatusArray();
$status = Endpoint::intParam('status');
$status = isset($statuses[$status]) ? $status : 0;
$read = Endpoint::intParam('read') === 1;
$dates = [];
foreach (['from', 'to'] as $key) {
    $value = Endpoint::stringParam($key, 10);
    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dates[$key] = $parsed && $parsed->format('Y-m-d') === $value ? $value : '';
}
$filters = ['status' => $status, 'from' => $dates['from'],
    'until' => $dates['to'] === '' ? '' : (new \DateTimeImmutable($dates['to']))->modify('+1 day')->format('Y-m-d'),
    'details' => true];
$page = max(1, Endpoint::intParam('page', 1));
$url = Plugin::getWebDir('advancednotifier') . '/front/notifications.php';
$query = ['queue' => $queue, 'q' => Text::unsanitize($search),
    'status' => $status, 'read' => (int)$read] + $dates;
$pageUrl = static fn(int $number): string => $url . '?' . http_build_query($query + ['page' => $number]);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';
    $changed = [];
    $ok = match ($action) {
        'read' => Notification::markAllRead($user, $search, '', $changed, $queue, $filters),
        'assume' => QuickAction::assumeTicket(max(0, (int)($_POST['ticket'] ?? 0))),
        default => false,
    };
    Session::addMessageAfterRedirect($ok ? __('Done', 'advancednotifier') : __('The action could not be completed', 'advancednotifier'), false, $ok ? INFO : ERROR);
    Html::redirect($pageUrl($page));
}

$title = __('Notifications', 'advancednotifier');
if ($helpdesk) {
    Html::helpHeader($title, $url);
} else {
    Html::header($title, $url, 'central', 'central');
}
$esc = static fn($value): string => htmlescape((string)$value);
$select = static function (string $name, array $options, $selected) use ($esc): void {
    echo '<select class="form-select" name="' . $esc($name) . '">';
    foreach ($options as $value => $label) {
        echo '<option value="' . $esc($value) . '"' . ((string)$selected === (string)$value ? ' selected' : '') . '>' . $esc($label) . '</option>';
    }
    echo '</select>';
};
$entityHtml = static function (int $entityId) use ($esc): string {
    $full = html_entity_decode(
        (string)Dropdown::getDropdownName('glpi_entities', $entityId),
        ENT_QUOTES | ENT_HTML5,
        'UTF-8'
    );
    $full = trim(str_replace("\u{00A0}", ' ', $full));
    if ($full === '') {
        return '';
    }
    $short = $full;
    if (mb_strlen($full) > 36) {
        $tail = [];
        foreach (array_reverse(explode(' > ', $full)) as $part) {
            $candidate = implode(' > ', array_merge([$part], $tail));
            if ($tail && mb_strlen($candidate) > 36) {
                break;
            }
            array_unshift($tail, $part);
        }
        $short = '... > ' . implode(' > ', $tail);
    }
    return '<span class="notifier-entity-path text-nowrap" title="' . $esc($full) . '">'
        . '<i class="fas fa-layer-group text-muted me-1" aria-hidden="true"></i>'
        . $esc($short) . '</span>';
};

echo '<div class="card"><div class="card-body"><h1>' . $esc($title) . '</h1>';
echo '<nav class="nav nav-pills mb-3" aria-label="' . $esc($title) . '">';
foreach ($queues as $key => $label) {
    $tabUrl = $url . '?' . http_build_query(['queue' => $key] + $query);
    echo '<a class="nav-link' . ($queue === $key ? ' active" aria-current="page' : '') . '" href="' . $esc($tabUrl) . '">' . $esc($label) . '</a>';
}
echo '</nav><form method="get" class="d-flex flex-wrap gap-2 align-items-end mb-3" action="' . $esc($url) . '">';
echo '<input type="hidden" name="queue" value="' . $esc($queue) . '">';
echo '<label>' . $esc(__('Search', 'advancednotifier')) . '<input class="form-control" type="search" name="q" maxlength="120" value="' . $esc($query['q']) . '"></label>';
echo '<label>' . $esc(__('Current ticket status', 'advancednotifier'));
$select('status', $statuses, $status);
echo '</label>';
foreach (['from' => __('From', 'advancednotifier'), 'to' => __('To', 'advancednotifier')] as $key => $label) {
    echo '<label>' . $esc($label) . '<input class="form-control" type="date" name="' . $key . '" value="' . $esc($dates[$key]) . '"></label>';
}
echo '<label class="form-check"><input class="form-check-input" type="checkbox" name="read" value="1"'
    . ($read ? ' checked' : '') . '> ' . $esc(__('Show read', 'advancednotifier')) . '</label>';
echo '<button class="btn btn-primary">' . $esc(__('Filter', 'advancednotifier')) . '</button></form>';
if (!$read) {
    echo '<div class="alert alert-info notifier-unread-notice" role="status">'
        . '<i class="fas fa-info-circle me-2" aria-hidden="true"></i>'
        . $esc(__('Showing unread notifications only. Turn on "Show read" to include read notifications.', 'advancednotifier'))
        . '</div>';
}
echo '<form method="post" action="' . $esc($pageUrl($page)) . '"><button class="btn btn-outline-secondary mb-3" name="action" value="read">'
    . $esc(__('Mark all as read', 'advancednotifier')) . '</button>';
Html::closeForm();

$rows = Notification::getForUser($user, 1000, 0, $search, '', !$read, $queue, $filters);
$groups = [];
foreach ($rows as $row) {
    $key = $prefs['message_style'] === 2 ? $row['id'] : $row['itemtype'] . ':' . $row['items_id'];
    $groups[$key][] = $row;
}
$pages = max(1, (int)ceil(count($groups) / 25));
$page = min($pages, $page);
echo '<div id="notifier-notifications-results"><div class="table-responsive"><table class="table table-vcenter"><thead><tr>';
foreach (['Item', 'ID', 'Date / Time', 'Status', 'Priority', 'Entity', 'Requester', 'Type', 'User', 'Event', 'Detail', 'Actions'] as $column) {
    echo '<th scope="col">' . $esc(__($column, 'advancednotifier')) . '</th>';
}
echo '</tr></thead><tbody>';
foreach (array_slice($groups, ($page - 1) * 25, 25) as $events) {
    if ($prefs['message_style'] === 1) {
        $priority = ['solution_refused' => 0, 'validation' => 1, 'assigned' => 2, 'created' => 3, 'solution' => 4];
        usort($events, static fn(array $a, array $b): int => ($priority[$a['event']] ?? 5) <=> ($priority[$b['event']] ?? 5));
    }
    $row = $events[0];
    $item = Notification::visibleItem($row['itemtype'], $row['items_id']);
    if (!$item) {
        continue;
    }
    $name = (string)($item->fields['name'] ?? $row['title']);
    $entity = $entityHtml((int)($item->fields['entities_id'] ?? 0));
    $requesters = $item instanceof CommonITILObject ? $item->getUsers(CommonITILActor::REQUESTER) : [];
    $requesterNames = [];
    foreach ($requesters as $requester) {
        if (!empty($requester['users_id'])) {
            $requesterNames[] = getUserName((int)$requester['users_id']);
        }
    }
    $detail = $row['detail'];
    if ($prefs['message_style'] === 0 && count($events) > 1) {
        $detail = implode(' · ', array_unique(array_column($events, 'detail')));
    }
    echo '<tr><td><a href="' . $esc($item::getFormURLWithID($row['items_id'], false)) . '">' . $esc($name) . '</a></td>';
    foreach ([$row['items_id'], Html::convDateTime(date('Y-m-d H:i:s', $row['created_ts'])),
        $item instanceof CommonITILObject ? $item::getStatus((int)$item->fields['status']) : '',
        $item instanceof CommonITILObject ? $item::getPriorityName((int)$item->fields['priority']) : ''] as $cell) {
        echo '<td>' . $esc($cell) . '</td>';
    }
    echo '<td>' . $entity . '</td>';
    $actorName = $row['event'] === Notification::EVENT_DEADLINE
        ? __('System', 'advancednotifier')
        : (string)$row['actor_name'];
    foreach ([implode(', ', $requesterNames), $item::getTypeName(1), $actorName,
        Notification::getEventLabel($row['event']), $detail] as $cell) {
        echo '<td>' . $esc($cell) . '</td>';
    }
    echo '<td>';
    if ($queue === 'new' && $item instanceof Ticket && $item->canAssignToMe() && NotifierConfig::get('quick_actions_enabled')) {
        echo '<form method="post" action="' . $esc($pageUrl($page)) . '">'
            . '<input type="hidden" name="ticket" value="' . $row['items_id'] . '">'
            . '<button class="btn btn-sm btn-outline-primary" name="action" value="assume">' . $esc(__('Assume', 'advancednotifier')) . '</button>';
        Html::closeForm();
    }
    echo '</td></tr>';
}
if (!$groups) {
    echo '<tr><td colspan="12">' . $esc(__('No matching notifications', 'advancednotifier')) . '</td></tr>';
}
echo '</tbody></table></div><div class="d-flex gap-3 align-items-center">';
if ($page > 1) {
    echo '<a href="' . $esc($pageUrl($page - 1)) . '">' . $esc(__('Previous', 'advancednotifier')) . '</a>';
}
echo '<span>' . $page . ' / ' . $pages . '</span>';
if ($page < $pages) {
    echo '<a href="' . $esc($pageUrl($page + 1)) . '">' . $esc(__('Next', 'advancednotifier')) . '</a>';
}
echo '</div></div></div></div>';
echo Html::scriptBlock(<<<'JS'
    window.setInterval(async function () {
        if (document.hidden || document.activeElement?.closest('form')) return;
        const current = document.getElementById('notifier-notifications-results');
        try {
            const response = await fetch(window.location.href, { cache: 'no-store' });
            if (!response.ok || response.redirected) return;
            const next = new DOMParser().parseFromString(await response.text(), 'text/html')
                .getElementById(current.id);
            if (next && !current.contains(document.activeElement)) current.replaceWith(next);
        } catch (error) {
            // Keep the current results on an interrupted refresh.
        }
    }, 30000);
JS);
if ($helpdesk) {
    Html::helpFooter();
} else {
    Html::footer();
}
