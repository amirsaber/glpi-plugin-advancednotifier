<?php

// One round trip on page load, so the bell renders in-language on the
// first paint.

use GlpiPlugin\Advancednotifier\Config as NotifierConfig;
use GlpiPlugin\Advancednotifier\Endpoint;
use GlpiPlugin\Advancednotifier\Notification;
use GlpiPlugin\Advancednotifier\QuickAction;

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}

Endpoint::begin();

$users_id = Endpoint::currentUser();
$prefs    = Notification::getPreferences($users_id);

$statuses = [];
foreach (['Ticket', 'Change', 'Problem'] as $itemtype) {
    foreach (QuickAction::allowedStatuses($itemtype) as $id => $label) {
        $statuses[$itemtype][] = ['id' => $id, 'label' => $label];
    }
}

Endpoint::json([
    'token' => Endpoint::token(),
    'glpi_csrf' => Session::getNewCSRFToken(),

    'config' => [
        'poll_interval'         => NotifierConfig::get('poll_interval'),
        'list_limit'            => NotifierConfig::get('list_limit'),
        'quick_actions_enabled' => (bool)NotifierConfig::get('quick_actions_enabled'),
        'snooze_enabled'        => (bool)NotifierConfig::get('snooze_enabled'),
        'entity_watch_enabled'  => (bool)NotifierConfig::get('entity_watch_enabled'),
        'bell_color'            => NotifierConfig::bellColor(),
        'statuses'              => $statuses,
        'can_view_others'       => Session::haveRight('ticket', Ticket::STEAL),
        'queues'               => Notification::queueLabels(),
    ],

    'preferences' => $prefs,

    'events' => array_map(
        static fn(string $slug): array => [
            'slug'  => $slug,
            'label' => Notification::getEventLabel($slug),
        ],
        Notification::getEventSlugs()
    ),

    'i18n' => [
        'today'                => __('Today', 'advancednotifier'),
        'yesterday'            => __('Yesterday', 'advancednotifier'),
        'earlier'              => __('Earlier', 'advancednotifier'),
        'undo'                 => __('Undo', 'advancednotifier'),
        'marked'               => __('Marked as read', 'advancednotifier'),
        'mentions'             => __('Mentions', 'advancednotifier'),
        'allTypes'             => __('All types', 'advancednotifier'),
        'readOnOpen'           => __('Mark as read on open', 'advancednotifier'),
        'readOnOpenHint'       => __('Turn this off to keep notifications unread when you open an item.', 'advancednotifier'),
        'density'              => __('Display density', 'advancednotifier'),
        'compact'              => __('Compact', 'advancednotifier'),
        'comfortable'          => __('Comfortable', 'advancednotifier'),
        'more'                 => __('More actions', 'advancednotifier'),
        'customTime'           => __('Choose a time within 7 days', 'advancednotifier'),
        'matching'             => __('Mark all matches as read', 'advancednotifier'),
        'filterEmpty'          => __('No matching notifications', 'advancednotifier'),
        'filterHint'           => __('Change the filter or search term.', 'advancednotifier'),
        'densityHint'          => __('Choose the spacing between notifications on this device.', 'advancednotifier'),
        'notifications'        => __('Notifications', 'advancednotifier'),
        'markAllRead'          => __('Mark all as read', 'advancednotifier'),
        'markAsRead'           => __('Mark as read', 'advancednotifier'),
        'markAsUnread'         => __('Mark as unread', 'advancednotifier'),
        'noNotifications'      => __('No notifications', 'advancednotifier'),
        'noNotificationsHint'  => __("You're all caught up.", 'advancednotifier'),
        'noResults'            => __('Nothing matches your search', 'advancednotifier'),
        'noResultsHint'        => __('Try a different word, or clear the search box.', 'advancednotifier'),
        'minimize'             => __('Minimize', 'advancednotifier'),
        'dragHint'             => __('Drag to move', 'advancednotifier'),
        'expand'               => __('Expand notifications', 'advancednotifier'),
        'tabAll'               => __('All', 'advancednotifier'),
        'tabUnread'            => __('Unread', 'advancednotifier'),
        'tabNew'               => __('New', 'advancednotifier'),
        'tabMine'              => __('Mine', 'advancednotifier'),
        'tabTeam'              => __('Team', 'advancednotifier'),
        'tabOther'             => __('Others', 'advancednotifier'),
        'tabResolved'          => __('Resolved', 'advancednotifier'),
        'tabClosed'            => __('Closed', 'advancednotifier'),
        'settings'             => __('Settings', 'advancednotifier'),
        'preferencesTitle'     => __('Notification preferences', 'advancednotifier'),
        'preferencesIntro'     => __('Choose which updates you want to receive. Direct updates are about items assigned to you; group updates are about items assigned to one of your groups.', 'advancednotifier'),
        'colDirect'            => __('Assigned to me', 'advancednotifier'),
        'colGroup'             => __('Assigned to my group', 'advancednotifier'),
        'colEntity'            => __('New in my entities', 'advancednotifier'),
        'entityHint'           => __('Entity updates are new items created in an entity you have technician rights in, even before anyone is assigned.', 'advancednotifier'),
        'typeTicket'           => __('Tickets', 'advancednotifier'),
        'typeChange'           => __('Changes', 'advancednotifier'),
        'typeProblem'          => __('Problems', 'advancednotifier'),
        'typeProjectTask'      => __('Project tasks', 'advancednotifier'),
        'save'                 => __('Save', 'advancednotifier'),
        'cancel'               => __('Cancel', 'advancednotifier'),
        'saved'                => __('Preferences saved', 'advancednotifier'),
        'close'                => __('Close', 'advancednotifier'),
        'groupedUpdates'       => __('{n} updates', 'advancednotifier'),
        'expandGroup'          => __('Show all updates', 'advancednotifier'),
        'collapseGroup'        => __('Hide updates', 'advancednotifier'),

        'search'               => __('Search', 'advancednotifier'),
        'searchPlaceholder'    => __('Search notifications', 'advancednotifier'),
        'clearSearch'          => __('Clear search', 'advancednotifier'),
        'loadMore'             => __('Load more', 'advancednotifier'),
        'loading'              => __('Loading', 'advancednotifier'),
        'refresh'              => __('Refresh', 'advancednotifier'),
        'offline'              => __('Reconnecting', 'advancednotifier'),

        'snooze'               => __('Snooze', 'advancednotifier'),
        'snooze1h'             => __('For 1 hour', 'advancednotifier'),
        'snooze3h'             => __('For 3 hours', 'advancednotifier'),
        'snoozeTomorrow'       => __('Until tomorrow morning', 'advancednotifier'),
        'snoozed'              => __('Snoozed', 'advancednotifier'),

        'quickActions'         => __('Quick actions', 'advancednotifier'),
        'actionTake'           => __('Assign to me', 'advancednotifier'),
        'actionStatus'         => __('Change status', 'advancednotifier'),
        'actionFollowup'       => __('Reply', 'advancednotifier'),
        'followupPlaceholder'  => __('Write a short reply…', 'advancednotifier'),
        'send'                 => __('Send', 'advancednotifier'),
        'actionDone'           => __('Done', 'advancednotifier'),
        'actionFailed'         => __('That did not work', 'advancednotifier'),
        'actionForbidden'      => __('You are not allowed to do that', 'advancednotifier'),

        'sectionTypes'         => __('Which items', 'advancednotifier'),
        'sectionEvents'        => __('Which events', 'advancednotifier'),
        'sectionDelivery'      => __('How to be alerted', 'advancednotifier'),
        'eventsIntro'          => __('Turn off the event types you never want to see in the bell.', 'advancednotifier'),
        'desktopEnabled'       => __('Desktop notifications', 'advancednotifier'),
        'desktopHint'          => __('Show a system notification when something new arrives. Your browser will ask for permission.', 'advancednotifier'),
        'soundEnabled'         => __('Play a sound', 'advancednotifier'),
        'soundHint'            => __('A short chime when a new notification arrives.', 'advancednotifier'),
        'permissionDenied'     => __('Your browser blocked notifications for this site.', 'advancednotifier'),

        'newNotification'      => __('New notification', 'advancednotifier'),
        'andOthers'            => __('{name} and {n} others', 'advancednotifier'),

        'tabNotes'             => __('Reminders', 'advancednotifier'),
        'notePlaceholder'      => __('What still needs doing?', 'advancednotifier'),
        'noteNew'              => __('New task', 'advancednotifier'),
        'noteWhen'             => __('Remind me at', 'advancednotifier'),
        'noteIn1h'             => __('In 1 hour', 'advancednotifier'),
        'noteTomorrow'         => __('Tomorrow 9:00', 'advancednotifier'),
        'noteAdd'              => __('Add', 'advancednotifier'),
        'noteEmpty'            => __('Nothing on your list', 'advancednotifier'),
        'noteEmptyHint'        => __('Jot something down and it will find you here.', 'advancednotifier'),
        'noteDone'             => __('Mark as done', 'advancednotifier'),
        'noteUndo'             => __('Not done yet', 'advancednotifier'),
        'noteDelete'           => __('Delete', 'advancednotifier'),
        'noteOverdue'          => __('Due', 'advancednotifier'),
        'noteReminder'         => __('Reminder', 'advancednotifier'),

        'remind'               => __('Create reminder', 'advancednotifier'),
        'remindNoTime'         => __('No time, just add to my list', 'advancednotifier'),
        'remindAdded'          => __('Added to your reminders', 'advancednotifier'),
        'remindExisting'       => __('Already on your reminder list', 'advancednotifier'),
    ],
]);
