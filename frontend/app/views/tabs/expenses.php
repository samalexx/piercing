<div class="table-card-wrapper">
    <div class="table-card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
            <h3 style="margin:0">💰 Расходы мастера</h3>
            <button class="btn-add" onclick="App.showExpenseModal()">+ Добавить расход</button>
        </div>
        <table>
            <thead><tr><th>Название</th><th>Сумма</th><th>Дата</th><th>Комментарий</th><th>Действия</th></tr></thead>
            <tbody id="expenses-body">
                <tr><td colspan="5" style="text-align:center;color:var(--text-secondary)">Загрузка...</td></tr>
            </tbody>
        </table>
    </div>
</div>