<div class="nav-bar-wrapper">
    <nav class="nav-bar">
        <button class="brand" aria-label="Soroush — Дашборд" onclick="App.navigate('dashboard')"><img src="/app/assets/soroush.png" alt="Soroush"></button>
        <div class="nav-links">
            <?php foreach ([
                'dashboard' => ['Главная', 'M4 4h6v9H4zM14 4h6v5h-6zM4 17h6v3H4zM14 13h6v7h-6z'],
                'records' => ['Записи', 'M4 5h16v16H4zM8 3v4m8-4v4M4 10h16M8 15h2m4 0h2'],
                'certificates' => ['Сертификаты', 'M3 8h18v4H3zM4 12h16v9H4zM12 8v13M12 8H8a2.5 2.5 0 1 1 2.5-2.5L12 8Zm0 0h4a2.5 2.5 0 1 0-2.5-2.5L12 8Z'],
                'admin' => ['Управление', 'M3 7h4m6 0h8M3 17h8m6 0h4M7 7a3 3 0 1 0 6 0a3 3 0 1 0-6 0M11 17a3 3 0 1 0 6 0a3 3 0 1 0-6 0']
            ] as $page => [$name, $icon]): ?>
                <?php if ($page === 'admin'): ?>
                    <button class="quick-add" aria-label="Новая запись" onclick="App.showRecordForm()">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    </button>
                <?php endif ?>
                <button class="nav-link<?= $activePage === $page ? ' active' : '' ?>" onclick="App.navigate('<?= $page ?>')">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="<?= $icon ?>"/></svg><?= $name ?>
                </button>
            <?php endforeach ?>
        </div>
        <div class="user-info">
            <?php require __DIR__ . '/theme.php'; ?>
            <span id="nav-username"></span>
            <button class="btn-logout" onclick="App.handleLogout()">Выйти</button>
        </div>
    </nav>
</div>
<div class="modal-overlay" id="record-modal">
    <div class="modal-wrapper">
        <div class="modal" id="record-form-content"></div>
    </div>
</div>
