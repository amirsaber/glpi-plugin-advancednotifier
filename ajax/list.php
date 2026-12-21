<?php

// The feed for the session user. Answers 304 when nothing that could
// affect the response has changed — the common case when polling.

use GlpiPlugin\Advancednotifier\Config as NotifierConfig;
use GlpiPlugin\Advancednotifier\Endpoint;
use GlpiPlugin\Advancednotifier\Note;
use GlpiPlugin\Advancednotifier\Notification;

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}

Endpoint::begin();

$users_id = Endpoint::currentUser();

$limit  = Endpoint::intParam('limit', NotifierConfig::get('list_limit'));
$limit  = max(1, min(100, $limit));
$offset = max(0, min(5000, Endpoint::intParam('offset', 0)));
$search = Endpoint::stringParam('q');

$type = Endpoint::stringParam('type');
$unreadOnly = Endpoint::intParam('unread') === 1;
$queue = Endpoint::stringParam('queue', 20);

$items = Notification::getForUser($users_id, $limit, $offset, $search, $type, $unreadOnly, $queue);

$payload = Notification::unreadSummary($users_id) + [
    'total'         => Notification::countVisible($users_id, $search, $type, $unreadOnly, $queue),
    'offset'        => $offset,
    'limit'         => $limit,
    'items'         => $items,
    // Keep alerts independent of the current search and filter.
    'arrivals'      => $offset === 0 && ($search !== '' || $type !== '' || $queue !== '')
        ? Notification::getForUser($users_id, 25, 0, '', '', true)
        : null,
    // Small and personal, so they ride along with the feed rather than
    // costing a second poll.
    'notes'         => Note::getForUser($users_id),
    'notes_due'     => Note::countDue($users_id),
];
// Hash the authorized view, not raw rows: assignment, privacy and rights
// changes must invalidate an already-rendered feed.
$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
$etag = '"' . hash('sha256', $json) . '"';
header('ETag: ' . $etag);
if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}
echo $json;
