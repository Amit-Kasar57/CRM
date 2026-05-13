<?php
require_once '../backend/config.php';
require_once '../backend/services/ExportService.php';
requireLogin();

handleExport();
