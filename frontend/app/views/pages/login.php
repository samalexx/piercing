<div class="login-container">
    <div class="login-card">
        <h1>Piercing Dashboard</h1>
        <p class="subtitle">Войдите в систему</p>
        <div class="form-group">
            <label>Логин</label>
            <input type="text" id="login-username" autocomplete="username">
        </div>
        <div class="form-group">
            <label>Пароль</label>
            <input type="password" id="login-password" placeholder="••••••" autocomplete="current-password">
        </div>
        <button class="btn-login" onclick="App.handleLogin()">Войти</button>
        <div class="error-msg" id="login-error"></div>
    </div>
</div>