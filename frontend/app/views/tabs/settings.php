<div class="settings-grid">
    <div class="table-card-wrapper">
        <div class="table-card">
            <div class="table-heading">
                <h3 style="margin:0">Периоды ценообразования</h3>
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
</div>
