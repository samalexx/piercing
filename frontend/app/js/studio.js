const Studio = {
    icon(path) {
        return `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="${path}"/></svg>`;
    },

    certificateKind(r) {
        const state = r.gift_certificate_state;
        if (state === 'released') return 'released';
        if (!['reserved','spent'].includes(state) || !(Number(r.gift_certificate_covered_amount)>0)) return '';
        if (r.gift_certificate_reconciliation_required || r.status === 'cancelled') return 'review';
        if (state === 'reserved' && r.gift_certificate_status === 'expired') return 'expired';
        return 'gift';
    },

    certificateBadge(r) {
        const kind=this.certificateKind(r);
        if (!kind) return '';
        const [label,title] = ({
            gift:['По сертификату',r.gift_certificate_state==='spent'?'Оплата сертификатом — списан':'Оплата сертификатом — резерв'],
            released:['Резерв снят','Резерв сертификата снят; оплата сертификатом не действует'],
            review:['Сертификат: сверка','Сертификат требует сверки истории или резервов'],
            expired:['Сертификат просрочен','Срок действия сертификата истёк, погашение недоступно']
        })[kind];
        const gift=this.icon('M3 8h18v4H3zM4 12h16v9H4zM12 8v13M12 8H8a2.5 2.5 0 1 1 2.5-2.5L12 8Zm0 0h4a2.5 2.5 0 1 0-2.5-2.5L12 8Z');
        return `<span class="record-gift-badge record-gift-badge--${kind}" title="${title}">${gift}<span>${label}</span></span>`;
    },

    consentOptions: {
        not_required: ['Согласие не требуется', 'Не требуется', 'M12 2l8 3v6q0 7-8 11-8-4-8-11V5zM8 12h8'],
        written: ['Письменное согласие', 'Письменное согласие', 'M6 3h8l5 5v4M14 3v6h5M6 3H4v18h6M8 9h2m-2 4h4m1 5 6-6 2 2-6 6-3 1z'],
        in_person: ['Личное присутствие родителя', 'С родителем', 'M3 20v-2a6 6 0 0 1 12 0v2M5 7a4 4 0 1 0 8 0 4 4 0 0 0-8 0M16 5a3 3 0 0 1 0 6m1 3q4 1 4 6']
    },

    consentBadge(value) {
        const [label, short, path] = this.consentOptions[value] ||
            ['Не указано', 'Согласие родителя', 'M12 2l8 3v6q0 7-8 11-8-4-8-11V5zM10 9a2 2 0 1 1 3 2l-1 1v1m0 3h.01'];
        return `<button class="consent-badge" data-value="${value || ''}" onclick="Studio.editConsent(this)"
            aria-label="Согласие родителя — ${label}. Изменить" title="Согласие родителя — ${label}">${this.icon(path)}<span>${short}</span></button>`;
    },

    editConsent(button) {
        const dialog = document.getElementById('consent-dialog');
        const row = button.closest('.appointment');
        const form = dialog.querySelector('form');
        const save = form.querySelector('.btn-save');
        dialog.querySelector('p').textContent = row.querySelector('.appointment-client strong').textContent;
        form.querySelector('.consent-options').innerHTML = Object.entries(this.consentOptions).map(([key, [title, , path]]) =>
            `<label>${this.icon(path)}<span>${title}</span>
                <input type="radio" name="consent" value="${key}" ${button.dataset.value === key ? 'checked' : ''} required>
            </label>`).join('');
        save.disabled = true;
        form.onchange = () => { save.disabled = form.elements.consent.value === button.dataset.value; };
        form.onsubmit = event => {
            event.preventDefault();
            const value = form.elements.consent.value;
            save.disabled = true;
            form.inert = true;
            dialog.oncancel = event => event.preventDefault();
            ws_globals.api.put('/records/' + row.dataset.id, {parent_consent: value}, res => {
                form.inert = false;
                dialog.oncancel = null;
                if (res.error) {
                    save.disabled = false;
                    dialog.querySelector('p').textContent = res.message || 'Не удалось сохранить';
                    return;
                }
                dialog.close();
                button.outerHTML = this.consentBadge(value);
                row.querySelector('.consent-badge').focus({preventScroll: true});
                App.showNotify('Условие визита обновлено', 'success');
            });
        };
        dialog.showModal();
    },

    greeting(today) {
        const hour = new Date().getHours();
        const title = hour < 5 ? 'Доброй ночи' : hour < 12 ? 'Доброе утро' : hour < 18 ? 'Добрый день' : 'Добрый вечер';
        const date = today ? new Date(today + 'T12:00:00') : new Date();
        document.getElementById('welcome').textContent = title;
        document.getElementById('today').textContent = date.toLocaleDateString('ru-RU', {
            weekday: 'long', day: 'numeric', month: 'long', year: 'numeric'
        });
    },

    metrics(data) {
        const cards = [
            ['Записей', data.total_records, 'M4 5h16v16H4zM8 3v4m8-4v4M4 10h16M8 15h2m4 0h2'],
            ['Общая сумма', data.total_price, 'M20 8H5a2 2 0 0 1 0-4h13v4M3 6v12a2 2 0 0 0 2 2h15V8m0 4h-5v4h5'],
            ['Доход мастера', data.total_master_income, 'M4 17l6-6 4 4 6-9m-6 0h6v6'],
            ['Расходы мастера', data.total_expenses, 'M4 7l6 6 4-4 6 9m-6 0h6v-6']
        ];
        return `<div class="metrics-grid-wrapper"><div class="metrics-grid">
            <section class="metric-card metric-net">
                <div class="metric-label">${data.is_forecast ? 'Прогноз чистого дохода' : 'Чистый доход'}</div>
                <div class="metric-value">${ws_globals.formatMoney(data.net_master_income || 0)}</div>
                ${data.is_forecast ? `<div class="forecast-due">Осталось получить <b>${ws_globals.formatMoney(data.amount_due)}</b></div>` : ''}
                <div class="average">Средний чек по записям <b>${ws_globals.formatMoney(data.avg_price_per_record || 0)}</b></div>
            </section>
            ${cards.map(([label, amount, icon], index) => `<section class="metric-card">
                <div class="metric-label">${this.icon(icon)}${label}</div>
                <div class="metric-value">${index ? ws_globals.formatMoney(amount || 0) : Number(amount || 0)}</div>
            </section>`).join('')}
        </div></div>`;
    },

    animateIncome(container, value) {
        const el = container.querySelector('.metric-net .metric-value');
        if (!value || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const start = performance.now();
        const formatter = new Intl.NumberFormat('ru-RU', {maximumFractionDigits: 0});
        const draw = now => {
            if (!el.isConnected) return;
            const t = Math.min(1, Math.max(0, now - start) / 420);
            el.textContent = t === 1 ? ws_globals.formatMoney(value) : formatter.format(value * (1 - (1 - t) ** 3)) + ' ₽';
            if (t < 1) requestAnimationFrame(draw);
        };
        requestAnimationFrame(draw);
    },

    empty(text) {
        return `<div class="studio-empty">${this.icon('M4 5h16v16H4zM8 3v4m8-4v4M4 10h16M9 15h6')}${text}</div>`;
    },

    bindRecordForm(form) {
        const date = form.querySelector('#f-date');
        const shortcuts = form.querySelectorAll('[data-day]');
        const highlight = () => {
            for (const button of shortcuts) {
                button.setAttribute('aria-pressed', date.value === button.value);
            }
        };
        for (const button of shortcuts) {
            const day = new Date();
            day.setDate(day.getDate() + Number(button.dataset.day));
            button.value = button.dataset.day === '' ? '' : App.toYmd(day);
            button.onclick = () => {
                date.value = button.value;
                date.dispatchEvent(new Event('input', {bubbles:true}));
            };
        }
        date.oninput = highlight;
        highlight();

        const list = form.querySelector('.piercing-items-list');
        const search = form.querySelector('.service-search');
        const rows = Array.from(list.querySelectorAll('.piercing-item'));
        const refresh = () => {
            const query = search?.value.trim().toLowerCase() || '';
            let selected = 0;
            for (const row of rows) {
                const checked = row.querySelector('[name=piercing]').checked;
                if (checked) selected++;
                row.hidden = !checked && !row.querySelector('label').textContent.toLowerCase().includes(query);
            }
            list.classList.toggle('no-match', !!query && rows.every(row => row.hidden));
            form.querySelector('.service-heading span').textContent = selected ? ' · ' + selected : '';
        };
        if (search) search.oninput = refresh;
        list.onchange = refresh;
        refresh();
        list.onclick = event => {
            const step = event.target.dataset.step;
            if (!step) return;
            const input = event.target.parentElement.querySelector('input');
            input.stepUp(Number(step));
            input.dispatchEvent(new Event('input', {bubbles:true}));
        };
    },

    recordGroups(records) {
        if (!records.length) return this.empty('Записей нет');
        const today = new Date();
        const tomorrow = new Date(today);
        tomorrow.setDate(today.getDate() + 1);
        const groups = new Map();
        for (const r of records) {
            if (!groups.has(r.record_date)) groups.set(r.record_date, []);
            groups.get(r.record_date).push(r);
        }
        return Array.from(groups, ([day, list]) => {
            let label = 'Без даты';
            if (day) {
                const date = new Date(day + 'T12:00:00');
                const prefix = day === App.toYmd(today) ? 'Сегодня' : day === App.toYmd(tomorrow) ? 'Завтра'
                    : date.toLocaleDateString('ru-RU', {weekday:'long'});
                label = prefix + ', ' + date.toLocaleDateString('ru-RU', {
                    month:'long', day:'numeric', year: date.getFullYear() === today.getFullYear() ? undefined : 'numeric'
                });
            }
            return `<section class="agenda-day"><h2>${label} <small>${list.length}</small></h2>
                ${list.map(r => this.appointment(r)).join('')}</section>`;
        }).join('');
    },

    appointment(r) {
        const status = {active:'Активная', clarification:'На уточнении', completed:'Завершена', cancelled:'Отменена'};
        const services = (r.items || []).map(i => i.piercing_type_name + (i.quantity > 1 ? ' × ' + i.quantity : '')).join(', ');
        const id = Number(r.id);
        const name = r.client_name || 'Без имени';
        const initials = name.trim().split(/\s+/).slice(0, 2).map(word => word.charAt(0)).join('').toUpperCase();
        return `<article class="appointment${this.certificateKind(r)==='gift'?' appointment--gift':''}" data-id="${id}">
            <button class="appointment-main" onclick="App.showRecordDetail(${id})">
                <span class="slot">${r.record_time ? r.record_time.slice(0, 5) : '—:—'}</span>
                <span class="avatar" aria-hidden="true">${App.escapeHtml(initials)}</span>
                <span class="appointment-client"><strong>${App.escapeHtml(name)}</strong>
                    ${this.certificateBadge(r)}
                    <span>${App.escapeHtml(services)}</span>
                    ${r.description ? `<small>${App.escapeHtml(r.description)}</small>` : ''}
                </span>
                <span class="client-status client-status--${r.status}">${status[r.status]}</span>
                ${Payments.summary(r)}
            </button>
            <div class="agenda-actions">
                ${this.consentBadge(r.parent_consent)}
                <button class="btn-action" onclick="App.editRecord(${id})" title="Редактировать">${App.icons.edit}</button>
                ${r.gift_certificate_state === 'spent' ? '' : `<button class="btn-action" onclick="App.deleteRecord(${id})" title="Удалить">${App.icons.delete}</button>`}
            </div>
        </article>`;
    },

    catalog(items, kind) {
        const piercing = kind === 'PiercingType';
        const title = piercing ? 'Виды пирсинга' : 'Платформы';
        const cards = items.map(item => {
            const id = Number(item.id);
            let symbol = this.icon('M16 5a8 8 0 1 1-8 0M6 4a2 2 0 1 0 4 0a2 2 0 1 0-4 0M14 4a2 2 0 1 0 4 0a2 2 0 1 0-4 0');
            if (!piercing) symbol = /telegram|телеграм/i.test(item.name)
                ? this.icon('M3 11l18-8-4 18-6-5-3 3v-5l9-7-7 8M3 11l5 3')
                : this.icon('M4 4h16v13H9l-5 4zM8 9h8m-8 4h5');
            return `<article class="catalog-card">
                <div class="catalog-name"><span class="avatar">${symbol}</span><strong>${App.escapeHtml(item.name)}</strong></div>
                ${item.description ? `<p>${App.escapeHtml(item.description)}</p>` : ''}
                <footer>${piercing ? `<b>${ws_globals.formatMoney(item.default_price)}</b>` : ''}
                    <button class="btn-action" title="Редактировать" onclick="App.edit${kind}(${id})">${App.icons.edit}</button>
                    <button class="btn-action" title="Удалить" onclick="App.delete${kind}(${id})">${App.icons.delete}</button>
                </footer>
            </article>`;
        }).join('');
        return `<div class="table-heading"><h3>${title} · ${items.length}</h3>
            <button class="btn-add" onclick="App.show${kind}Modal()">+ Добавить</button></div>
            ${cards ? `<div class="catalog">${cards}</div>` : this.empty(piercing ? 'Пока нет услуг' : 'Пока нет платформ')}`;
    }
};

/* На устройствах, где клавиатура сдвигает только видимую часть страницы. */
if (window.visualViewport) {
    const viewport = window.visualViewport;
    const fitDialog = () => {
        if (viewport.scale !== 1) return;
        const style = document.documentElement.style;
        style.setProperty('--visible-height', viewport.height + 'px');
        style.setProperty('--visible-top', viewport.offsetTop + 'px');
        const field = document.activeElement;
        if (field?.matches('.modal input, .modal textarea, .admin-modal input, .admin-modal textarea')) {
            const rect = field.getBoundingClientRect();
            if (rect.bottom > viewport.offsetTop + viewport.height - 82 || rect.top < viewport.offsetTop) {
                field.scrollIntoView({block: 'center'});
            }
        }
    };
    viewport.addEventListener('resize', fitDialog);
    viewport.addEventListener('scroll', fitDialog);
    fitDialog();
}
