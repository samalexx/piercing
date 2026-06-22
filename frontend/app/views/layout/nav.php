<div class="nav-bar-wrapper">
    <nav class="nav-bar">
        <div class="nav-brand">💉 Soroush Dashboard</div>
        <div class="nav-links">
            <a class="nav-link<?= $activePage === 'dashboard' ? ' active' : '' ?>" onclick="App.navigate('dashboard')">📊 Дашборд</a>
            <a class="nav-link<?= $activePage === 'records' ? ' active' : '' ?>" onclick="App.navigate('records')">📋 Записи</a>
            <a class="nav-link<?= $activePage === 'admin' ? ' active' : '' ?>" onclick="App.navigate('admin')">⚙️ Админка</a>
        </div>
        <div class="nav-spacer"></div>
        <div class="user-info">
            <span id="nav-username"></span>
            <button class="btn-logout" onclick="App.handleLogout()">Выйти</button>
        </div>
    </nav>
</div>
<script>
document.getElementById('nav-username').textContent = ws_globals.currentUser ? ws_globals.currentUser.username : '';
</script>