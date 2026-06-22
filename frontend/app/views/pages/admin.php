<?php
/**
 * Admin page view.
 * @var string $activePage - текущая активная страница
 */
$activePage = 'admin';
require __DIR__ . '/../layout/nav.php';
?>
<div class="admin-container">
    <div class="dashboard-header">
        <h1>⚙️ Администрирование</h1>
    </div>
    <div class="admin-tabs">
        <button class="admin-tab active" data-tab="piercing" onclick="App.switchAdminTab('piercing')">Виды пирсинга</button>
        <button class="admin-tab" data-tab="platforms" onclick="App.switchAdminTab('platforms')">Платформы</button>
        <button class="admin-tab" data-tab="settings" onclick="App.switchAdminTab('settings')">Настройки</button>
        <button class="admin-tab" data-tab="expenses" onclick="App.switchAdminTab('expenses')">Расходы мастера</button>
    </div>
    <div id="admin-content">
        <div style="text-align:center;padding:40px;color:var(--text-secondary)">Загрузка...</div>
    </div>
</div>
<div class="admin-modal-overlay" id="piercing-type-modal">
    <div class="admin-modal-wrapper">
        <div class="admin-modal">
            <h2 id="piercing-modal-title">Добавить тип пирсинга</h2>
            <div class="piercing-form">
                <div class="form-group">
                    <label>Название</label>
                    <input type="text" id="f-pt-name" placeholder="Например: Бридж">
                </div>
                <div class="form-group">
                    <label>Описание</label>
                    <textarea id="f-pt-description" placeholder="Необязательно"></textarea>
                </div>
                <div class="form-group">
                    <label>Цена по умолчанию (₽)</label>
                    <input type="number" id="f-pt-price" placeholder="0" step="100" min="0">
                </div>
                <div class="btn-group">
                    <button class="btn-cancel" onclick="App.closePiercingTypeModal()">Отмена</button>
                    <button class="btn-save" onclick="App.savePiercingType()">Сохранить</button>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="admin-modal-overlay" id="platform-modal">
    <div class="admin-modal-wrapper">
        <div class="admin-modal">
            <h2 id="platform-modal-title">Добавить платформу</h2>
            <div class="piercing-form">
                <div class="form-group">
                    <label>Название платформы</label>
                    <input type="text" id="f-platform-name" placeholder="Например: Telegram">
                </div>
                <div class="btn-group">
                    <button class="btn-cancel" onclick="App.closePlatformModal()">Отмена</button>
                    <button class="btn-save" onclick="App.savePlatform()">Сохранить</button>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="admin-modal-overlay" id="period-modal">
    <div class="admin-modal-wrapper">
        <div class="admin-modal">
            <h2 id="period-modal-title">Добавить период цен</h2>
            <div class="piercing-form">
                <div class="form-row">
                    <div class="form-group">
                        <label>Дата начала</label>
                        <input type="date" id="f-period-start">
                    </div>
                    <div class="form-group">
                        <label>Дата окончания</label>
                        <input type="date" id="f-period-end">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Скидка %</label>
                        <input type="number" id="f-period-discount" placeholder="0" step="5" min="0" max="100">
                    </div>
                </div>
                <div class="btn-group">
                    <button class="btn-cancel" onclick="App.closePeriodModal()">Отмена</button>
                    <button class="btn-save" onclick="App.savePeriod()">Сохранить</button>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="admin-modal-overlay" id="expense-modal">
    <div class="admin-modal-wrapper">
        <div class="admin-modal">
            <h2 id="expense-modal-title">Добавить расход</h2>
            <div class="piercing-form">
                <div class="form-group">
                    <label>Название</label>
                    <input type="text" id="f-expense-name" placeholder="Например: Иглы, перчатки">
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Сумма (₽)</label>
                        <input type="number" id="f-expense-amount" placeholder="0" step="100" min="0">
                    </div>
                    <div class="form-group">
                        <label>Дата</label>
                        <input type="date" id="f-expense-date">
                    </div>
                </div>
                <div class="form-group">
                    <label>Комментарий</label>
                    <textarea id="f-expense-comment" placeholder="Необязательно"></textarea>
                </div>
                <div class="btn-group">
                    <button class="btn-cancel" onclick="App.closeExpenseModal()">Отмена</button>
                    <button class="btn-save" onclick="App.saveExpense()">Сохранить</button>
                </div>
            </div>
        </div>
    </div>
</div>