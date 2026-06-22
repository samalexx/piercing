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
    <div class="table-card-wrapper">
        <div class="table-card">
            <table>
                <thead>
                    <tr>
                        <th>Клиент</th>
                        <th>Описание</th>
                        <th>Дата</th>
                        <th>Время</th>
                        <th>Платформа</th>
                        <th>Юзер</th>
                        <th>Пирсинг</th>
                        <th>Сумма</th>
                        <th>Доход мастера</th>
                        <th>Действия</th>
                    </tr>
                </thead>
                <tbody id="records-body">
                    <tr><td colspan="10" style="text-align:center;color:var(--text-secondary)">Загрузка...</td></tr>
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