var App = {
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
        fetch('/app/views/pages/' + page + '.php' + this.buildQuery())
            .then(function(r) { return r.text(); })
            .then(function(html) {
                document.body.innerHTML = html;
                self.currentPage = page;
                if (page === 'login') {
                    document.getElementById('login-password').addEventListener('keydown', function(e) {
                        if (e.key === 'Enter') App.handleLogin();
                    });
                }
                if (page === 'dashboard') {
                    // Заходим всегда на актуальный период
                    self.dashboardPeriod = 'month';
                    self.dashboardAnchor = null;
                    self.loadDashboard();
                }
                if (page === 'records') self.loadRecords();
                if (page === 'admin') self.loadPiercingTypes();
            })
            .catch(function() {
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

    setDashboardPeriod: function(period) {
        // Дату не сбрасываем: из августа "Неделя" даёт неделю августа
        this.dashboardPeriod = period;
        this.loadDashboard();
    },

    resetDashboardPeriod: function() {
        this.dashboardAnchor = null;
        this.loadDashboard();
    },

    // direction: -1 назад, +1 вперёд
    shiftDashboardPeriod: function(direction) {
        var base = this.parseYmd(this.dashboardAnchor) || this.parseYmd(this.dashboardToday);
        if (!base) return;

        var d = new Date(base.y, base.m - 1, base.d);

        if (this.dashboardPeriod === 'day') {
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

        this.dashboardAnchor = this.toYmd(d);
        this.loadDashboard();
    },

    loadDashboard: function(period) {
        if (period) this.dashboardPeriod = period;

        var query = 'period=' + this.dashboardPeriod;
        if (this.dashboardAnchor) query += '&date=' + this.dashboardAnchor;

        document.querySelectorAll('.period-btn').forEach(function(btn) {
            btn.classList.toggle('active', btn.dataset.period === App.dashboardPeriod);
        });

        var self = this;
        ws_globals.api.get('/dashboard/summary?' + query, function(res) {
            if (res.error) return;

            self.dashboardToday = res.data.today;
            self.renderPeriodNav(res.data);
            self.renderDashboard(res.data);

            // Только после renderDashboard — он создаёт canvas для графика
            ws_globals.api.get('/dashboard/chart?' + query, function(res2) {
                if (res2.error) return;
                self.renderChart(res2.data, self.dashboardPeriod);
            });
        });

        this.loadUpcomingServices();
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
        var nextBtn = document.getElementById('period-next');
        if (!label) return;

        label.textContent = this.formatPeriodLabel(data);

        // «Сейчас» нужна только если ушли от актуального периода
        if (nowBtn) nowBtn.classList.toggle('is-visible', !data.is_current);
        if (nextBtn) nextBtn.disabled = !!data.is_current;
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
        if (data.period === 'week') {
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

    openPeriodPicker: function() {
        var modal = document.getElementById('period-picker-modal');
        if (!modal) return;

        var anchor = this.parseYmd(this.dashboardAnchor) || this.parseYmd(this.dashboardToday);
        if (!anchor) return;

        var period = this.dashboardPeriod;
        var body = '';

        if (period === 'year') {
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
        var period = this.dashboardPeriod;
        var anchor = null;

        if (period === 'year') {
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

        this.dashboardAnchor = anchor;
        this.closePeriodPicker();
        this.loadDashboard();
    },

    loadUpcomingServices: function() {
        var self = this;
        ws_globals.api.get('/dashboard/upcoming', function(res) {
            if (res.error) return;
            self.renderUpcomingServices(res.data || []);
        });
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
                    <span class="upcoming-services-toggle-icon">📅</span>\
                    <span class="upcoming-services-toggle-title">Предстоящие записи</span>\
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
                        <span class="upcoming-service-piercing">' + App.escapeHtml(r.piercing_types || '—') + '</span>\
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

        var expenses = data.total_expenses || 0;
        var netIncome = data.net_master_income || 0;
        var netIncomeColor = netIncome >= 0 ? 'var(--success)' : 'var(--accent)';

        content.innerHTML = '\
            <div class="metrics-grid-wrapper">\
                <div class="metrics-grid">\
                    <div class="metric-card">\
                        <div class="metric-label">Записей</div>\
                        <div class="metric-value">' + data.total_records + '</div>\
                    </div>\
                    <div class="metric-card">\
                        <div class="metric-label">Общая сумма</div>\
                        <div class="metric-value accent">' + ws_globals.formatMoney(data.total_price) + '</div>\
                    </div>\
                    <div class="metric-card">\
                        <div class="metric-label">Доход мастера</div>\
                        <div class="metric-value success">' + ws_globals.formatMoney(data.total_master_income) + '</div>\
                    </div>\
                    <div class="metric-card">\
                        <div class="metric-label">Расходы мастера</div>\
                        <div class="metric-value" style="color:var(--warning)">' + ws_globals.formatMoney(expenses) + '</div>\
                    </div>\
                    <div class="metric-card">\
                        <div class="metric-label">Чистый доход мастера</div>\
                        <div class="metric-value" style="color:' + netIncomeColor + '">' + ws_globals.formatMoney(netIncome) + '</div>\
                    </div>\
                    <div class="metric-card">\
                        <div class="metric-label">Средний чек</div>\
                        <div class="metric-value">' + ws_globals.formatMoney(data.avg_price_per_record) + '</div>\
                    </div>\
                </div>\
            </div>\
            <div class="charts-row-wrapper">\
                <div class="charts-row">\
                    <div class="chart-card">\
                        <h3>📈 Динамика доходов</h3>\
                        <canvas id="incomeChart"></canvas>\
                        <div id="incomeChartEmpty" class="chart-empty" style="display:none">Нет записей за этот период</div>\
                    </div>\
                    <div class="chart-card">\
                        <h3>🏆 По платформам</h3>\
                        <div id="platform-table"></div>\
                    </div>\
                </div>\
            </div>\
            <div class="table-card-wrapper">\
                <div class="table-card">\
                    <h3>🔝 По типам пирсинга</h3>\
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
        document.getElementById('platform-table').innerHTML = platformHtml;

        var typeHtml = '';
        (data.by_piercing_type || []).forEach(function(item) {
            typeHtml += '<tr><td data-label="Тип">' + item.type + '</td><td data-label="Кол-во">' + item.count + '</td><td data-label="Сумма">' + ws_globals.formatMoney(item.total) + '</td></tr>';
        });
        document.getElementById('by-type-body').innerHTML = typeHtml;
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

        var labels = data.map(function(d) { return App.formatChartLabel(d.label, isYear, crossesMonths); });
        var income = data.map(function(d) { return parseFloat(d.total_master_income) || 0; });
        var total = data.map(function(d) { return parseFloat(d.total_price) || 0; });
        var fullLabels = data.map(function(d) { return d.label; });

        // На одной-двух точках линия выглядит нелепо, столбцы понятнее
        var useBars = data.length <= 2;
        var pointRadius = data.length <= 10 ? 3 : 2;

        this.chartInstance = new Chart(canvas, {
            type: useBars ? 'bar' : 'line',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Доход мастера',
                    data: income,
                    borderColor: '#2ecc71',
                    backgroundColor: useBars ? '#2ecc71' : 'rgba(46, 204, 113, 0.1)',
                    fill: !useBars,
                    // monotone не даёт кривой уходить ниже нуля между точками
                    cubicInterpolationMode: 'monotone',
                    tension: 0.3,
                    pointRadius: pointRadius,
                    pointHoverRadius: 5
                }, {
                    label: 'Общая сумма',
                    data: total,
                    borderColor: '#e94560',
                    backgroundColor: useBars ? '#e94560' : 'rgba(233, 69, 96, 0.1)',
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
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        labels: { color: '#e0e0e0' }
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
                            color: '#a0a0b0',
                            autoSkip: true,
                            maxRotation: 0,
                            maxTicksLimit: isYear ? 12 : 16
                        },
                        grid: { color: '#2a2a4a' }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: { color: '#a0a0b0' },
                        grid: { color: '#2a2a4a' }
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
            <h2>📥 Отчёт по доходам</h2>\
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
                <button class="btn-save" id="report-export-btn" onclick="App.exportReport()">📥 Скачать Excel</button>\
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
                btn.textContent = '📥 Скачать Excel';
            }
            if (ok) App.showNotify('Отчёт выгружен', 'success');
        });
    },

    loadRecords: function(params) {
        var self = this;
        if (!params) params = {};
        if (!params.status) params.status = this.recordsStatusFilter || 'active';
        var query = '/records';
        var qs = [];
        if (params.date_from) qs.push('date_from=' + params.date_from);
        if (params.date_to) qs.push('date_to=' + params.date_to);
        if (params.search) qs.push('search=' + encodeURIComponent(params.search));
        if (params.status) qs.push('status=' + params.status);
        if (qs.length) query += '?' + qs.join('&');
        ws_globals.api.get(query, function(res) {
            if (res.error) return;
            self.renderRecords(res.data || []);
        });
    },

    applyFilters: function() {
        var params = {};
        var dateFrom = document.getElementById('filter-date-from').value;
        var dateTo = document.getElementById('filter-date-to').value;
        var search = document.getElementById('filter-search').value;
        if (dateFrom) params.date_from = dateFrom;
        if (dateTo) params.date_to = dateTo;
        if (search) params.search = search;
        this.loadRecords(params);
    },

    switchRecordsTab: function(status) {
        this.recordsStatusFilter = status;
        document.querySelectorAll('.records-tab').forEach(function(tab) {
            tab.classList.toggle('active', tab.dataset.status === status);
        });
        this.loadRecords();
    },

    renderRecords: function(records) {
        var tbody = document.getElementById('records-body');
        if (!tbody) return;

        if (records.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:var(--text-secondary)">Нет записей</td></tr>';
            return;
        }

        // Завершённые — свежие сверху (по убыванию даты).
        // Активные — сначала без даты, затем по возрастанию (ближайшие впереди).
        if (this.recordsStatusFilter === 'completed') {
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

        var statusLabels = {
            'active': 'Активная',
            'clarification': 'Уточнение',
            'completed': 'Завершена'
        };

        var html = '';
        records.forEach(function(r) {
            var dateStr = r.record_date ? ws_globals.formatDate(r.record_date) : '—';
            var timeStr = r.record_time ? r.record_time.substring(0, 5) : '—';
            var items = (r.items || []).map(function(i) {
                var name = i.piercing_type_name;
                var qty = i.quantity || 1;
                return qty > 1 ? name + ' ×' + qty : name;
            }).join(', ');
            var statusText = statusLabels[r.status] || '';
            html += '\
                <tr onclick="App.showRecordDetail(' + r.id + ')" style="cursor:pointer">\
                    <td data-label="Клиент">\
                        <span class="client-status client-status--' + (r.status || 'active') + '">' + statusText + '</span>\
                        <span class="client-name">' + (r.client_name || '') + '</span>\
                    </td>\
                    <td data-label="Описание" class="description-cell">' + (r.description || '—') + '</td>\
                    <td data-label="Дата">' + dateStr + '</td>\
                    <td data-label="Время">' + timeStr + '</td>\
                    <td data-label="Пирсинг">' + items + '</td>\
                    <td data-label="Действия">\
                        <button class="btn-action" onclick="event.stopPropagation(); App.editRecord(' + r.id + ')" title="Редактировать">✏️</button>\
                        <button class="btn-action" onclick="event.stopPropagation(); App.deleteRecord(' + r.id + ')" title="Удалить">🗑️</button>\
                    </td>\
                </tr>';
        });
        tbody.innerHTML = html;
    },

    showRecordForm: function(recordId, recordData) {
        var self = this;
        var modal = document.getElementById('record-modal');
        var formContent = document.getElementById('record-form-content');

        ws_globals.api.get('/piercing-types', function(typesRes) {
            ws_globals.api.get('/platforms', function(platRes) {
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
                    piercingHtml += '\
                        <label class="piercing-item">\
                            <input type="checkbox" name="piercing" value="' + t.id + '" data-name="' + t.name + '" data-price="' + price + '"' + checked + '>\
                            <span>' + t.name + '</span>\
                            <span class="piercing-price">' + ws_globals.formatMoney(price) + '</span>\
                            <input type="number" class="piercing-qty" value="' + qtyValue + '" min="1" max="99" data-type-id="' + t.id + '"' + qtyDisabled + '>\
                        </label>';
                });

                var platformHtml = '<option value="">Не выбрана</option>';
                platforms.forEach(function(p) {
                    var selected = (recordData && recordData.platform_id == p.id) ? ' selected' : '';
                    platformHtml += '<option value="' + p.id + '"' + selected + '>' + p.name + '</option>';
                });

                var now = new Date();
                var hours = String(now.getHours()).padStart(2, '0');
                var mins = String(now.getMinutes()).padStart(2, '0');
                var defaultTime = hours + ':' + mins;

                var clientName = recordData ? (recordData.client_name || '') : '';
                var description = recordData ? (recordData.description || '') : '';
                var dateVal = recordData ? (recordData.record_date || '') : '';
                var timeVal = recordData ? (recordData.record_time ? recordData.record_time.substring(0, 5) : '') : '';
                var platformUser = recordData ? (recordData.platform_user || '') : '';

                formContent.innerHTML = '\
                    <h2>' + (recordId ? 'Редактировать запись' : 'Новая запись') + '</h2>\
                    <div class="form-row">\
                        <div class="form-group">\
                            <label>Имя клиента</label>\
                            <input type="text" id="f-client-name" placeholder="Имя" value="' + self.escapeHtml(clientName) + '">\
                        </div>\
                        <div class="form-group">\
                            <label>Дата <span style="color:var(--text-secondary);font-size:12px">(необязательно)</span></label>\
                            <input type="date" id="f-date" value="' + dateVal + '">\
                        </div>\
                    </div>\
                    <div class="form-group">\
                        <label>Описание <span style="color:var(--text-secondary);font-size:12px">(необязательно)</span></label>\
                        <textarea id="f-description" placeholder="Описание записи..." rows="2" style="resize:vertical">' + self.escapeHtml(description) + '</textarea>\
                    </div>\
                    <div class="form-row">\
                        <div class="form-group">\
                            <label>Время <span style="color:var(--text-secondary);font-size:12px">(необязательно)</span></label>\
                            <input type="time" id="f-time" value="' + timeVal + '">\
                        </div>\
                        <div class="form-group">\
                            <label>Платформа</label>\
                            <select id="f-platform">' + platformHtml + '</select>\
                        </div>\
                    </div>\
                    <div class="form-row">\
                        <div class="form-group">\
                            <label>Юзер платформы</label>\
                            <input type="text" id="f-platform-user" placeholder="@username" value="' + self.escapeHtml(platformUser) + '">\
                        </div>\
                    </div>\
                    <div class="form-group">\
                        <label>Виды пирсинга (выберите один или несколько)</label>\
                        <div class="piercing-items-list">' + piercingHtml + '</div>\
                    </div>\
                    <div class="btn-group">\
                        <button class="btn-cancel" onclick="App.closeRecordForm()">Отмена</button>\
                        <button class="btn-save" onclick="App.saveRecord(' + (recordId || 'null') + ')">Сохранить</button>\
                    </div>';

                modal.classList.add('active');

                // Поле количества активно только у отмеченных типов
                document.querySelectorAll('.piercing-items-list input[type="checkbox"]').forEach(function(cb) {
                    cb.addEventListener('change', function() {
                        var qty = document.querySelector('.piercing-qty[data-type-id="' + this.value + '"]');
                        if (qty) qty.disabled = !this.checked;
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

        if (!clientName) { alert('Введите имя клиента'); return; }
        if (items.length === 0) { alert('Выберите хотя бы один вид пирсинга'); return; }

        // Есть дата и время — активная, иначе на уточнении
        var status = (recordDate && recordTime) ? 'active' : 'clarification';

        var data = {
            client_name: clientName,
            description: description || null,
            record_date: recordDate || null,
            record_time: recordTime || null,
            platform_id: platformId ? parseInt(platformId) : null,
            platform_user: platformUser || null,
            items: items,
            status: status
        };

        var self = this;
        var method = recordId ? 'put' : 'post';
        var url = recordId ? '/records/' + recordId : '/records';
        ws_globals.api[method](url, data, function(res) {
            if (!res.error) {
                self.closeRecordForm();
                self.loadRecords();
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
        App.showConfirmModal('Удалить запись?', function() {
            ws_globals.api.del('/records/' + id, function(res) {
                if (!res.error) {
                    self.loadRecords();
                } else {
                    App.showNotify('Ошибка при удалении записи');
                }
            });
        });
    },

    showRecordDetail: function(id) {
        var self = this;
        ws_globals.api.get('/records/' + id, function(res) {
            if (res.error) return;
            var r = res.data;
            var modal = document.getElementById('record-detail-modal');
            var content = document.getElementById('record-detail-content');
            if (!modal || !content) return;

            var items = (r.items || []).map(function(i) {
                var name = i.piercing_type_name;
                var qty = i.quantity || 1;
                return qty > 1 ? name + ' ×' + qty : name;
            }).join(', ');

            var dateStr = r.record_date ? ws_globals.formatDate(r.record_date) : '—';
            var timeStr = r.record_time ? r.record_time.substring(0, 5) : '—';

            var statusLabels = {
                'active': 'Активная',
                'clarification': 'Уточнение',
                'completed': 'Завершена'
            };
            var statusText = statusLabels[r.status] || '';

            // Кнопка смены статуса зависит от текущего
            var statusActionsHtml = '';
            if (r.status === 'active' || r.status === 'clarification') {
                statusActionsHtml = '\
                    <div class="detail-actions">\
                        <button class="btn-status btn-status-complete" onclick="App.setRecordStatus(' + r.id + ',\'completed\')">✅ Завершить</button>\
                    </div>';
            } else if (r.status === 'completed') {
                statusActionsHtml = '\
                    <div class="detail-actions">\
                        <button class="btn-status btn-status-active" onclick="App.setRecordStatus(' + r.id + ',\'active\')">🟢 Вернуть в активные</button>\
                    </div>';
            }

            content.innerHTML = '\
                <h2>Детали записи</h2>\
                <div class="detail-grid">\
                    <div class="detail-row">\
                        <span class="detail-label">Клиент</span>\
                        <span class="detail-value">' + self.escapeHtml(r.client_name || '') + '</span>\
                    </div>\
                    <div class="detail-row">\
                        <span class="detail-label">Описание</span>\
                        <span class="detail-value">' + self.escapeHtml(r.description || '—') + '</span>\
                    </div>\
                    <div class="detail-row">\
                        <span class="detail-label">Дата</span>\
                        <span class="detail-value">' + dateStr + '</span>\
                    </div>\
                    <div class="detail-row">\
                        <span class="detail-label">Время</span>\
                        <span class="detail-value">' + timeStr + '</span>\
                    </div>\
                    <div class="detail-row">\
                        <span class="detail-label">Платформа</span>\
                        <span class="detail-value">' + self.escapeHtml(r.platform_name || '—') + '</span>\
                    </div>\
                    <div class="detail-row">\
                        <span class="detail-label">Юзер платформы</span>\
                        <span class="detail-value">' + self.escapeHtml(r.platform_user || '—') + '</span>\
                    </div>\
                    <div class="detail-row">\
                        <span class="detail-label">Пирсинг</span>\
                        <span class="detail-value">' + items + '</span>\
                    </div>\
                    <div class="detail-row">\
                        <span class="detail-label">Сумма</span>\
                        <span class="detail-value accent">' + ws_globals.formatMoney(r.total_price) + '</span>\
                    </div>\
                    <div class="detail-row">\
                        <span class="detail-label">Доход мастера</span>\
                        <span class="detail-value success">' + ws_globals.formatMoney(r.total_master_income) + '</span>\
                    </div>\
                    <div class="detail-row">\
                        <span class="detail-label">Статус</span>\
                        <span class="detail-value"><span class="client-status client-status--' + (r.status || 'active') + '">' + statusText + '</span></span>\
                    </div>\
                </div>\
                ' + statusActionsHtml + '\
                <div class="btn-group">\
                    <button class="btn-cancel" onclick="App.closeRecordDetail()">Закрыть</button>\
                </div>';

            modal.classList.add('active');
        });
    },

    setRecordStatus: function(id, newStatus) {
        var self = this;
        ws_globals.api.put('/records/' + id, {status: newStatus}, function(res) {
            if (!res.error) {
                self.closeRecordDetail();
                self.loadRecords();
                App.showNotify('Статус обновлён', 'success');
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
            self.renderPiercingTypes(res.data || []);
        });
    },

    renderPiercingTypes: function(types) {
        var content = document.getElementById('admin-content');
        if (!content) return;

        var html = '\
            <div class="table-card-wrapper">\
                <div class="table-card">\
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">\
                        <h3 style="margin:0">Виды пирсинга</h3>\
                        <button class="btn-add" onclick="App.showPiercingTypeModal()">+ Добавить</button>\
                    </div>\
                    <table>\
                        <thead><tr><th>Название</th><th>Описание</th><th>Цена по умолчанию</th><th>Действия</th></tr></thead>\
                        <tbody>';

        types.forEach(function(t) {
            html += '<tr>\
                <td data-label="Название">' + t.name + '</td>\
                <td data-label="Описание">' + (t.description || '—') + '</td>\
                <td data-label="Цена">' + ws_globals.formatMoney(t.default_price || 0) + '</td>\
                <td data-label="Действия">\
                    <button class="btn-action" onclick="App.editPiercingType(' + t.id + ')" title="Редактировать">✏️</button>\
                    <button class="btn-action" onclick="App.deletePiercingType(' + t.id + ')" title="Удалить">🗑️</button>\
                </td></tr>';
        });

        html += '</tbody></table></div></div>';
        content.innerHTML = html;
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
            self.renderPlatforms(res.data || []);
        });
    },

    renderPlatforms: function(platforms) {
        var content = document.getElementById('admin-content');
        if (!content) return;

        var html = '\
            <div class="table-card-wrapper">\
                <div class="table-card">\
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">\
                        <h3 style="margin:0">Платформы</h3>\
                        <button class="btn-add" onclick="App.showPlatformModal()">+ Добавить</button>\
                    </div>\
                    <table>\
                        <thead><tr><th>Название</th><th>Действия</th></tr></thead>\
                        <tbody>';

        platforms.forEach(function(p) {
            html += '<tr>\
                <td data-label="Название">' + p.name + '</td>\
                <td data-label="Действия">\
                    <button class="btn-action" onclick="App.editPlatform(' + p.id + ')" title="Редактировать">✏️</button>\
                    <button class="btn-action" onclick="App.deletePlatform(' + p.id + ')" title="Удалить">🗑️</button>\
                </td></tr>';
        });

        html += '</tbody></table></div></div>';
        content.innerHTML = html;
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

        var html = '<h2>💰 Цены периода</h2>';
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
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">\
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
            tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:var(--text-secondary)">Нет расходов</td></tr>';
            return;
        }

        var html = '';
        expenses.forEach(function(e) {
            html += '\
                <tr>\
                    <td data-label="Название">' + e.item_name + '</td>\
                    <td data-label="Сумма" style="color:var(--warning);font-weight:600">' + ws_globals.formatMoney(e.amount) + '</td>\
                    <td data-label="Дата">' + ws_globals.formatDate(e.expense_date) + '</td>\
                    <td data-label="Комментарий">' + (e.comment || '—') + '</td>\
                    <td data-label="Действия">\
                        <button class="btn-action" onclick="App.editExpense(' + e.id + ')" title="Редактировать">✏️</button>\
                        <button class="btn-action" onclick="App.deleteExpense(' + e.id + ')" title="Удалить">🗑️</button>\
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
    // Настройки: периоды цен + процент мастера
    // ============================================================

    loadSettings: function() {
        var self = this;
        var content = document.getElementById('admin-content');
        if (!content) return;

        // Загружаем оба набора данных параллельно
        var periodsData = null;
        var settingsData = null;

        function renderWhenReady() {
            if (periodsData !== null && settingsData !== null) {
                self.renderSettings(periodsData, settingsData);
            }
        }

        ws_globals.api.get('/pricing-periods', function(res) {
            periodsData = res.error ? [] : (res.data || []);
            renderWhenReady();
        });

        ws_globals.api.get('/master-settings', function(res) {
            settingsData = res.error ? null : (res.data || {});
            renderWhenReady();
        });
    },

    renderSettings: function(periods, settings) {
        var content = document.getElementById('admin-content');
        if (!content) return;

        var pct = (settings && settings.percentage_value) || 50;

        // Оборачиваем содержимое в table-card-wrapper, если его нет
        var wrapper = content.querySelector('.table-card-wrapper');
        if (!wrapper) {
            // settings.php уже содержит wrapper, ничего не делаем
        }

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
                            <button class="btn-action" onclick="App.editPeriod(' + p.id + ')" title="Редактировать">✏️</button>\
                            <button class="btn-action" onclick="App.editPeriodPrices(' + p.id + ')" title="Цены">💰</button>\
                            <button class="btn-action btn-action--delete" onclick="App.deletePeriod(' + p.id + ')" title="Удалить">🗑️</button>\
                        </td></tr>';
                });
                periodsBody.innerHTML = html;
            }
        }

        // Обновляем настройки мастера
        var pctInput = document.getElementById('f-master-pct');
        if (pctInput) {
            pctInput.value = pct;
        }

        var pctExample = document.getElementById('master-pct-example');
        var expenseExample = document.getElementById('master-expense-example');
        var incomeExample = document.getElementById('master-income-example');
        if (pctExample) pctExample.textContent = pct;
        if (expenseExample) expenseExample.textContent = 1000 * pct / 100;
        if (incomeExample) incomeExample.textContent = 1000 - 1000 * pct / 100;

        // Очищаем сообщение о сохранении
        var msgEl = document.getElementById('master-settings-msg');
        if (msgEl) msgEl.innerHTML = '';
    },

    // ============================================================
    // Сохранение процента мастера
    // ============================================================

    saveMasterSettings: function() {
        var pct = parseFloat(document.getElementById('f-master-pct').value) || 0;
        if (pct < 0 || pct > 100) {
            alert('Введите процент от 0 до 100');
            return;
        }

        var msgEl = document.getElementById('master-settings-msg');
        msgEl.innerHTML = 'Сохранение...';
        msgEl.style.color = 'var(--text-secondary)';

        ws_globals.api.put('/master-settings', {
            mode: 'percentage',
            percentage_value: pct
        }, function(res) {
            if (!res.error) {
                msgEl.innerHTML = '✅ Процент сохранён: ' + pct + '%';
                msgEl.style.color = 'var(--success)';
            } else {
                msgEl.innerHTML = '❌ Ошибка: ' + (res.message || 'неизвестная ошибка');
                msgEl.style.color = 'var(--accent)';
            }
        });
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