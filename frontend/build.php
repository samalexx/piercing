<?php
require __DIR__ . '/app/inc/assets.php';

// Открытые вкладки опрашивают этот адрес и перезагружаются при новой версии
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
header('Pragma: no-cache');

echo json_encode(['build' => ws_build()]);
