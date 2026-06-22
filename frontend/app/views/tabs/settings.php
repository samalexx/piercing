<div class="settings-grid">
    <div class="table-card-wrapper">
        <div class="table-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
                <h3 style="margin:0">📅 Периоды ценообразования</h3>
                <button class="btn-add" onclick="App.showPeriodModal()">+ Добавить</button>
            </div>
            <table>
                <thead><tr><th>Начало</th><th>Конец</th><th>Скидка %</th><th>Действия</th></tr></thead>
                <tbody id="periods-body">
                    <tr><td colspan="4" style="text-align:center;color:var(--text-secondary)">Загрузка...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="table-card-wrapper">
        <div class="table-card">
            <h3>⚙️ Процент оплаты студии за прокол</h3>
            <div class="piercing-form">
                <div class="form-group">
                    <label>Процент оплаты студии за прокол (%)</label>
                    <input type="number" id="f-master-pct" value="50" step="5" min="0" max="100" style="max-width:200px">
                </div>
                <div class="btn-group" style="justify-content:flex-start">
                    <button class="btn-save" onclick="App.saveMasterSettings()">Сохранить</button>
                </div>
                <div id="master-settings-msg" style="margin-top:12px;font-size:13px"></div>
            </div>
        </div>
    </div>
</div>