<?php
// Принудительный запрет кеширования
header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
?><!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Soroush Dashboard</title>

    <!-- Custom dark theme -->
    <link rel="stylesheet" href="app/css/app.css">

    <!-- Chart.js for modern charts -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

    <!-- App -->
    <script src="app/js/init.js"></script>
    <script src="app/js/app.js"></script>
</head>
<body></body>
</html>