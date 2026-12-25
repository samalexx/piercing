<?php
require __DIR__ . '/app/inc/assets.php';

$build = ws_build();

// Сам index.php не кешируем — из него приходят адреса статики
header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
?><!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title>Soroush Dashboard</title>

    <script>
        document.documentElement.dataset.theme = localStorage.getItem('soroush-theme') === 'light' ? 'light' : 'dark';
    </script>
    <link rel="icon" href="/app/assets/star.svg">
    <link rel="stylesheet" href="<?= ws_asset('app/css/brand.css') ?>">
    <link rel="stylesheet" href="<?= ws_asset('app/css/app.css') ?>">
    <link rel="stylesheet" href="<?= ws_asset('app/css/certificates.css') ?>">

    <!-- Графики -->
    <script defer src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

    <!-- Приложение -->
    <script>window.WS_BUILD = <?= json_encode($build) ?>;</script>
    <script src="<?= ws_asset('app/js/init.js') ?>"></script>
    <script src="<?= ws_asset('app/js/payments.js') ?>"></script>
    <script src="<?= ws_asset('app/js/studio.js') ?>"></script>
    <script src="<?= ws_asset('app/js/vendor/qrcode-generator-1.4.4.js') ?>"></script>
    <script src="<?= ws_asset('app/js/vendor/jsqr-1.4.0.js') ?>"></script>
    <script src="<?= ws_asset('app/js/certificates.js') ?>"></script>
    <script src="<?= ws_asset('app/js/app.js') ?>"></script>
</head>
<body></body>
</html>
