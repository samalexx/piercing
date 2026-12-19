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
        <h1>Записи клиентов</h1>
        <button class="filter-toggle" aria-expanded="false" aria-controls="record-filters" onclick="App.toggleFilters()">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18l-7 8v5l-4 2v-7z"/></svg>Фильтры<span></span>
        </button>
        <button class="btn-add" onclick="App.showRecordForm()">+ Новая запись</button>
    </div>
    <div class="records-tabs">
        <button class="records-tab active" data-status="active" onclick="App.switchRecordsTab('active')">Активные</button>
        <button class="records-tab" data-status="completed" onclick="App.switchRecordsTab('completed')">Завершённые</button>
        <button class="records-tab" data-status="cancelled" onclick="App.switchRecordsTab('cancelled')">Отменённые</button>
    </div>
    <form id="record-filters" class="records-filters" onsubmit="event.preventDefault(); App.applyFilters()">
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
            <button class="btn-filter" type="submit">Применить</button>
            <button class="btn-filter-reset" type="button" onclick="App.resetFilters()">Сбросить</button>
        </div>
    </form>
    <div id="records-body" aria-live="polite">Загрузка...</div>
</div>
<div class="modal-overlay" id="record-detail-modal">
    <div class="modal-wrapper">
        <div class="modal" id="record-detail-content" role="dialog" aria-modal="true" aria-labelledby="visit-title" tabindex="-1"></div>
    </div>
</div><dialog id="consent-dialog" aria-labelledby="consent-heading">
    <form>
        <h2 id="consent-heading">Согласие родителя</h2>
        <p></p>
        <div class="consent-options"></div>
        <footer>
            <button type="button" class="btn-cancel" onclick="this.closest('dialog').close()">Отмена</button>
            <button type="submit" class="btn-save">Сохранить</button>
        </footer>
    </form>
</dialog>
