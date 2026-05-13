<?php
// notes.php — AJAX endpoint for adding notes to a lead
require_once '../backend/config.php';
require_once '../backend/services/NoteService.php';
requireLogin();

header('Content-Type: application/json');

handleAddNote();
