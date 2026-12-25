var App = {
    icons: {
        edit: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 16L17 3l4 4L8 20l-5 1zM14 6l4 4"/></svg>',
        delete: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/></svg>',
        price: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16v16H4zM10 17V7h3a3 3 0 0 1 0 6H8m0 2h6"/></svg>'
    },
    currentPage: 'login',
    chartInstance: null,
    recordsStatusFilter: 'active',
    dashboardToday: null,

    init: function() {
        // Контейнер тостов живёт вне body.innerHTML, чтобы не стирался
        var container = document.createElement('div');
        container.id = 'toast-container';
        document.body.appendChild(container);

        // Модалка подтверждения нужна на всех страницах
        var confirmHtml = '\
            <div class="modal-overlay" id="confirm-modal">\
                <div class="modal-wrapper">\
                    <div class="modal confirm-modal">\
                        <p id="confirm-modal-text" style="margin:0 0 var(--space-lg);color:var(--text-primary);font-size:var(--fs-base);text-align:center;"></p>\
                        <div class="btn-group" style="justify-content:center;">\
                            <button class="btn-cancel" onclick="App.hideConfirmModal()">Отмена</button>\
                            <button class="btn-danger" id="confirm-modal-btn">Удалить</button>\
                        </div>\
                    </div>\
                </div>\
            </div>';
        var div = document.createElement('div');
        div.innerHTML = confirmHtml;
        document.body.appendChild(div.firstElementChild);

        if (ws_globals.token) {
            this.checkAuth();
        } else {
            this.loadPage('login');
        }
    },

    loadPage: function(page) {
        var self = this;
        if (typeof Certificates !== 'undefined') Certificates.leave();
        fetch('/app/views/pages/' + page + '.php' + this.buildQuery())
            .then(function(r) { return r.text(); })
            .then(function(html) {
                if (typeof Certificates !== 'undefined') Certificates.leave();
                if (self.chartInstance) {
                    self.chartInstance.destroy();
                    self.chartInstance = null;
                }
                document.body.innerHTML = html;
                window.scrollTo(0, 0);
                self.currentPage = page;
                self.updateThemeLabel();
                var username = document.getElementById('nav-username');
                if (username && ws_globals.currentUser) username.textContent = ws_globals.currentUser.username;
                if (page === 'dashboard') {
                    // Заходим всегда на актуальный период
                    self.dashboardPeriod = 'month';
                    self.dashboardAnchor = null;
                    self.rangeEnd = null;
                    self.includeFuture = false;
                    self.loadDashboard();
                }
                if (page === 'records') self.switchRecordsTab('active');
                if (page === 'admin') self.loadPiercingTypes();
                if (page === 'certificates') Certificates.enter();
            })
            .catch(function() {
                if (typeof Certificates !== 'undefined') Certificates.leave();
                document.body.innerHTML = '<div style="text-align:center;padding:40px;color:var(--accent)">Ошибка загрузки страницы</div>';
                App.showNotify('Ошибка загрузки страницы');
            });
    },

    checkAuth: function() {
        ws_globals.api.get('/auth/check', function(res) {
            if (!res.error && res.data) {
                ws_globals.currentUser = res.data.user;
                App.loadPage('dashboard');
            } else {
                localStorage.removeItem('piercing_token');
                ws_globals.token = null;
                App.loadPage('login');
            }
        });
    },

    toggleTheme: function() {
        var root = document.documentElement;
        root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
        localStorage.setItem('soroush-theme', root.dataset.theme);
        this.updateThemeLabel();
        if (this.chartInstance && this.chartInstance.canvas.isConnected) {
            this.chartInstance.update('none');
        }
    },

    updateThemeLabel: function() {
        var button = document.querySelector('.theme-toggle');
        if (button) button.title = document.documentElement.dataset.theme === 'dark'
            ? 'Включить светлую тему' : 'Включить тёмную тему';
    },

    togglePassword: function(button) {
        var input = document.getElementById('login-password');
        var reveal = input.type === 'password';
        input.type = reveal ? 'text' : 'password';
        button.setAttribute('aria-pressed', reveal);
        button.setAttribute('aria-label', reveal ? 'Скрыть пароль' : 'Показать пароль');
    },

    handleLogin: function() {
        var username = document.getElementById('login-username').value;
        var password = document.getElementById('login-password').value;
        var errorEl = document.getElementById('login-error');
        var btn = document.querySelector('.btn-login');

        if (!username || !password) {
            errorEl.textContent = 'Заполните все поля';
            errorEl.style.display = 'block';
            return;
        }

        // Блокируем кнопку на время запроса
        btn.disabled = true;
        btn.textContent = 'Вход...';
        errorEl.style.display = 'none';

        ws_globals.api.post('/auth/login', {
            username: username,
            password: password
        }, function(res) {
            // Разблокируем кнопку
            btn.disabled = false;
            btn.textContent = 'Войти';

            if (!res.error && res.data) {
                ws_globals.token = res.data.token;
                ws_globals.currentUser = res.data.user;
                localStorage.setItem('piercing_token', res.data.token);
                App.loadPage('dashboard');
            } else {
                errorEl.textContent = res.message || 'Ошибка входа. Проверьте логин и пароль';
                errorEl.style.display = 'block';
            }
        });
    },

    handleLogout: function() {
        localStorage.removeItem('piercing_token');
        ws_globals.token = null;
        ws_globals.currentUser = null;
        this.loadPage('login');
    },

    navigate: function(page) {
        this.loadPage(page);
    },

    // Шаблоны грузятся через fetch, им тоже нужна версия сборки
    buildQuery: function() {
        return ws_globals.build ? '?v=' + ws_globals.build : '';
    },

    // Пустая дата = "сейчас", тогда период считает сервер
    dashboardPeriod: 'month',
    dashboardAnchor: null,

    selectDay: function(date) {
        this.dashboardAnchor = date;
        this.includeFuture = date > this.dashboardToday;
        this.setDashboardPeriod('day');
    },

    renderDays: function(data) {
        const strip = document.getElementById('day-strip');
        const date = new Date(data.today + 'T12:00:00');
        strip.innerHTML = Array.from({length: 7}, (_, i) => {
            const value = this.toYmd(date);
            const label = i === 0 ? 'Сегодня' : i === 1 ? 'Завтра' : date.toLocaleDateString('ru-RU', {weekday:'short'});
            const full = date.toLocaleDateString('ru-RU', {weekday:'long', day:'numeric', month:'long'});
            const active = data.period === 'day' && data.date_range.start === value;
            const html = `<button aria-label="${full}" title="${full}" aria-pressed="${active}" onclick="App.selectDay('${value}')">
                <small>${label}</small><b>${date.getDate()}</b></button>`;
            date.setDate(date.getDate() + 1);
            return html;
        }).join('');
    },

    setDashboardPeriod: function(period) {
        // Дату не сбрасываем: из августа "Неделя" даёт неделю августа
        this.dashboardPeriod = period;
        this.loadDashboard();
    },

    resetDashboardPeriod: function() {
        this.dashboardAnchor = null;
        this.includeFuture = false;
        if (this.dashboardPeriod === 'range') this.dashboardPeriod = 'month';
        this.loadDashboard();
    },

    // direction: -1 назад, +1 вперёд
    shiftDashboardPeriod: function(direction) {
        var base = this.parseYmd(this.dashboardAnchor) || this.parseYmd(this.dashboardToday);
        if (!base) return;

        var d = new Date(base.y, base.m - 1, base.d);

        if (this.dashboardPeriod === 'range') {
            const end = new Date(this.rangeEnd + 'T12:00:00');
            const days = Math.round((end - d) / 86400000) + 1;
            d.setDate(d.getDate() + direction * days);
            end.setDate(end.getDate() + direction * days);
            if (d.getFullYear() < 1000 || end.getFullYear() > 9999) return;
            this.rangeEnd = this.toYmd(end);
            this.includeFuture = true;
        } else if (this.dashboardPeriod === 'day') {
            d.setDate(d.getDate() + direction);
        } else if (this.dashboardPeriod === 'week') {
            d.setDate(d.getDate() + direction * 7);
        } else if (this.dashboardPeriod === 'year') {
            d.setFullYear(d.getFullYear() + direction);
        } else {
            // Сначала на 1-е число: иначе 31 марта минус месяц даёт 3 марта
            d.setDate(1);
            d.setMonth(d.getMonth() + direction);
        }

        if (d.getFullYear() < 1000 || d.getFullYear() > 9999) return;
        this.dashboardAnchor = this.toYmd(d);
        if (this.dashboardPeriod === 'day') this.includeFuture = this.dashboardAnchor > this.dashboardToday;
        this.loadDashboard();
    },

    loadDashboard: function(period) {
        if (period) this.dashboardPeriod = period;

        var query = 'period=' + this.dashboardPeriod;
        if (this.dashboardAnchor) query += '&date=' + this.dashboardAnchor;
        if (this.dashboardPeriod === 'range') query += '&end=' + this.rangeEnd;
        query += '&forecast=' + (this.includeFuture ? '1' : '0');
        const request = this.dashboardRequest = {};
        const current = () => this.dashboardRequest === request && this.currentPage === 'dashboard';

        document.querySelectorAll('.period-btn').forEach(function(btn) {
            btn.classList.toggle('active', btn.dataset.period === App.dashboardPeriod);
        });

        var self = this;
        ws_globals.api.get('/dashboard/summary?' + query, function(res) {
            if (!current() || res.error) return;
            self.dashboardToday = res.data.today;
            self.renderDays(res.data);
            self.renderPeriodNav(res.data);
            self.renderDashboard(res.data);

            // Только после renderDashboard — он создаёт canvas для графика
            ws_globals.api.get('/dashboard/chart?' + query, function(res2) {
                if (!current() || res2.error) return;
                self.renderChart((res.data.total_records || res.data.gift_certificate_count) ? res2.data : [], res.data.monthly_chart ? 'year' : self.dashboardPeriod);
            });
        });

        ws_globals.api.get('/dashboard/upcoming?' + query, function(res) {
            if (current() && !res.error) self.renderUpcomingServices(res.data || []);
        });
    },

    monthsNominative: ['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь',
                       'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'],

    monthsGenitive: ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
                     'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'],

    weekdays: ['воскресенье', 'понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота'],

    // new Date('2026-08-31') читает строку как UTC и сдвигает день
    parseYmd: function(value) {
        var parts = String(value || '').split('-');
        if (parts.length !== 3) return null;
        var y = parseInt(parts[0], 10);
        var m = parseInt(parts[1], 10);
        var d = parseInt(parts[2], 10);
        if (!y || !m || !d) return null;
        return {y: y, m: m, d: d};
    },

    // Локальная дата в 'Y-m-d'; toISOString() отдаёт UTC
    toYmd: function(date) {
        var pad = function(n) { return String(n).padStart(2, '0'); };
        return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
    },

    renderPeriodNav: function(data) {
        var label = document.getElementById('period-current-label');
        var nowBtn = document.getElementById('period-now');
        const forecast = document.getElementById('include-future');
        if (!label) return;

        label.textContent = this.formatPeriodLabel(data);

        // «Сейчас» нужна только если ушли от актуального периода
        if (nowBtn) nowBtn.classList.toggle('is-visible', !data.is_current || data.period === 'range');
        forecast.closest('label').hidden = !data.is_current || data.date_range.end <= data.today;
        forecast.checked = data.is_forecast;
    },

    formatPeriodLabel: function(data) {
        var range = data && data.date_range;
        var start = this.parseYmd(range && range.start);
        var end = this.parseYmd(range && range.end);
        if (!start || !end) return '—';

        if (data.period === 'day') {
            var text = start.d + ' ' + this.monthsGenitive[start.m - 1] + ' ' + start.y;
            if (data.is_current) return 'Сегодня, ' + text;
            return text + ', ' + this.weekdays[new Date(start.y, start.m - 1, start.d).getDay()];
        }
        if (data.period === 'week' || data.period === 'range') {
            return this.formatSpan(start, end);
        }
        if (data.period === 'year') {
            return start.y + ' год';
        }
        return this.monthsNominative[start.m - 1] + ' ' + start.y;
    },

    // Не дублируем общий месяц и год: "26—31 августа 2026"
    formatSpan: function(start, end) {
        if (start.y !== end.y) {
            return start.d + ' ' + this.monthsGenitive[start.m - 1] + ' ' + start.y + ' — ' +
                end.d + ' ' + this.monthsGenitive[end.m - 1] + ' ' + end.y;
        }
        if (start.m !== end.m) {
            return start.d + ' ' + this.monthsGenitive[start.m - 1] + ' — ' +
                end.d + ' ' + this.monthsGenitive[end.m - 1] + ' ' + end.y;
        }
        return start.d + '—' + end.d + ' ' + this.monthsGenitive[start.m - 1] + ' ' + start.y;
    },

    openPeriodPicker: function(choice) {
        var modal = document.getElementById('period-picker-modal');
        if (!modal) return;

        var anchor = this.parseYmd(this.dashboardAnchor) || this.parseYmd(this.dashboardToday);
        if (!anchor) return;

        var period = choice || this.dashboardPeriod;
        modal.dataset.period = period;
        var body = '';

        if (period === 'range') {
            const start = this.dashboardAnchor || this.dashboardToday;
            const end = new Date(start + 'T12:00:00');
            end.setDate(end.getDate() + 6);
            const last = this.dashboardPeriod === 'range' ? this.rangeEnd : this.toYmd(end);
            body = `<div class="form-row">
                <div class="form-group"><label for="picker-start">С</label><input id="picker-start" type="date" value="${start}"></div>
                <div class="form-group"><label for="picker-end">По включительно</label><input id="picker-end" type="date" value="${last}"></div>
            </div><div role="alert" class="payment-error" id="range-error"></div>`;
        } else if (period === 'year') {
            body = '\
                <div class="form-group">\
                    <label for="picker-year">Год</label>\
                    <input type="number" id="picker-year" min="2000" max="2100" step="1" value="' + anchor.y + '">\
                </div>';
        } else if (period === 'month') {
            var options = '';
            for (var m = 1; m <= 12; m++) {
                options += '<option value="' + m + '"' + (m === anchor.m ? ' selected' : '') + '>' +
                    this.monthsNominative[m - 1] + '</option>';
            }
            body = '\
                <div class="form-row">\
                    <div class="form-group">\
                        <label for="picker-month">Месяц</label>\
                        <select id="picker-month">' + options + '</select>\
                    </div>\
                    <div class="form-group">\
                        <label for="picker-year">Год</label>\
                        <input type="number" id="picker-year" min="2000" max="2100" step="1" value="' + anchor.y + '">\
                    </div>\
                </div>';
        } else {
            var hint = period === 'week'
                ? 'Будет показана неделя, в которую попадает эта дата'
                : 'Данные за выбранный день';
            body = '\
                <div class="form-group">\
                    <label for="picker-date">Дата</label>\
                    <input type="date" id="picker-date" value="' +
                        anchor.y + '-' + String(anchor.m).padStart(2, '0') + '-' + String(anchor.d).padStart(2, '0') + '">\
                    <div class="picker-hint">' + hint + '</div>\
                </div>';
        }

        if (window.matchMedia('(max-width: 860px)').matches) {
            const tomorrow = new Date(this.dashboardToday + 'T12:00:00');
            tomorrow.setDate(tomorrow.getDate() + 1);
            const tabs = Array.from(document.querySelectorAll('#period-selector button'), button =>
                `<button class="period-btn" aria-pressed="${button.dataset.period === period}"
                    onclick="App.openPeriodPicker('${button.dataset.period}')">${button.textContent}</button>`
            ).join('');
            const forecast = ['week', 'month', 'year'].includes(period)
                ? `<label class="forecast-switch"><input id="picker-forecast" type="checkbox" ${this.includeFuture ? 'checked' : ''}>
                    Включить будущие записи</label>` : '';
            body = `<div class="picker-shortcuts">
                <button onclick="App.closePeriodPicker(); App.selectDay(App.dashboardToday)">Сегодня</button>
                <button onclick="App.closePeriodPicker(); App.selectDay('${this.toYmd(tomorrow)}')">Завтра</button>
                <button onclick="App.closePeriodPicker(); App.dashboardPeriod='month'; App.resetDashboardPeriod()">Этот месяц</button>
            </div><div class="picker-tabs">${tabs}</div>${body}${forecast}`;
        }

        document.getElementById('period-picker-content').innerHTML = '\
            <h2>Выбрать период</h2>' + body + '\
            <div class="btn-group">\
                <button class="btn-cancel" onclick="App.closePeriodPicker()">Отмена</button>\
                <button class="btn-save" onclick="App.applyPeriodPicker()">Показать</button>\
            </div>';

        modal.classList.add('active');
    },

    closePeriodPicker: function() {
        var modal = document.getElementById('period-picker-modal');
        if (modal) modal.classList.remove('active');
    },

    applyPeriodPicker: function() {
        var period = document.getElementById('period-picker-modal').dataset.period;
        var anchor = null;

        if (period === 'range') {
            anchor = document.getElementById('picker-start').value;
            const end = document.getElementById('picker-end').value;
            if (!anchor || !end || anchor > end || anchor.length !== 10 || end.length !== 10) {
                document.getElementById('range-error').textContent = 'Укажите обе даты. Конец периода не может быть раньше начала.';
                return;
            }
            this.rangeEnd = end;
            if (anchor === end) period = 'day';
        } else if (period === 'year') {
            var year = parseInt(document.getElementById('picker-year').value, 10);
            if (!year || year < 2000 || year > 2100) {
                this.showNotify('Укажите год между 2000 и 2100');
                return;
            }
            anchor = year + '-01-01';
        } else if (period === 'month') {
            var y = parseInt(document.getElementById('picker-year').value, 10);
            var m = parseInt(document.getElementById('picker-month').value, 10);
            if (!y || y < 2000 || y > 2100) {
                this.showNotify('Укажите год между 2000 и 2100');
                return;
            }
            anchor = y + '-' + String(m).padStart(2, '0') + '-01';
        } else {
            var date = document.getElementById('picker-date').value;
            if (!this.parseYmd(date)) {
                this.showNotify('Укажите дату');
                return;
            }
            anchor = date;
        }

        this.dashboardPeriod = period;
        const forecast = document.getElementById('picker-forecast');
        this.includeFuture = period === 'range' || (forecast ? forecast.checked : anchor > this.dashboardToday);
        this.dashboardAnchor = anchor;
        this.closePeriodPicker();
        this.loadDashboard();
    },

    renderUpcomingServices: function(records) {
        var container = document.getElementById('upcoming-services-container');
        if (!container) return;

        if (records.length === 0) {
            container.innerHTML = '';
            return;
        }

        var isOpen = container.dataset.open === 'true';

        var html = '\
            <div class="upcoming-services-widget' + (isOpen ? ' is-open' : '') + '">\
                <button class="upcoming-services-toggle" onclick="App.toggleUpcomingServices()">\
                    <span class="upcoming-services-toggle-icon"><svg viewBox="0 0 24 24"><path d="M4 5h16v16H4zM8 3v4m8-4v4M4 10h16"/></svg></span>\
                    <span class="upcoming-services-toggle-title">Предстоящие записи за период</span>\
                    <span class="upcoming-services-badge">' + records.length + '</span>\
                    <span class="upcoming-services-arrow">' + (isOpen ? '▲' : '▼') + '</span>\
                </button>\
                <div class="upcoming-services-body"' + (isOpen ? ' style="display:block"' : '') + '>';

        records.forEach(function(r) {
            var dateStr = r.record_date ? ws_globals.formatDate(r.record_date) : '—';
            var timeStr = r.record_time ? r.record_time.substring(0, 5) : '—';
            html += '\
                <div class="upcoming-service-item">\
                    <div class="upcoming-service-main">\
                        <span class="upcoming-service-name">' + App.escapeHtml(r.client_name) + '</span>\
                        ' + Studio.certificateBadge(r) + '\
                        <span class="upcoming-service-piercing">' + App.escapeHtml(r.piercing_types || '—') + ' · ' + ws_globals.formatMoney(r.total_master_income || 0) + '</span>\
                    </div>\
                    <div class="upcoming-service-meta">\
                        <span class="upcoming-service-date">' + dateStr + '</span>\
                        <span class="upcoming-service-time">' + timeStr + '</span>\
                    </div>\
                </div>';
        });

        html += '\
                </div>\
            </div>';

        container.innerHTML = html;
        container.dataset.open = isOpen ? 'true' : 'false';
    },

    toggleUpcomingServices: function() {
        var container = document.getElementById('upcoming-services-container');
        if (!container) return;

        var isOpen = container.dataset.open === 'true';
        container.dataset.open = isOpen ? 'false' : 'true';

        var widget = container.querySelector('.upcoming-services-widget');
        var body = container.querySelector('.upcoming-services-body');
        var arrow = container.querySelector('.upcoming-services-arrow');

        if (widget) widget.classList.toggle('is-open', !isOpen);
        if (body) body.style.display = isOpen ? 'none' : 'block';
        if (arrow) arrow.textContent = isOpen ? '▼' : '▲';
    },

    renderDashboard: function(data) {
        var content = document.getElementById('dashboard-content');
        if (!content) return;

        Studio.greeting(data.today);
        content.innerHTML = Studio.metrics(data) + Payments.dashboard(data.payments || []) + '\
            <div class="charts-row-wrapper">\
                <div class="charts-row">\
                    <div class="chart-card">\
                        <h3>Динамика доходов</h3>\
                        <canvas id="incomeChart"></canvas>\
                        <div id="incomeChartEmpty" class="chart-empty" style="display:none">Нет доходов за этот период</div>\
                    </div>\
                    <div class="chart-card">\
                        <h3>По платформам</h3>\
                        <div id="platform-table"></div>\
                    </div>\
                </div>\
            </div>\
            <div class="table-card-wrapper">\
                <div class="table-card">\
                    <h3>По типам пирсинга</h3>\
                    <table>\
                        <thead><tr><th>Тип пирсинга</th><th>Количество</th><th>Сумма</th></tr></thead>\
                        <tbody id="by-type-body"></tbody>\
                    </table>\
                </div>\
            </div>';

        var platformHtml = '<table><thead><tr><th>Платформа</th><th>Кол-во</th><th>Сумма</th></tr></thead><tbody>';
        (data.by_platform || []).forEach(function(item) {
            platformHtml += '<tr><td data-label="Платформа">' + (item.platform || 'Не указана') + '</td><td data-label="Кол-во">' + item.count + '</td><td data-label="Сумма">' + ws_globals.formatMoney(item.total) + '</td></tr>';
        });
        platformHtml += '</tbody></table>';
        document.getElementById('platform-table').innerHTML = data.by_platform?.length ? platformHtml : Studio.empty('Нет данных за период');

        var typeHtml = '';
        (data.by_piercing_type || []).forEach(function(item) {
            typeHtml += '<tr><td data-label="Тип">' + item.type + '</td><td data-label="Кол-во">' + item.count + '</td><td data-label="Сумма">' + ws_globals.formatMoney(item.total) + '</td></tr>';
        });
        document.getElementById('by-type-body').innerHTML = typeHtml || '<tr><td colspan="3">' + Studio.empty('Нет данных за период') + '</td></tr>';
        if (data.is_forecast) content.querySelector('.charts-row h3').textContent = 'Доходы · прогноз';
        Studio.animateIncome(content, Number(data.net_master_income));
    },

    renderChart: function(data, period) {
        var canvas = document.getElementById('incomeChart');
        if (!canvas) return;

        if (this.chartInstance) {
            this.chartInstance.destroy();
            this.chartInstance = null;
        }

        data = data || [];

        var empty = document.getElementById('incomeChartEmpty');
        if (!data.length) {
            canvas.style.display = 'none';
            if (empty) empty.style.display = '';
            return;
        }
        canvas.style.display = '';
        if (empty) empty.style.display = 'none';

        var isYear = period === 'year';

        // Если период задевает два месяца, одного номера дня в подписи мало
        var crossesMonths = !isYear && data.length > 1 &&
            String(data[0].label).slice(0, 7) !== String(data[data.length - 1].label).slice(0, 7);

        const crossesYears = isYear && data[0].label.slice(0, 4) !== data[data.length - 1].label.slice(0, 4);
        var labels = data.map(function(d) {
            return App.formatChartLabel(d.label, isYear, crossesMonths) + (crossesYears ? ' ' + d.label.slice(0, 4) : '');
        });
        var income = data.map(function(d) { return parseFloat(d.total_master_income) || 0; });
        var total = data.map(function(d) { return parseFloat(d.total_price) || 0; });
        var fullLabels = data.map(function(d) { return d.label; });

        // На одной-двух точках линия выглядит нелепо, столбцы понятнее
        var useBars = data.length <= 2;
        var pointRadius = data.length <= 10 ? 3 : 2;

        var theme = getComputedStyle(document.documentElement);
        function chartText() { return theme.getPropertyValue('--text-secondary').trim(); }
        function chartGrid() { return theme.getPropertyValue('--border').trim(); }

        function area(color) {
            return function(context) {
                const chart = context.chart;
                if (!chart.chartArea) return 'transparent';
                const gradient = chart.ctx.createLinearGradient(0, chart.chartArea.top, 0, chart.chartArea.bottom);
                gradient.addColorStop(0, color + '47');
                gradient.addColorStop(1, color + '02');
                return gradient;
            };
        }
        this.chartInstance = new Chart(canvas, {
            type: useBars ? 'bar' : 'line',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Доход мастера',
                    data: income,
                    borderColor: '#ca659f',
                    backgroundColor: useBars ? '#ca659f' : area('#ca659f'),
                    fill: !useBars,
                    // monotone не даёт кривой уходить ниже нуля между точками
                    cubicInterpolationMode: 'monotone',
                    tension: 0.3,
                    pointRadius: pointRadius,
                    pointHoverRadius: 5
                }, {
                    label: 'Общая сумма',
                    data: total,
                    borderColor: '#897cca',
                    backgroundColor: useBars ? '#897cca' : area('#897cca'),
                    fill: !useBars,
                    cubicInterpolationMode: 'monotone',
                    tension: 0.3,
                    pointRadius: pointRadius,
                    pointHoverRadius: 5
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: matchMedia('(prefers-reduced-motion: reduce)').matches ? false : {duration: 450},
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        labels: { color: chartText, usePointStyle: true, pointStyle: "circle", boxHeight: 7, padding: 14 }
                    },
                    tooltip: {
                        callbacks: {
                            // В подсказке — полная дата, на оси остаётся короткая
                            title: function(items) {
                                var raw = fullLabels[items[0].dataIndex];
                                return isYear ? raw : ws_globals.formatDate(raw);
                            },
                            label: function(item) {
                                return item.dataset.label + ': ' + ws_globals.formatMoney(item.parsed.y);
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        ticks: {
                            color: chartText,
                            autoSkip: true,
                            maxRotation: 0,
                            maxTicksLimit: isYear ? 12 : 16
                        },
                        grid: { color: chartGrid }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: { color: chartText },
                        grid: { color: chartGrid }
                    }
                }
            }
        });
    },

    monthsShort: ['янв', 'фев', 'мар', 'апр', 'май', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'],

    // 2026-08 -> "авг"; 2026-08-05 -> "5" либо "5 авг"
    formatChartLabel: function(label, isYear, withMonth) {
        if (!label) return '';
        var parts = String(label).split('-');

        if (isYear) {
            return this.monthsShort[parseInt(parts[1], 10) - 1] || label;
        }
        if (parts.length !== 3) return label;

        var day = String(parseInt(parts[2], 10));
        return withMonth ? day + ' ' + (this.monthsShort[parseInt(parts[1], 10) - 1] || '') : day;
    },

    showReportModal: function() {
        var modal = document.getElementById('report-modal');
        if (!modal) return;

        var today = new Date();
        var pad = function(n) { return String(n).padStart(2, '0'); };
        var todayStr = today.getFullYear() + '-' + pad(today.getMonth() + 1) + '-' + pad(today.getDate());
        var monthStart = today.getFullYear() + '-' + pad(today.getMonth() + 1) + '-01';

        document.getElementById('report-modal-content').innerHTML = '\
            <h2>Отчёт по доходам</h2>\
            <div class="form-row">\
                <div class="form-group">\
                    <label for="report-date-from">Дата с</label>\
                    <input type="date" id="report-date-from" value="' + monthStart + '" onchange="App.loadReportPreview()">\
                </div>\
                <div class="form-group">\
                    <label for="report-date-to">Дата по</label>\
                    <input type="date" id="report-date-to" value="' + todayStr + '" onchange="App.loadReportPreview()">\
                </div>\
            </div>\
            <div class="form-row">\
                <div class="form-group">\
                    <label for="report-status">Статус записей</label>\
                    <select id="report-status" onchange="App.loadReportPreview()">\
                        <option value="all" selected>Все</option>\
                        <option value="active">Активные</option>\
                        <option value="clarification">Уточнение</option>\
                        <option value="completed">Завершённые</option>\
                    </select>\
                </div>\
            </div>\
            <div class="report-preview" id="report-preview">\
                <div style="text-align:center;padding:20px;color:var(--text-secondary)">Загрузка...</div>\
            </div>\
            <div class="btn-group">\
                <button class="btn-cancel" onclick="App.hideReportModal()">Закрыть</button>\
                <button class="btn-save" id="report-export-btn" onclick="App.exportReport()">Скачать Excel</button>\
            </div>';

        modal.classList.add('active');
        this.loadReportPreview();
    },

    hideReportModal: function() {
        var modal = document.getElementById('report-modal');
        if (modal) modal.classList.remove('active');
    },

    // Одна и та же строка для предпросмотра и для выгрузки
    buildReportQuery: function() {
        var from = document.getElementById('report-date-from').value;
        var to = document.getElementById('report-date-to').value;
        var status = document.getElementById('report-status').value;

        if (!from || !to) {
            this.showNotify('Укажите начало и конец периода');
            return null;
        }
        if (from > to) {
            this.showNotify('Дата начала не может быть позже даты окончания');
            return null;
        }

        return '?date_from=' + from + '&date_to=' + to + '&status=' + status;
    },

    loadReportPreview: function() {
        var preview = document.getElementById('report-preview');
        if (!preview) return;

        var query = this.buildReportQuery();
        if (!query) {
            preview.innerHTML = '<div style="text-align:center;padding:20px;color:var(--text-secondary)">Укажите корректный период</div>';
            return;
        }

        var self = this;
        preview.innerHTML = '<div style="text-align:center;padding:20px;color:var(--text-secondary)">Загрузка...</div>';

        ws_globals.api.get('/reports/income' + query, function(res) {
            if (res.error) {
                preview.innerHTML = '<div style="text-align:center;padding:20px;color:var(--accent)">Не удалось получить данные</div>';
                return;
            }
            self.renderReportPreview(res.data);
        });
    },

    renderReportPreview: function(data) {
        var preview = document.getElementById('report-preview');
        if (!preview) return;

        var netColor = (data.net_master_income || 0) >= 0 ? 'var(--success)' : 'var(--accent)';
        var rangeText = ws_globals.formatDate(data.date_range.start) + ' — ' +
            ws_globals.formatDate(data.date_range.end) + ' (' + data.days_in_range + ' дн.)';

        var rows = [
            ['Записей', data.total_records],
            ['Общая сумма', ws_globals.formatMoney(data.total_price)],
            ['Доход мастера', ws_globals.formatMoney(data.total_master_income)],
            ['Расходы мастера', ws_globals.formatMoney(data.total_expenses)],
            ['Средний чек', ws_globals.formatMoney(data.avg_price_per_record)]
        ];

        var html = '\
            <div class="report-preview-range">' + rangeText + '</div>\
            <table class="report-preview-table">\
                <tbody>';

        rows.forEach(function(row) {
            html += '<tr><td>' + row[0] + '</td><td>' + row[1] + '</td></tr>';
        });

        html += '\
                    <tr class="report-preview-total">\
                        <td>Чистый доход мастера</td>\
                        <td style="color:' + netColor + '">' + ws_globals.formatMoney(data.net_master_income) + '</td>\
                    </tr>\
                </tbody>\
            </table>\
            <div class="report-preview-hint">В файле Excel три листа: «Сводка» (итоги, динамика' +
            (data.group_by === 'month' ? ' по месяцам' : ' по дням') + ', разбивки), «Записи» (детализация с фильтрами) и «Расходы».</div>';

        preview.innerHTML = html;
    },

    exportReport: function() {
        var query = this.buildReportQuery();
        if (!query) return;

        var btn = document.getElementById('report-export-btn');
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Готовим файл...';
        }

        ws_globals.api.download('/reports/income/export' + query, function(ok) {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Скачать Excel';
            }
            if (ok) App.showNotify('Отчёт выгружен', 'success');
        });
    },

    loadRecords: function(params) {
        var self = this;
        if (!params) params = {};
        if (!params.status) params.status = this.recordsStatusFilter || 'active';
        var request = this.recordsRequest = {};
        var query = '/records';
        var qs = [];
        if (params.date_from) qs.push('date_from=' + params.date_from);
        if (params.date_to) qs.push('date_to=' + params.date_to);
        if (params.search) qs.push('search=' + encodeURIComponent(params.search));
        if (params.status) qs.push('status=' + params.status);
        if (qs.length) query += '?' + qs.join('&');
        ws_globals.api.get(query, function(res) {
            if (res.error || request !== self.recordsRequest) return;
            self.renderRecords(res.data || []);
        });
    },

    toggleFilters: function() {
        var expanded = document.querySelector('.records-filters').classList.toggle('expanded');
        document.querySelector('.filter-toggle').setAttribute('aria-expanded', expanded);
    },

    applyFilters: function() {
        var params = {};
        var dateFrom = document.getElementById('filter-date-from').value;
        var dateTo = document.getElementById('filter-date-to').value;
        var search = document.getElementById('filter-search').value;
        if (dateFrom) params.date_from = dateFrom;
        if (dateTo) params.date_to = dateTo;
        if (search) params.search = search;
        const count = Object.keys(params).length;
        document.querySelector('.filter-toggle span').textContent = count ? ' · ' + count : '';
        if (document.querySelector('.records-filters.expanded')) this.toggleFilters();
        this.loadRecords(params);
    },

    resetFilters: function() {
        document.querySelector('.records-filters').reset();
        this.applyFilters();
    },

    switchRecordsTab: function(status) {
        this.recordsStatusFilter = status;
        document.querySelectorAll('.records-tab').forEach(function(tab) {
            tab.classList.toggle('active', tab.dataset.status === status);
        });
        this.applyFilters();
    },

    renderRecords: function(records) {
        var list = document.getElementById('records-body');
        if (!list) return;

        // Завершённые — свежие сверху (по убыванию даты).
        // Активные — сначала без даты, затем по возрастанию (ближайшие впереди).
        if (this.recordsStatusFilter !== 'active') {
            records.sort(function(a, b) {
                var aDate = a.record_date || '';
                var bDate = b.record_date || '';
                if (aDate !== bDate) return aDate < bDate ? 1 : -1;
                var aTime = a.record_time || '';
                var bTime = b.record_time || '';
                if (aTime !== bTime) return aTime < bTime ? 1 : -1;
                return 0;
            });
        } else {
            records.sort(function(a, b) {
                var aHasDate = a.record_date ? 1 : 0;
                var bHasDate = b.record_date ? 1 : 0;
                if (aHasDate !== bHasDate) {
                    return aHasDate - bHasDate;
                }
                if (a.record_date && b.record_date) {
                    if (a.record_date < b.record_date) return -1;
                    if (a.record_date > b.record_date) return 1;
                    var aTime = a.record_time || '';
                    var bTime = b.record_time || '';
                    if (aTime < bTime) return -1;
                    if (aTime > bTime) return 1;
                }
                return 0;
            });
        }

        list.innerHTML = Studio.recordGroups(records);
    },

    showRecordForm: function(recordId, recordData) {
        var self = this;
        ws_globals.api.get('/pricing-periods', function(res) {
            if (!res.error) self.buildRecordForm(recordId, recordData, res.data || []);
        });
    },

    buildRecordForm: function(recordId, recordData, periods) {
        var self = this;
        var modal = document.getElementById('record-modal');
        if (!modal) return;
        var formContent = document.getElementById('record-form-content');

        ws_globals.api.get('/piercing-types', function(typesRes) {
            ws_globals.api.get('/platforms', function(platRes) {
                ws_globals.api.get('/gift-certificates', function(giftRes) {
                var types = typesRes.data || [];
                var platforms = platRes.data || [];

                // Какие типы уже выбраны — нужно при редактировании
                var selectedPiercingIds = {};
                if (recordData && recordData.items) {
                    recordData.items.forEach(function(item) {
                        selectedPiercingIds[item.piercing_type_id] = item.quantity || 1;
                    });
                }

                var piercingHtml = '';
                types.forEach(function(t) {
                    var price = t.default_price || 0;
                    var checked = selectedPiercingIds[t.id] ? ' checked' : '';
                    var qtyValue = selectedPiercingIds[t.id] || 1;
                    var qtyDisabled = selectedPiercingIds[t.id] ? '' : ' disabled';
                    piercingHtml += `
                        <div class="piercing-item">
                            <label>
                                <input type="checkbox" name="piercing" value="${t.id}" data-price="${price}"${checked}>
                                <span>${self.escapeHtml(t.name)}</span>
                                <span class="piercing-price">${ws_globals.formatMoney(price)}</span>
                            </label>
                            <div class="quantity-stepper">
                                <button type="button" aria-label="Уменьшить количество" data-step="-1">−</button>
                                <input type="number" aria-label="Количество" inputmode="numeric" class="piercing-qty" required value="${qtyValue}" min="1" max="99" data-type-id="${t.id}"${qtyDisabled}>
                                <button type="button" aria-label="Увеличить количество" data-step="1">+</button>
                            </div>
                        </div>`;
                });

                var platformHtml = '<option value="">Не выбрана</option>';
                platforms.forEach(function(p) {
                    var selected = (recordData && recordData.platform_id == p.id) ? ' selected' : '';
                    platformHtml += '<option value="' + p.id + '"' + selected + '>' + self.escapeHtml(p.name) + '</option>';
                });

                const original = recordData || {};
                const spentGift = original.gift_certificate_state === 'spent';
                const cancelledGift = original.status === 'cancelled';
                const ownGiftId = Number(original.gift_certificate_id || 0);
                if (giftRes.error && original.gift_certificate_state === 'reserved') {
                    self.showNotify('Не удалось загрузить остаток сертификата. Откройте запись заново.');
                    return;
                }
                const giftRows = giftRes.error ? [] : (giftRes.data || []);
                const dateVal = original.record_date || '';
                const expanded = original.description || original.platform_user || original.platform_id;
                formContent.innerHTML = `
                    <h2>${recordId ? 'Редактировать запись' : 'Новая запись'}</h2>
                    <div class="form-group">
                        <label for="f-client-name">Имя клиента</label>
                        <input type="text" id="f-client-name" placeholder="Имя" autocomplete="off" required>
                    </div>
                    <div class="form-row visit-date-fields">
                        <div class="form-group">
                            <label for="f-date">Дата</label>
                            <input type="date" id="f-date">
                        </div>
                        <div class="form-group">
                            <label for="f-time">Время</label>
                            <input type="time" id="f-time">
                        </div>
                    </div>
                    <div class="date-shortcuts">
                        <button data-day="0">Сегодня</button>
                        <button data-day="1">Завтра</button>
                        <button data-day="">Без даты</button>
                    </div>
                    <div class="form-group">
                        <label for="f-consent">Согласие родителя</label>
                        <select id="f-consent">
                            <option value="">Не указано</option>
                            ${Object.entries(Studio.consentOptions).map(([key, [title]]) => `<option value="${key}">${title}</option>`).join('')}
                        </select>
                    </div>
                    <details class="record-extra" ${expanded || !matchMedia('(max-width: 700px)').matches ? 'open' : ''}>
                        <summary>Платформа и описание</summary>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="f-platform">Платформа</label>
                                <select id="f-platform">${platformHtml}</select>
                            </div>
                            <div class="form-group">
                                <label for="f-platform-user">Имя пользователя</label>
                                <input type="text" id="f-platform-user" placeholder="@username" autocapitalize="off">
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="f-description">Описание</label>
                            <textarea id="f-description" placeholder="Комментарий к записи" rows="2"></textarea>
                        </div>
                    </details>
                    <div class="form-group">
                        <h3 class="service-heading">Виды пирсинга <span></span></h3>
                        ${types.length > 5 ? '<input type="search" class="service-search" placeholder="Найти услугу" aria-label="Найти услугу">' : ''}
                        <div class="piercing-items-list">${piercingHtml || 'Сначала добавьте услугу в разделе «Управление»'}</div>
                    </div>
                    <div class="form-group">
                        <label for="f-gift-certificate">Оплата сертификатом</label>
                        <select id="f-gift-certificate"><option value="">Без сертификата</option></select>
                        <p id="f-gift-info" class="gc-muted"></p>
                    </div>
                    <div class="payment-box"></div>
                    <div class="btn-group">
                        <button class="btn-cancel" onclick="App.closeRecordForm()">Отмена</button>
                        <button class="btn-save" onclick="App.saveRecord(${Number(recordId) || 'null'})">Сохранить</button>
                    </div>`;

                document.getElementById('f-client-name').value = original.client_name || '';
                document.getElementById('f-date').value = dateVal;
                document.getElementById('f-time').value = (original.record_time || '').slice(0, 5);
                document.getElementById('f-platform-user').value = original.platform_user || '';
                document.getElementById('f-description').value = original.description || '';
                document.getElementById('f-consent').value = original.parent_consent || '';
                Studio.bindRecordForm(formContent);
                modal.classList.add('active');

                formContent.scrollTop = 0;
                // При изменении только оплаты сохраняем исходные цены, скидку и доход.
                formContent.original = recordData || null;
                formContent.sameServices = function() {
                    if (!recordData || document.getElementById('f-date').value !== dateVal) return false;
                    var checked = formContent.querySelectorAll('input[name="piercing"]:checked');
                    return checked.length === recordData.items.length && Array.from(checked).every(function(cb) {
                        return Number(selectedPiercingIds[cb.value]) === Number(cb.closest('.piercing-item').querySelector('.piercing-qty').value);
                    });
                };
                const giftSelect = document.getElementById('f-gift-certificate');
                const giftInfo = document.getElementById('f-gift-info');
                const giftMap = new Map();
                giftRows.forEach(function(row) {
                    const id = Number(row.id);
                    if ((row.status !== 'issued' || row.reconciliation_required) && id !== ownGiftId) return;
                    if (Payments.cents(row.available_amount) <= 0 && id !== ownGiftId) return;
                    giftMap.set(id,row);
                    const option = document.createElement('option');
                    option.value = String(id);
                    const own = id===ownGiftId && original.gift_certificate_state==='reserved';
                    const usable = own ? Payments.cents(row.remaining_amount) : Payments.cents(row.available_amount);
                    option.textContent = '№'+id+' · '+(row.recipient||'Без получателя')+' · '+Payments.money(usable)+(own?' для этой записи':' доступно')+' · …'+row.code_suffix;
                    giftSelect.append(option);
                });
                if (ownGiftId && !giftMap.has(ownGiftId)) {
                    const option = document.createElement('option');
                    option.value=String(ownGiftId);
                    option.textContent='Сертификат №'+ownGiftId+' · '+(spentGift?'списан':cancelledGift?'резерв снят':'недоступен');
                    giftSelect.append(option);
                }
                giftSelect.value=ownGiftId?String(ownGiftId):'';
                giftSelect.disabled=spentGift||cancelledGift;
                const coverage = function(price) {
                    if (spentGift) return Payments.cents(original.gift_certificate_covered_amount);
                    if (cancelledGift || !giftSelect.value) return 0;
                    const id=Number(giftSelect.value), row=giftMap.get(id);
                    if (!row || row.status!=='issued' || row.reconciliation_required) return 0;
                    const own=id===ownGiftId && original.gift_certificate_state==='reserved'?Payments.cents(original.gift_certificate_covered_amount):0;
                    if (own && formContent.sameServices()) return own;
                    return Math.min(price,Payments.cents(own?row.remaining_amount:row.available_amount));
                };
                const totalForForm = function() {
                    if (formContent.sameServices()) return Payments.cents(recordData.total_price);
                    var date = document.getElementById('f-date').value;
                    var period = periods.find(p => date && p.start_date <= date && (!p.end_date || p.end_date >= date));
                    var cents = 0;
                    formContent.querySelectorAll('input[name="piercing"]:checked').forEach(function(cb) {
                        var qty = cb.closest('.piercing-item').querySelector('.piercing-qty').value;
                        cents += Payments.cents(cb.dataset.price) * Math.max(1, parseInt(qty) || 1);
                    });
                    return Math.round(cents * (10000 - Payments.cents(period && period.discount_percent)) / 10000);
                };
                formContent.giftSelection = function() {
                    const id=giftSelect.value?Number(giftSelect.value):null;
                    if (spentGift || cancelledGift) return {valid:true,id:id,expected:null};
                    if (!id) return {valid:true,id:null,expected:null};
                    const row=giftMap.get(id), date=document.getElementById('f-date').value;
                    const amount=coverage(totalForForm());
                    if (!row || row.status!=='issued' || row.reconciliation_required || (date && date>row.expires_on) || amount<=0) {
                        return {valid:false,id:id,expected:null};
                    }
                    return {valid:true,id:id,expected:(amount/100).toFixed(2)};
                };
                Payments.mount(formContent.querySelector('.payment-box'), original,totalForForm,coverage);
                const refreshGift = function() {
                    const selected=formContent.giftSelection();
                    const amount=coverage(totalForForm());
                    if (spentGift) giftInfo.textContent='Сертификат уже списан. Дата, услуги и оплата зафиксированы.';
                    else if (cancelledGift) giftInfo.textContent=ownGiftId?'Резерв снят. При восстановлении проверится доступность сертификата.':'';
                    else if (!selected.id) giftInfo.textContent=giftRes.error?'Реестр сертификатов недоступен.':'';
                    else if (!selected.valid) giftInfo.textContent='Сертификат недоступен, просрочен или дата визита позже срока. Выберите другой или снимите резерв.';
                    else {
                        const unused=Math.max(0,Payments.cents(giftMap.get(selected.id).remaining_amount)-amount);
                        giftInfo.textContent='Сертификат зарезервируется целиком. Покрытие '+Payments.money(amount)+'; доплата '+Payments.money(Math.max(0,totalForForm()-amount))+'. При завершении код закроется.'+
                            (unused?' Неиспользованная сумма '+Payments.money(unused)+' сохранится в истории.':'');
                    }
                    formContent.querySelector('.payment-box').refreshPayments();
                };
                formContent.oninput=refreshGift;
                giftSelect.addEventListener('change',refreshGift);
                if(spentGift){
                    document.getElementById('f-date').disabled=true;
                    formContent.querySelectorAll('.date-shortcuts button,.piercing-items-list input,.piercing-items-list button').forEach(e=>e.disabled=true);
                    formContent.querySelector('.payment-box').inert=true;
                }
                refreshGift();

                // Поле количества активно только у отмеченных типов
                document.querySelectorAll('.piercing-items-list input[type="checkbox"]').forEach(function(cb) {
                    cb.addEventListener('change', function() {
                        var qty = document.querySelector('.piercing-qty[data-type-id="' + this.value + '"]');
                        if (qty) qty.disabled = spentGift || !this.checked;
                    });
                });
                });
            });
        });
    },

    closeRecordForm: function() {
        document.getElementById('record-modal').classList.remove('active');
    },

    saveRecord: function(recordId) {
        var clientName = document.getElementById('f-client-name').value;
        var description = document.getElementById('f-description').value;
        var recordDate = document.getElementById('f-date').value;
        var recordTime = document.getElementById('f-time').value;
        var platformId = document.getElementById('f-platform').value;
        var platformUser = document.getElementById('f-platform-user').value;

        var items = [];
        document.querySelectorAll('input[name="piercing"]:checked').forEach(function(cb) {
            var qtyInput = document.querySelector('.piercing-qty[data-type-id="' + cb.value + '"]');
            var qty = qtyInput ? parseInt(qtyInput.value) || 1 : 1;
            items.push({piercing_type_id: parseInt(cb.value), quantity: qty});
        });

        if (!clientName.trim()) {
            document.getElementById('f-client-name').focus();
            this.showNotify('Введите имя клиента');
            return;
        }
        if (!items.length) {
            document.querySelector('.service-heading').scrollIntoView({block:'center'});
            this.showNotify('Выберите хотя бы один вид пирсинга');
            return;
        }

        var form = document.getElementById('record-form-content');
        for (const input of form.querySelectorAll('.piercing-qty:enabled')) {
            if (!input.reportValidity()) return;
        }
        const gift = form.giftSelection ? form.giftSelection() : {valid:true,id:null,expected:null};
        if (!gift.valid) { this.showNotify('Проверьте доступность и срок сертификата'); return; }
        var payments = form.querySelector('.payment-box').readPayments();
        if (!payments) return;
        // Есть дата и время — активная, иначе на уточнении
        var status = (recordDate && recordTime) ? 'active' : 'clarification';

        var data = {
            client_name: clientName,
            parent_consent: document.getElementById('f-consent').value || null,
            description: description || null,
            record_date: recordDate || null,
            record_time: recordTime || null,
            platform_id: platformId ? parseInt(platformId) : null,
            platform_user: platformUser || null,
            items: items,
            status: status,
            gift_certificate_id: gift.id,
            gift_certificate_expected_amount: gift.expected
        };

        var self = this;
        Object.assign(data, payments);
        if (form.sameServices()) delete data.items;
        if (['completed', 'cancelled'].includes(form.original?.status)) data.status = form.original.status;
        var method = recordId ? 'put' : 'post';
        var url = recordId ? '/records/' + recordId : '/records';
        const save = form.querySelector('.btn-save');
        save.disabled = true;
        ws_globals.api[method](url, data, function(res) {
            save.disabled = false;
            if (!res.error) {
                self.closeRecordForm();
                if (self.currentPage === 'records') self.applyFilters();
                if (self.currentPage === 'dashboard') self.loadDashboard();
                self.showNotify(recordId ? 'Запись обновлена' : 'Запись создана', 'success');
            }
        });
    },

    editRecord: function(id) {
        var self = this;
        ws_globals.api.get('/records/' + id, function(res) {
            if (res.error) return;
            self.showRecordForm(id, res.data);
        });
    },

    deleteRecord: function(id) {
        var self = this;
        App.showConfirmModal('Удалить запись навсегда? Чтобы отменить визит, откройте запись и нажмите «Отменить запись».', function() {
            ws_globals.api.del('/records/' + id, function(res) {
                if (!res.error) {
                    self.applyFilters();
                } else {
                    App.showNotify('Ошибка при удалении записи');
                }
            });
        });
    },

    showRecordDetail: function(id) {
        ws_globals.api.get('/records/' + id, res => {
            if (res.error) return;
            this.renderRecordDetail(res.data);
        });
    },

    renderRecordDetail: function(r) {
        const modal = document.getElementById('record-detail-modal');
        const content = document.getElementById('record-detail-content');
        if (!content) return;

        const done = r.status === 'completed';
        const cancelled = r.status === 'cancelled';
        const status = {active: 'Активная', clarification: 'На уточнении', completed: 'Завершена', cancelled: 'Отменена'};
        const name = r.client_name || 'Без имени';
        const initials = name.trim().split(/\s+/).slice(0, 2).map(word => word.charAt(0)).join('').toUpperCase();
        const contact = [r.platform_name, r.platform_user].filter(Boolean).join(' · ');
        const date = r.record_date ? new Date(r.record_date + 'T12:00:00').toLocaleDateString('ru-RU', {
            day: 'numeric', month: 'long', year: 'numeric'
        }) : 'Дата не указана';
        const time = r.record_time ? r.record_time.slice(0, 5) : 'Время не указано';
        const total = Payments.cents(r.total_price);
        const advance = Payments.cents(r.prepayment);
        const covered = Payments.cents(r.gift_certificate_covered_amount);
        const spentGift = r.gift_certificate_state === 'spent';
        const balance = Math.max(0,total - covered - (r.prepayment_status === 'refunded' ? 0 : advance));
        const second = Payments.cents(r.second_payment_amount);
        const row = (title, cents) => `<div class="visit-row"><span>${this.escapeHtml(title)}</span><b>${Payments.money(cents)}</b></div>`;
        let subtotal = 0;
        const services = (r.items || []).map(item => {
            const qty = Number(item.quantity) || 1;
            const amount = Payments.cents(item.price_snapshot) * qty;
            subtotal += amount;
            return row(item.piercing_type_name + (qty > 1 ? ' × ' + qty : ''), amount);
        }).join('');
        const parts = [];
        if (covered) parts.push(row('Сертификат №'+r.gift_certificate_id+(spentGift?' · списано':' · резерв'),covered));
        else if(r.gift_certificate_state==='released')parts.push('<p class="gc-muted">Резерв сертификата снят</p>');
        if (advance) parts.push(row('Предоплата · ' + Payments.methods[r.prepayment_method], advance));
        if (advance && r.status === 'cancelled') parts.push(`<div class="refund-label ${r.prepayment_status || ''}">${Payments.policyLabel(r)}</div>`);
        if (!cancelled && balance && (r.payment_method || done)) {
            const prefix = done ? '' : 'План · ';
            parts.push(row(prefix + (Payments.methods[r.payment_method] || 'Способ не указан'), balance - second));
            if (second) parts.push(row(prefix + Payments.methods[r.second_payment_method], second));
        }

        content.oninput = null;
        content.innerHTML = `
            <header class="visit-heading">
                <span class="client-status client-status--${r.status}">${status[r.status]}</span>
                <button class="visit-close" aria-label="Закрыть" onclick="App.closeRecordDetail()">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M6 18L18 6"/></svg>
                </button>
            </header>
            <div class="visit-client">
                <span aria-hidden="true">${this.escapeHtml(initials)}</span>
                <div><h2 id="visit-title">${this.escapeHtml(name)}</h2>${contact ? `<small>${this.escapeHtml(contact)}</small>` : ''}${Studio.certificateBadge(r)}</div>
            </div>
            <div class="visit-time">
                <span><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4m8-4v4M3 10h18"/></svg>${date}</span>
                <span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>${time}</span>
            </div>
            <div class="visit-consent">
                <span>Согласие родителя</span><strong>${Studio.consentOptions[r.parent_consent]?.[0] || 'Не указано'}</strong>
            </div>
            ${r.description ? `<p class="visit-note">${this.escapeHtml(r.description)}</p>` : ''}
            <section class="visit-services">
                <h3>Услуги</h3>
                ${services || 'Нет услуг'}
                ${subtotal > total ? row('Скидка', total - subtotal) : ''}
            </section>
            <section class="visit-payment">
                ${row('Стоимость услуг', total)}
                ${parts.join('')}
                <div class="visit-total">${cancelled
                    ? row('Удержано', r.prepayment_status === 'non_refundable' ? advance : 0)
                    : row(done || !balance ? 'Оплачено' : 'К оплате', done || !balance ? total : balance)}</div>
                ${cancelled && advance ? '<button class="visit-refund">Изменить статус предоплаты</button>' : ''}
            </section>
            ${cancelled ? '' : `<div class="visit-income">${row('Доход мастера', Math.max(0,Payments.cents(r.total_master_income)-covered))}</div>`}
            ${r.gift_certificate_reconciliation_required?'<p class="gc-note">Сертификат требует сверки истории или резервов. Новое погашение недоступно.</p>':''}
            <div class="visit-transitions">
                ${cancelled || spentGift ? '' : '<button class="visit-cancel">Отменить запись</button>'}
                ${cancelled ? '<button class="visit-reopen">Вернуть в активные</button>' : ''}
            </div>
            <footer class="btn-group">
                <button class="btn-cancel visit-edit">${this.icons.edit} Редактировать</button>
                ${spentGift || r.gift_certificate_reconciliation_required || (cancelled && r.gift_certificate_state==='released') ? '' : `<button class="btn-save visit-next">${done ? 'Вернуть в активные' : 'Завершить запись'}</button>`}
            </footer>`;
        if (cancelled) {
            content.querySelector('.visit-reopen').onclick = () => this.setRecordStatus(r.id, 'active');
            if (advance) content.querySelector('.visit-refund').onclick = () => this.showCancellation(r);
        } else if (!spentGift) {
            content.querySelector('.visit-cancel').onclick = () => this.showCancellation(r);
        }
        content.querySelector('.visit-edit').onclick = () => {
            this.closeRecordDetail();
            this.showRecordForm(r.id, r);
        };
        const visitNext=content.querySelector('.visit-next');
        if (visitNext) visitNext.onclick = () => {
            if (done) this.setRecordStatus(r.id, 'active');
            else this.showCheckout(r);
        };
        modal.classList.add('active');
        content.onkeydown = event => {
            if (event.key === 'Escape') this.closeRecordDetail();
        };
        content.scrollTop = 0;
        content.focus({preventScroll: true});
    },

    showCancellation: function(r) {
        const content = document.getElementById('record-detail-content');
        const editing = r.status === 'cancelled';
        const amount = Payments.cents(r.prepayment);
        const choices = [
            ['refundable', 'Возвратная', 'Предоплата возвращается клиенту'],
            ['non_refundable', 'Невозвратная', 'Предоплата остаётся у мастера']
        ];
        content.innerHTML = `
            <h2 id="visit-title">${editing ? 'Статус предоплаты' : 'Отменить запись?'}</h2>
            <p class="cancel-client">${this.escapeHtml(r.client_name)} · ${r.record_date ? ws_globals.formatDate(r.record_date) : 'Без даты'} ${r.record_time?.slice(0,5) || ''}</p>
            ${amount ? `<div class="pay-line">Предоплата · ${Payments.methods[r.prepayment_method]} <strong>${Payments.money(amount)}</strong></div>
                <div class="refund-choices">${choices.map(([value, title, info]) => `
                    <label><input type="radio" name="refund" value="${value}" ${value === r.prepayment_status ? 'checked' : ''}>
                        <span><b>${title}</b><small>${info}</small></span></label>`).join('')}</div>
                <p class="cancel-note">Отметка меняет только учёт. Деньги автоматически не переводятся.</p>`
                : '<p class="cancel-note">Предоплаты нет. Запись можно будет восстановить из вкладки «Отменённые».</p>'}
            <footer class="btn-group">
                <button class="btn-cancel">Назад</button>
                <button class="btn-save">${editing ? 'Сохранить' : 'Отменить запись'}</button>
            </footer>`;
        const selected = () => content.querySelector('[name=refund]:checked')?.value;
        const save = content.querySelector('.btn-save');
        save.disabled = !!amount && !selected();
        content.oninput = () => { save.disabled = false; };
        content.querySelector('.btn-cancel').onclick = () => this.renderRecordDetail(r);
        save.onclick = () => this.setRecordStatus(r.id, 'cancelled', {prepayment_status: selected() || null});
        content.scrollTop = 0;
        content.focus({preventScroll:true});
    },

    showCheckout: function(r) {
        const content = document.getElementById('record-detail-content');
        const covered=Payments.cents(r.gift_certificate_covered_amount);
        const unused=Math.max(0,Payments.cents(r.gift_certificate_nominal)-covered);
        content.innerHTML = `
            <h2 id="visit-title">Завершение записи</h2>
            <div class="payment-box" data-checkout="true"></div>
            ${covered?'<p class="gc-note">После подтверждения сертификат закроется; повторное использование недоступно. '+(unused?'Неиспользованная сумма '+Payments.money(unused)+' сохранится в истории.':'')+'</p>':''}
            <footer class="btn-group">
                <button class="btn-cancel">Назад</button>
                <button class="btn-save">Подтвердить</button>
            </footer>`;
        Payments.mount(content.querySelector('.payment-box'), r, () => Payments.cents(r.total_price));
        content.querySelector('.btn-cancel').onclick = () => this.renderRecordDetail(r);
        content.querySelector('.btn-save').onclick = () => this.setRecordStatus(r.id, 'completed');
        content.scrollTop = 0;
        content.focus({preventScroll: true});
    },

    setRecordStatus: function(id, newStatus, extra = {}) {
        var self = this;
        var data = {status: newStatus, ...extra};
        if (newStatus === 'completed') {
            var payments = document.querySelector('#record-detail-content .payment-box').readPayments();
            if (!payments) return;
            Object.assign(data, payments);
        }
        const content = document.getElementById('record-detail-content');
        content.inert = true;
        ws_globals.api.put('/records/' + id, data, function(res) {
            content.inert = false;
            if (!res.error && content.isConnected) {
                self.closeRecordDetail();
                self.applyFilters();
                const messages = {active: 'Запись возвращена в активные', completed: 'Запись завершена',
                    cancelled: self.recordsStatusFilter === 'cancelled' ? 'Статус предоплаты обновлён' : 'Запись отменена'};
                App.showNotify(messages[newStatus], 'success');
            }
        });
    },

    closeRecordDetail: function() {
        var modal = document.getElementById('record-detail-modal');
        if (modal) modal.classList.remove('active');
    },

    switchAdminTab: function(tab) {
        var self = this;
        document.querySelectorAll('.admin-tab').forEach(function(t) {
            t.classList.toggle('active', t.dataset.tab === tab);
        });

        var content = document.getElementById('admin-content');
        if (!content) return;
        content.innerHTML = '<div style="text-align:center;padding:40px;color:var(--text-secondary)">Загрузка...</div>';

        fetch('/app/views/tabs/' + tab + '.php' + this.buildQuery())
            .then(function(r) { return r.text(); })
            .then(function(html) {
                if (document.querySelector('.admin-tab.active')?.dataset.tab !== tab) return;
                content.innerHTML = html;
                switch (tab) {
                    case 'piercing': self.loadPiercingTypes(); break;
                    case 'platforms': self.loadPlatforms(); break;
                    case 'settings': self.loadSettings(); break;
                    case 'expenses': self.loadExpenses(); break;
                }
            })
            .catch(function() {
                content.innerHTML = '<div style="text-align:center;padding:40px;color:var(--accent)">Ошибка загрузки</div>';
                App.showNotify('Ошибка загрузки вкладки');
            });
    },

    loadPiercingTypes: function() {
        var self = this;
        ws_globals.api.get('/piercing-types', function(res) {
            if (res.error) return;
            if (document.querySelector('.admin-tab.active')?.dataset.tab === 'piercing') self.renderPiercingTypes(res.data || []);
        });
    },

    renderPiercingTypes: function(types) {
        var content = document.getElementById('admin-content');
        if (!content) return;

        content.innerHTML = Studio.catalog(types, 'PiercingType');
    },

    showPiercingTypeModal: function(editData) {
        var modal = document.getElementById('piercing-type-modal');
        if (!modal) return;

        var title = document.getElementById('piercing-modal-title');
        var nameInput = document.getElementById('f-pt-name');
        var descInput = document.getElementById('f-pt-description');
        var priceInput = document.getElementById('f-pt-price');

        if (editData) {
            title.textContent = 'Редактировать тип пирсинга';
            nameInput.value = editData.name || '';
            descInput.value = editData.description || '';
            priceInput.value = editData.default_price || 0;
            modal.dataset.editId = editData.id;
        } else {
            title.textContent = 'Добавить тип пирсинга';
            nameInput.value = '';
            descInput.value = '';
            priceInput.value = '';
            delete modal.dataset.editId;
        }

        modal.classList.add('active');
    },

    closePiercingTypeModal: function() {
        document.getElementById('piercing-type-modal').classList.remove('active');
    },

    savePiercingType: function() {
        var name = document.getElementById('f-pt-name').value.trim();
        var description = document.getElementById('f-pt-description').value.trim();
        var price = parseFloat(document.getElementById('f-pt-price').value) || 0;

        if (!name) {
            alert('Введите название типа пирсинга');
            return;
        }

        var modal = document.getElementById('piercing-type-modal');
        var editId = modal.dataset.editId;
        var self = this;

        if (editId) {
            ws_globals.api.put('/piercing-types/' + editId, {
                name: name,
                description: description || null,
                default_price: price
            }, function(res) {
                if (!res.error) {
                    self.closePiercingTypeModal();
                    self.loadPiercingTypes();
                }
            });
        } else {
            ws_globals.api.post('/piercing-types', {
                name: name,
                description: description || null,
                default_price: price
            }, function(res) {
                if (!res.error) {
                    self.closePiercingTypeModal();
                    self.loadPiercingTypes();
                }
            });
        }
    },

    editPiercingType: function(id) {
        var self = this;
        ws_globals.api.get('/piercing-types', function(res) {
            if (res.error) return;
            var types = res.data || [];
            var found = null;
            for (var i = 0; i < types.length; i++) {
                if (types[i].id === id) {
                    found = types[i];
                    break;
                }
            }
            if (found) {
                self.showPiercingTypeModal(found);
            }
        });
    },

    deletePiercingType: function(id) {
        var self = this;
        App.showConfirmModal('Удалить этот вид пирсинга?', function() {
            ws_globals.api.del('/piercing-types/' + id, function(res) {
                if (!res.error) {
                    self.loadPiercingTypes();
                } else {
                    App.showNotify('Ошибка при удалении');
                }
            });
        });
    },

    loadPlatforms: function() {
        var self = this;
        ws_globals.api.get('/platforms', function(res) {
            if (res.error) return;
            if (document.querySelector('.admin-tab.active')?.dataset.tab === 'platforms') self.renderPlatforms(res.data || []);
        });
    },

    renderPlatforms: function(platforms) {
        var content = document.getElementById('admin-content');
        if (!content) return;

        content.innerHTML = Studio.catalog(platforms, 'Platform');
    },

    showPlatformModal: function(editData) {
        var modal = document.getElementById('platform-modal');
        if (!modal) return;

        var title = document.getElementById('platform-modal-title');
        var nameInput = document.getElementById('f-platform-name');

        if (editData) {
            title.textContent = 'Редактировать платформу';
            nameInput.value = editData.name || '';
            modal.dataset.editId = editData.id;
        } else {
            title.textContent = 'Добавить платформу';
            nameInput.value = '';
            delete modal.dataset.editId;
        }

        modal.classList.add('active');
    },

    closePlatformModal: function() {
        document.getElementById('platform-modal').classList.remove('active');
    },

    savePlatform: function() {
        var name = document.getElementById('f-platform-name').value.trim();
        if (!name) {
            alert('Введите название платформы');
            return;
        }

        var modal = document.getElementById('platform-modal');
        var editId = modal.dataset.editId;
        var self = this;

        if (editId) {
            ws_globals.api.put('/platforms/' + editId, {name: name}, function(res) {
                if (!res.error) {
                    self.closePlatformModal();
                    self.loadPlatforms();
                }
            });
        } else {
            ws_globals.api.post('/platforms', {name: name}, function(res) {
                if (!res.error) {
                    self.closePlatformModal();
                    self.loadPlatforms();
                }
            });
        }
    },

    editPlatform: function(id) {
        var self = this;
        ws_globals.api.get('/platforms', function(res) {
            if (res.error) return;
            var platforms = res.data || [];
            var found = null;
            for (var i = 0; i < platforms.length; i++) {
                if (platforms[i].id === id) {
                    found = platforms[i];
                    break;
                }
            }
            if (found) {
                self.showPlatformModal(found);
            }
        });
    },

    deletePlatform: function(id) {
        var self = this;
        App.showConfirmModal('Удалить эту платформу?', function() {
            ws_globals.api.del('/platforms/' + id, function(res) {
                if (!res.error) {
                    self.loadPlatforms();
                } else {
                    App.showNotify('Ошибка при удалении платформы');
                }
            });
        });
    },

    showPeriodModal: function(editData) {
        var modal = document.getElementById('period-modal');
        if (!modal) return;

        var title = document.getElementById('period-modal-title');
        var startInput = document.getElementById('f-period-start');
        var endInput = document.getElementById('f-period-end');
        var discountInput = document.getElementById('f-period-discount');
        if (editData) {
            title.textContent = 'Редактировать период цен';
            startInput.value = editData.start_date || '';
            endInput.value = editData.end_date || '';
            discountInput.value = editData.discount_percent || 0;
            modal.dataset.editId = editData.id;
        } else {
            title.textContent = 'Добавить период цен';
            startInput.value = new Date().toISOString().split('T')[0];
            endInput.value = '';
            discountInput.value = 0;
            delete modal.dataset.editId;
        }

        modal.classList.add('active');
    },

    closePeriodModal: function() {
        document.getElementById('period-modal').classList.remove('active');
    },

    savePeriod: function() {
        var startDate = document.getElementById('f-period-start').value;
        var endDate = document.getElementById('f-period-end').value;
        var discount = parseFloat(document.getElementById('f-period-discount').value) || 0;

        if (!startDate) {
            alert('Введите дату начала');
            return;
        }

        var modal = document.getElementById('period-modal');
        var editId = modal.dataset.editId;
        var self = this;

        var data = {
            start_date: startDate,
            end_date: endDate || null,
            discount_percent: discount
        };

        if (editId) {
            ws_globals.api.put('/pricing-periods/' + editId, data, function(res) {
                if (!res.error) {
                    self.closePeriodModal();
                    self.loadSettings();
                }
            });
        } else {
            ws_globals.api.post('/pricing-periods', data, function(res) {
                if (!res.error) {
                    self.closePeriodModal();
                    self.loadSettings();
                }
            });
        }
    },

    editPeriod: function(id) {
        var self = this;
        ws_globals.api.get('/pricing-periods', function(res) {
            if (res.error) return;
            var periods = res.data || [];
            var found = null;
            for (var i = 0; i < periods.length; i++) {
                if (periods[i].id === id) {
                    found = periods[i];
                    break;
                }
            }
            if (found) {
                self.showPeriodModal(found);
            }
        });
    },

    editPeriodPrices: function(periodId) {
        var self = this;
        ws_globals.api.get('/pricing-periods/' + periodId + '/items', function(res) {
            if (res.error) return;
            self.showPricesForm(periodId, res.data || []);
        });
    },

    showPricesForm: function(periodId, items) {
        var modal = document.getElementById('record-modal');
        if (!modal) {
            modal = document.createElement('div');
            modal.className = 'modal-overlay';
            modal.id = 'record-modal';
            modal.innerHTML = '<div class="modal" id="prices-form-content"></div>';
            document.body.appendChild(modal);
        }

        var formContent = document.getElementById('prices-form-content') || document.getElementById('record-form-content');

        var html = '<h2>Цены периода</h2>';
        html += '<div style="max-height:400px;overflow-y:auto">';

        items.forEach(function(item) {
            html += '\
                <div class="form-row" style="margin-bottom:8px">\
                    <div style="display:flex;align-items:center;padding:8px 0;color:var(--text-primary)">' + item.piercing_type_name + '</div>\
                    <div class="form-group" style="margin:0">\
                        <input type="number" class="price-input" data-id="' + item.id + '" data-ptid="' + item.piercing_type_id + '" \
                               value="' + item.price + '" placeholder="Цена" step="100" style="width:120px">\
                    </div>\
                </div>';
        });

        html += '</div>\
            <div class="btn-group">\
                <button class="btn-cancel" onclick="App.closeRecordForm()">Отмена</button>\
                <button class="btn-save" onclick="App.savePeriodPrices(' + periodId + ')">Сохранить</button>\
            </div>';

        formContent.innerHTML = html;
        modal.classList.add('active');
    },

    savePeriodPrices: function(periodId) {
        var items = [];
        document.querySelectorAll('.price-input').forEach(function(input) {
            var ptid = parseInt(input.dataset.ptid);
            items.push({
                piercing_type_id: ptid,
                price: parseFloat(input.value) || 0
            });
        });

        var self = this;
        ws_globals.api.post('/pricing-periods/' + periodId + '/items', {items: items}, function(res) {
            if (!res.error) {
                self.closeRecordForm();
                self.loadSettings();
            }
        });
    },

    deletePeriod: function(id) {
        var self = this;
        App.showConfirmModal('Удалить период цен?', function() {
            ws_globals.api.del('/pricing-periods/' + id, function(res) {
                if (!res.error) {
                    self.loadSettings();
                } else {
                    App.showNotify('Ошибка при удалении периода');
                }
            });
        });
    },

    // ============================================================
    // Расходы мастера
    // ============================================================

    loadExpenses: function() {
        var self = this;
        var content = document.getElementById('admin-content');
        if (!content) return;

        content.innerHTML = '\
            <div class="table-card-wrapper">\
                <div class="table-card">\
                    <div class="table-heading">\
                        <h3 style="margin:0">Расходы мастера</h3>\
                        <button class="btn-add" onclick="App.showExpenseModal()">+ Добавить расход</button>\
                    </div>\
                    <table>\
                        <thead><tr><th>Название</th><th>Сумма</th><th>Дата</th><th>Комментарий</th><th>Действия</th></tr></thead>\
                        <tbody id="expenses-body">\
                            <tr><td colspan="5" style="text-align:center;color:var(--text-secondary)">Загрузка...</td></tr>\
                        </tbody>\
                    </table>\
                </div>\
            </div>';

        ws_globals.api.get('/master-expenses', function(res) {
            if (res.error) {
                document.getElementById('expenses-body').innerHTML = '<tr><td colspan="5" style="text-align:center;color:var(--accent)">Ошибка загрузки</td></tr>';
                return;
            }
            self.renderExpenses(res.data || []);
        });
    },

    renderExpenses: function(expenses) {
        var tbody = document.getElementById('expenses-body');
        if (!tbody) return;

        if (expenses.length === 0) {
            tbody.innerHTML = '<tr><td colspan="5">' + Studio.empty('Пока нет расходов') + '</td></tr>';
            return;
        }

        const sum = expenses.reduce((value, e) => value + Payments.cents(e.amount), 0);
        const info = document.createElement('div');
        info.className = 'expense-info';
        info.textContent = 'Всего расходов · ' + Payments.money(sum);
        tbody.closest('table').before(info);

        var html = '';
        expenses.forEach(function(e) {
            html += '\
                <tr>\
                    <td data-label="Название">' + App.escapeHtml(e.item_name) + '</td>\
                    <td data-label="Сумма" style="color:var(--warning);font-weight:600">' + ws_globals.formatMoney(e.amount) + '</td>\
                    <td data-label="Дата">' + ws_globals.formatDate(e.expense_date) + '</td>\
                    <td data-label="Комментарий">' + App.escapeHtml(e.comment || '—') + '</td>\
                    <td data-label="Действия">\
                        <button class="btn-action" onclick="App.editExpense(' + e.id + ')" title="Редактировать">' + App.icons.edit + '</button>\
                        <button class="btn-action" onclick="App.deleteExpense(' + e.id + ')" title="Удалить">' + App.icons.delete + '</button>\
                    </td>\
                </tr>';
        });
        tbody.innerHTML = html;
    },

    showExpenseModal: function(editData) {
        var modal = document.getElementById('expense-modal');
        if (!modal) return;

        var title = document.getElementById('expense-modal-title');
        var nameInput = document.getElementById('f-expense-name');
        var amountInput = document.getElementById('f-expense-amount');
        var dateInput = document.getElementById('f-expense-date');
        var commentInput = document.getElementById('f-expense-comment');

        if (editData) {
            title.textContent = 'Редактировать расход';
            nameInput.value = editData.item_name || '';
            amountInput.value = editData.amount || 0;
            dateInput.value = editData.expense_date || '';
            commentInput.value = editData.comment || '';
            modal.dataset.editId = editData.id;
        } else {
            title.textContent = 'Добавить расход';
            nameInput.value = '';
            amountInput.value = '';
            dateInput.value = new Date().toISOString().split('T')[0];
            commentInput.value = '';
            delete modal.dataset.editId;
        }

        modal.classList.add('active');
    },

    closeExpenseModal: function() {
        document.getElementById('expense-modal').classList.remove('active');
    },

    saveExpense: function() {
        var name = document.getElementById('f-expense-name').value.trim();
        var amount = parseFloat(document.getElementById('f-expense-amount').value) || 0;
        var date = document.getElementById('f-expense-date').value;
        var comment = document.getElementById('f-expense-comment').value.trim();

        if (!name) {
            alert('Введите название расхода');
            return;
        }

        if (amount <= 0) {
            alert('Введите сумму больше 0');
            return;
        }

        if (!date) {
            alert('Выберите дату');
            return;
        }

        var modal = document.getElementById('expense-modal');
        var editId = modal.dataset.editId;
        var self = this;

        var data = {
            item_name: name,
            amount: amount,
            expense_date: date,
            comment: comment || null
        };

        if (editId) {
            ws_globals.api.put('/master-expenses/' + editId, data, function(res) {
                if (!res.error) {
                    self.closeExpenseModal();
                    self.loadExpenses();
                }
            });
        } else {
            ws_globals.api.post('/master-expenses', data, function(res) {
                if (!res.error) {
                    self.closeExpenseModal();
                    self.loadExpenses();
                }
            });
        }
    },

    editExpense: function(id) {
        var self = this;
        ws_globals.api.get('/master-expenses', function(res) {
            if (res.error) return;
            var expenses = res.data || [];
            var found = null;
            for (var i = 0; i < expenses.length; i++) {
                if (expenses[i].id === id) {
                    found = expenses[i];
                    break;
                }
            }
            if (found) {
                self.showExpenseModal(found);
            }
        });
    },

    deleteExpense: function(id) {
        var self = this;
        App.showConfirmModal('Удалить расход?', function() {
            ws_globals.api.del('/master-expenses/' + id, function(res) {
                if (!res.error) {
                    self.loadExpenses();
                } else {
                    App.showNotify('Ошибка при удалении расхода');
                }
            });
        });
    },

    // ============================================================
    // Настройки: периоды цен
    // ============================================================

    loadSettings: function() {
        var self = this;
        var content = document.getElementById('admin-content');
        if (!content) return;

        ws_globals.api.get('/pricing-periods', function(res) {
            self.renderSettings(res.error ? [] : (res.data || []));
        });
    },

    renderSettings: function(periods) {
        // Обновляем таблицу периодов
        var periodsBody = document.getElementById('periods-body');
        if (periodsBody) {
            if (periods.length === 0) {
                periodsBody.innerHTML = '<tr><td colspan="4" style="text-align:center;color:var(--text-secondary)">Нет периодов</td></tr>';
            } else {
                var html = '';
                periods.forEach(function(p) {
                    html += '<tr>\
                        <td data-label="Начало">' + p.start_date + '</td>\
                        <td data-label="Конец">' + (p.end_date || '∞') + '</td>\
                        <td data-label="Скидка">' + p.discount_percent + '%</td>\
                        <td data-label="Действия">\
                            <button class="btn-action" onclick="App.editPeriod(' + p.id + ')" title="Редактировать">' + App.icons.edit + '</button>\
                            <button class="btn-action" onclick="App.editPeriodPrices(' + p.id + ')" title="Цены">' + App.icons.price + '</button>\
                            <button class="btn-action btn-action--delete" onclick="App.deletePeriod(' + p.id + ')" title="Удалить">' + App.icons.delete + '</button>\
                        </td></tr>';
                });
                periodsBody.innerHTML = html;
            }
        }

    },

    // ============================================================
    // Модалка подтверждения вместо confirm()
    // ============================================================

    showConfirmModal: function(text, onConfirm) {
        var modal = document.getElementById('confirm-modal');
        if (!modal) {
            // Пересоздаём, если её снесло присваиванием body.innerHTML
            var confirmHtml = '\
                <div class="modal-overlay" id="confirm-modal">\
                    <div class="modal-wrapper">\
                        <div class="modal confirm-modal">\
                            <p id="confirm-modal-text" style="margin:0 0 var(--space-lg);color:var(--text-primary);font-size:var(--fs-base);text-align:center;"></p>\
                            <div class="btn-group" style="justify-content:center;">\
                                <button class="btn-cancel" onclick="App.hideConfirmModal()">Отмена</button>\
                                <button class="btn-danger" id="confirm-modal-btn">Удалить</button>\
                            </div>\
                        </div>\
                    </div>\
                </div>';
            var div = document.createElement('div');
            div.innerHTML = confirmHtml;
            document.body.appendChild(div.firstElementChild);
            modal = document.getElementById('confirm-modal');
        }
        document.getElementById('confirm-modal-text').textContent = text;
        var btn = document.getElementById('confirm-modal-btn');
        var newBtn = btn.cloneNode(true);
        btn.parentNode.replaceChild(newBtn, btn);
        newBtn.addEventListener('click', function() {
            App.hideConfirmModal();
            if (onConfirm) onConfirm();
        });
        modal.classList.add('active');
    },

    hideConfirmModal: function() {
        var modal = document.getElementById('confirm-modal');
        if (modal) modal.classList.remove('active');
    },

    // ============================================================
    // Экранирование HTML от XSS
    // ============================================================

    escapeHtml: function(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    },

    // ============================================================
    // Всплывающие уведомления
    // ============================================================

    showNotify: function(message, type) {
        type = type || 'error';
        var container = document.getElementById('toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'toast-container';
            document.body.appendChild(container);
        }
        var toast = document.createElement('div');
        toast.className = 'toast toast-' + type;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        toast.textContent = message;
        container.appendChild(toast);
        setTimeout(function() {
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        }, 5000);
    }
};

document.addEventListener('DOMContentLoaded', function() {
    App.init();
});