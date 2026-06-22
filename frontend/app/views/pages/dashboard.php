<?php
/**
 * Dashboard page view.
 * @var string $activePage - текущая активная страница
 */
$activePage = 'dashboard';
require __DIR__ . '/../layout/nav.php';
?>
<div class="dashboard-container">
    <div class="dashboard-header">
        <h1>📊 Дашборд</h1>
    </div>
    <div id="upcoming-services-container"></div>
    <div class="period-selector" id="period-selector">
        <button class="period-btn" data-period="day" onclick="App.loadDashboard('day')">День</button>
        <button class="period-btn" data-period="week" onclick="App.loadDashboard('week')">Неделя</button>
        <button class="period-btn active" data-period="month" onclick="App.loadDashboard('month')">Месяц</button>
        <button class="period-btn" data-period="year" onclick="App.loadDashboard('year')">Год</button>
    </div>
    <div id="dashboard-content">
        <div style="text-align:center;padding:40px;color:var(--text-secondary)">Загрузка...</div>
    </div>
</div>