<?php

// POST saves; GET reads the currently authenticated user's preferences.

use GlpiPlugin\Advancednotifier\Endpoint;
use GlpiPlugin\Advancednotifier\Notification;

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}

Endpoint::begin();

$users_id = Endpoint::currentUser();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Endpoint::requireToken();

    $input = $_POST;
    if (!Session::haveRight('ticket', Ticket::STEAL)) {
        unset($input['notify_others']);
    }
    if (!Notification::savePreferences($users_id, $input)) {
        Endpoint::fail('save_failed', 500);
    }

    Endpoint::json([
        'success'     => true,
        'preferences' => Notification::getPreferences($users_id),
    ]);
    return;
}

Endpoint::json([
    'preferences' => Notification::getPreferences($users_id),
]);
