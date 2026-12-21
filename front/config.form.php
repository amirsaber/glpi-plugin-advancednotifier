<?php

// Notifier — instance-wide settings. Reachable from Setup > Plugins.

use GlpiPlugin\Advancednotifier\Config as NotifierConfig;
use GlpiPlugin\Advancednotifier\EntityDefaults;

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}

Session::checkRight('config', UPDATE);

if (isset($_POST['update'])) {
    // GLPI validates and consumes the form token before this controller runs.
    NotifierConfig::save($_POST);
    EntityDefaults::save(is_array($_POST['profile_default'] ?? null) ? $_POST['profile_default'] : []);
    Session::addMessageAfterRedirect(__('Settings saved', 'advancednotifier'), false, INFO);

    if (!empty($_POST['apply_entity_defaults'])) {
        $count = EntityDefaults::applyToExistingUsers();
        Session::addMessageAfterRedirect(
            sprintf(__('Entity watch defaults applied to %d users', 'advancednotifier'), $count),
            false,
            INFO
        );
    }
    Html::back();
}

Html::header(
    __('Advanced Notifier - In-app notifications', 'advancednotifier'),
    $_SERVER['PHP_SELF'],
    'config',
    'plugins'
);

NotifierConfig::showForm();
\GlpiPlugin\Advancednotifier\Outbox::showStatus();

Html::footer();
