<?php
/**
 * Records page view.
 * @var string $activePage - текущая активная страница
 */
$activePage = 'records';
require __DIR__ . '/../layout/nav.php';
?>
<div class="records-container">
    <div class="records-header">
        <h1>📋 Записи клиентов</h1>
        <button class="btn-add" onclick="App.showRecordForm()">+ Новая запись</button>
    </div>
    <div class="records-tabs">
        <button class="records-tab active" data-status="active" onclick="App.switchRecordsTab('active')">📋 Активные</button>
        <button class="records-tab" data-status="completed" onclick="App.switchRecordsTab('completed')">✅ Завершённые</button>
    </div>
    <div class="records-filters">
        <div class="filter-group">
            <label for="filter-date-from">Дата с</label>
            <input type="date" id="filter-date-from">
        </div>
        <div class="filter-group">
            <label for="filter-date-to">Дата по</label>
            <input type="date" id="filter-date-to">
        </div>
        <div class="filter-group filter-group--grow">
            <label for="filter-search">Поиск по клиенту</label>
            <input type="text" id="filter-search" placeholder="Имя клиента...">
        </div>
        <div class="filter-actions">
            <button class="btn-filter" onclick="App.applyFilters()">🔍 Применить</button>
            <button class="btn-filter-reset" onclick="App.resetFilters()">Сбросить</button>
        </div>
    </div>
    <div class="table-card-wrapper">
        <div class="table-card">
            <table>
                <thead>
                    <tr>
                        <th>Клиент</th>
                        <th>Описание</th>
                        <th>Дата</th>
                        <th>Время</th>
                        <th>Пирсинг</th>
                        <th>Действия</th>
                    </tr>
                </thead>
                <tbody id="records-body">
                    <tr><td colspan="6" style="text-align:center;color:var(--text-secondary)">Загрузка...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>
<div class="modal-overlay" id="record-modal">
    <div class="modal-wrapper">
        <div class="modal" id="record-form-content"></div>
    </div>
</div>
<div class="modal-overlay" id="record-detail-modal">
    <div class="modal-wrapper">
        <div class="modal" id="record-detail-content"></div>
    </div>
</div>