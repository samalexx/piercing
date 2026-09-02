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
        <button class="btn-add" onclick="App.showReportModal()">📥 Выгрузить отчёт</button>
    </div>
    <div id="upcoming-services-container"></div>
    <div class="period-bar">
        <div class="period-selector" id="period-selector">
            <button class="period-btn" data-period="day" onclick="App.setDashboardPeriod('day')">День</button>
            <button class="period-btn" data-period="week" onclick="App.setDashboardPeriod('week')">Неделя</button>
            <button class="period-btn active" data-period="month" onclick="App.setDashboardPeriod('month')">Месяц</button>
            <button class="period-btn" data-period="year" onclick="App.setDashboardPeriod('year')">Год</button>
        </div>
        <div class="period-nav">
            <button class="period-nav-btn" id="period-prev" onclick="App.shiftDashboardPeriod(-1)" title="Предыдущий период" aria-label="Предыдущий период">‹</button>
            <button class="period-nav-current" id="period-current" onclick="App.openPeriodPicker()" title="Выбрать период">
                <span id="period-current-label">—</span>
            </button>
            <button class="period-nav-btn" id="period-next" onclick="App.shiftDashboardPeriod(1)" title="Следующий период" aria-label="Следующий период">›</button>
            <button class="period-now-btn" id="period-now" onclick="App.resetDashboardPeriod()" title="Вернуться к текущему периоду">Сейчас</button>
        </div>
    </div>
    <div id="dashboard-content">
        <div style="text-align:center;padding:40px;color:var(--text-secondary)">Загрузка...</div>
    </div>
</div>
<div class="modal-overlay" id="period-picker-modal">
    <div class="modal-wrapper">
        <div class="modal" id="period-picker-content"></div>
    </div>
</div>
<div class="modal-overlay" id="report-modal">
    <div class="modal-wrapper">
        <div class="modal" id="report-modal-content"></div>
    </div>
</div>
