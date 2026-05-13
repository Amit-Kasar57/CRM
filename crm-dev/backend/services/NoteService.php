<?php
/**
 * NoteService.php
 * Handles backend logic for adding notes/activity logs to leads.
 */

/**
 * Adds a note to a lead's activity log.
 * @return void
 */
function handleAddNote(): void
{
    $db     = getDB();
    $leadId = (int)($_POST['lead_id'] ?? 0);
    $note   = trim($_POST['note'] ?? '');
    $action = trim($_POST['action_label'] ?? 'Note Added');

    if (!$leadId || !$note) {
        echo json_encode(['success' => false, 'error' => 'Missing fields']);
        exit;
    }

    // Verify lead exists
    $check = $db->prepare("SELECT id FROM leads WHERE id=?");
    $check->execute([$leadId]);
    if (!$check->fetch()) {
        echo json_encode(['success' => false, 'error' => 'Lead not found']);
        exit;
    }

    $db->prepare("INSERT INTO activity_log (lead_id, action, description, created_by) VALUES (?,?,?,?)")
       ->execute([$leadId, $action, $note, currentUser()['full_name'] ?? 'staff']);

    echo json_encode(['success' => true, 'message' => 'Note saved']);
    exit;
}
