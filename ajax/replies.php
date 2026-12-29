<?php

// Which tickets in the visible list have an unseen reply from the other
// party for the session user. Read-only: the ticket list calls it after
// every table refresh.

use GlpiPlugin\Advancednotifier\Endpoint;
use GlpiPlugin\Advancednotifier\ReplyTracker;

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}

Endpoint::begin();

$users_id = Endpoint::currentUser();

$tickets = [];
foreach (explode(',', Endpoint::stringParam('tickets', 2000)) as $part) {
    $id = (int)trim($part);
    if ($id > 0) {
        $tickets[$id] = $id;
    }
}

Endpoint::json([
    'tickets' => ReplyTracker::getUnreadTicketIds($users_id, array_values($tickets)),
]);
