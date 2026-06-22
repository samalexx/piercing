<div class="table-card-wrapper">
    <div class="table-card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
            <h3 style="margin:0">💉 Виды пирсинга</h3>
            <button class="btn-add" onclick="App.showPiercingTypeModal()">+ Добавить</button>
        </div>
        <table>
            <thead><tr><th>Название</th><th>Описание</th><th>Цена по умолчанию</th><th>Действия</th></tr></thead>
            <tbody id="piercing-types-body">
                <tr><td colspan="4" style="text-align:center;color:var(--text-secondary)">Загрузка...</td></tr>
            </tbody>
        </table>
    </div>
</div>