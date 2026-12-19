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
        <div><h1 id="welcome">Главная</h1><div id="today"></div></div>
        <button class="btn-add" onclick="App.showReportModal()"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/></svg>Отчёт</button>
    </div>
    <div id="day-strip" aria-label="Ближайшие дни"></div>
    <div class="period-bar">
        <div class="period-selector" id="period-selector">
            <button class="period-btn" data-period="day" onclick="App.setDashboardPeriod('day')">День</button>
            <button class="period-btn" data-period="week" onclick="App.setDashboardPeriod('week')">Неделя</button>
            <button class="period-btn active" data-period="month" onclick="App.setDashboardPeriod('month')">Месяц</button>
            <button class="period-btn" data-period="year" onclick="App.setDashboardPeriod('year')">Год</button>
            <button class="period-btn" data-period="range" onclick="App.openPeriodPicker('range')">Даты</button>
        </div>
        <div class="period-nav">
            <button class="period-nav-btn" id="period-prev" onclick="App.shiftDashboardPeriod(-1)" title="Предыдущий период" aria-label="Предыдущий период">‹</button>
            <button class="period-nav-current" id="period-current" onclick="App.openPeriodPicker()" title="Выбрать период">
                <svg class="period-calendar" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18"/></svg>
                <span id="period-current-label">—</span>
            </button>
            <button class="period-nav-btn" id="period-next" onclick="App.shiftDashboardPeriod(1)" title="Следующий период" aria-label="Следующий период">›</button>
            <button class="period-now-btn" id="period-now" onclick="App.resetDashboardPeriod()" title="Вернуться к текущему периоду">Сейчас</button>
        </div>
    </div>
    <label class="forecast-switch" hidden>
        <input type="checkbox" id="include-future" onchange="App.includeFuture = this.checked; App.loadDashboard()">
        <span>Включить будущие записи</span>
    </label>
    <div id="upcoming-services-container"></div>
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
