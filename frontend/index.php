<?php
require __DIR__ . '/app/inc/assets.php';

$build = ws_build();

// Сам index.php не кешируем — из него приходят адреса статики
header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
?><!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Soroush Dashboard</title>

    <!-- Тёмная тема -->
    <link rel="stylesheet" href="<?= ws_asset('app/css/app.css') ?>">

    <!-- Графики -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

    <!-- Приложение -->
    <script>window.WS_BUILD = <?= json_encode($build) ?>;</script>
    <script src="<?= ws_asset('app/js/init.js') ?>"></script>
    <script src="<?= ws_asset('app/js/app.js') ?>"></script>
</head>
<body></body>
</html>
