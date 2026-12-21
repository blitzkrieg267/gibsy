<?php
require_once __DIR__ . '/src/Diagnostics.php';
KreckBridgeDiagnostics::register(__FILE__);
/*
Kreck Bridge — AI Assistant page (menu). The same chat as the floating button, full width.
Students and parents ask about their own (or their children's) timetable, lessons, homework, marks, attendance and the school
calendar; administrators can also ask about a named student, school-wide numbers and who needs attention.
*/
require_once __DIR__ . '/src/AssistantWidget.php';

if (isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_assistant.php') == false) {
    $page->addError(__('You do not have access to this action.'));
    return;
}
$page->breadcrumbs->add(__('AI Assistant'));

$chat = new KreckAssistantChat($connection2);
$a = $chat->availability((int) $session->get('gibbonPersonID'));
if (!$a['ok']) {
    $msg = ['disabled' => 'The AI Assistant is not turned on for this site.', 'nocapability' => 'You do not have access to the AI Assistant.',
        'role' => 'The AI Assistant is not available for your role yet.'][$a['error']] ?? 'The AI Assistant is not available.';
    $page->addMessage(__($msg));
    return;
}
if (!(KreckAssistantLlm::fromSettings($connection2))->configured()) {
    $page->addWarning(__('The AI model is not set up yet.') . ' ' . (isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_settings.php')
        ? __('Open Kreck Settings, AI Assistant, enter the model address and name, then use Test connection.') : __('Please ask your administrator.')));
}
echo kreck_assistant_assets() . kreck_assistant_markup('page', $a['role'], $session);
