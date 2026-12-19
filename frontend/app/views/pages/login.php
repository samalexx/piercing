<main class="login-container">
    <?php require __DIR__ . '/../layout/theme.php'; ?>
    <form class="login-card" onsubmit="event.preventDefault(); App.handleLogin()">
        <div class="brand"><img src="/app/assets/soroush.png" alt="Soroush"></div>
        <h1>Вход в систему</h1>
        <label for="login-username">Логин</label>
        <div class="login-field">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 7 0 0 1 16 0"/></svg>
            <input id="login-username" placeholder="Введите логин" autocomplete="username" autocapitalize="none" spellcheck="false">
        </div>
        <label for="login-password">Пароль</label>
        <div class="login-field">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M7 10V7a5 5 0 0 1 10 0v3M12 15v2"/></svg>
            <input type="password" id="login-password" placeholder="Введите пароль" autocomplete="current-password">
            <button type="button" class="password-toggle" aria-label="Показать пароль" aria-pressed="false" onclick="App.togglePassword(this)">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12Q12 -3 22 12Q12 27 2 12Z"/><circle cx="12" cy="12" r="3"/><path class="slash" d="M3 3l18 18"/></svg>
            </button>
        </div>
        <button class="btn-login" type="submit">Войти</button>
        <div class="error-msg" role="alert" id="login-error"></div>
    </form>
</main>
