const Payments = {
    methods: {cash: 'Наличные', transfer: 'Перевод'},

    policies: {refundable: 'Возвратная', non_refundable: 'Невозвратная', refunded: 'Возвращена'},

    policyLabel(r) {
        return this.policies[r.prepayment_status] || 'Условия не указаны';
    },

    money(cents) {
        return ws_globals.formatMoney(cents / 100);
    },

    cents(value) {
        return Math.round(Number(value || 0) * 100);
    },

    summary(r) {
        const advance = this.cents(r.prepayment);
        const covered = this.cents(r.gift_certificate_covered_amount);
        const balance = Math.max(0, this.cents(r.total_price) - covered - (r.prepayment_status === 'refunded' ? 0 : advance));
        const second = this.cents(r.second_payment_amount);
        const lines = [];
        if (covered) lines.push('По сертификату · ' + this.money(covered));
        else if (r.gift_certificate_state === 'released') lines.push('Резерв сертификата снят');
        if (advance) lines.push('Аванс · ' + this.methods[r.prepayment_method] + ' ' + this.money(advance));
        if (advance && r.status === 'cancelled') lines.push(`<span class="refund-label ${r.prepayment_status || ''}">${this.policyLabel(r)}</span>`);
        if (r.status === 'cancelled') return `<span class="payment-lines">${lines.join('<br>') || 'Без предоплаты'}</span>`;
        if (balance > 0) {
            if (r.status !== 'completed') lines.push('К оплате ' + this.money(balance));
            if (r.payment_method || r.status === 'completed') {
                lines.push((this.methods[r.payment_method] || 'Не указано') + ' ' + this.money(balance - second));
            }
            if (second) lines.push(this.methods[r.second_payment_method] + ' ' + this.money(second));
        } else if (covered && r.status !== 'cancelled') lines.push('Доплата не требуется');
        return '<span class="payment-lines">' + (lines.join('<br>') || '—') + '</span>';
    },

    dashboard(rows) {
        const labels = {prepayment: 'Предоплата', ...this.methods, certificate: 'Сертификаты'};
        const totals = new Map(Object.keys(labels).map(method => [method, 0]));
        for (const row of rows) totals.set(row.method, this.cents(row.amount));
        const values = Array.from(totals, ([method, amount]) =>
            '<div><span>' + (labels[method] || 'Не указано') + '</span><strong>' + this.money(amount) + '</strong></div>');
        return '<section class="chart-card payment-report"><h3>Способы оплаты</h3><div>' +
            values.join('') + '</div><p>По дате записи. При отмене учитывается только невозвратная предоплата. Наличные и переводы — остаток при завершении. Сертификаты учитываются в день выпуска, при посещении учитывается только доплата.</p></section>';
    },

    // Отдельные экземпляры для редактора записи и окна завершения.
    mount(root, record, total, coverage = () => this.cents(record.gift_certificate_covered_amount)) {
        const select = (name, label) => {
            const options = Object.entries(this.methods).map(([key, title]) =>
                '<option value="' + key + '">' + title + '</option>').join('');
            return '<label>' + label + '<select name="' + name + '"><option value="">Не указан</option>' +
                options + '</select></label>';
        };
        const amount = (name, label) => '<label>' + label + '<input name="' + name +
            '" type="number" step="0.01" min="0" inputmode="decimal" placeholder="0"></label>';
        root.innerHTML = '<div class="pay-line">Стоимость услуг <strong data-total></strong></div>' +
            '<div class="pay-line" data-gift-line hidden>По сертификату <strong data-covered></strong></div>' +
            '<div class="pay-pair">' + amount('advance', 'Предоплата, ₽') + select('advanceMethod', 'Способ предоплаты') + '</div>' +
            '<div class="pay-line">К оплате <strong data-balance></strong></div>' +
            '<div data-rest><label class="split-toggle"><input type="checkbox" name="split">Разделить оплату</label>' +
            '<div class="pay-pair">' + select('first', 'Способ оплаты') + amount('part', 'Первая часть, ₽') + '</div>' +
            '<div class="pay-pair" data-split>' + select('second', 'Второй способ') +
            '<label>Вторая часть<output></output></label></div></div>' +
            '<div class="payment-error" role="alert"></div>';
        const find = selector => root.querySelector(selector);
        const field = name => find('[name="' + name + '"]');
        const advance = field('advance'), first = field('first'), second = field('second');
        const advanceMethod = field('advanceMethod'), split = field('split'), part = field('part');
        const refunded = record.prepayment_status === 'refunded';
        if (record.status === 'cancelled' && !root.dataset.checkout && !Number(record.prepayment)) {
            advance.closest('.pay-pair').hidden = true;
        }
        advance.value = Number(record.prepayment) || '';
        advanceMethod.value = record.prepayment_method || '';
        first.value = record.payment_method || '';
        second.value = record.second_payment_method || '';
        split.checked = !!record.second_payment_method;
        if (split.checked) {
            part.value = (this.cents(record.total_price) - this.cents(record.gift_certificate_covered_amount) -
                (refunded ? 0 : this.cents(record.prepayment)) - this.cents(record.second_payment_amount)) / 100;
        }

        const refresh = (validate = false) => {
            const price = total();
            const paid = this.cents(advance.value);
            const covered = Math.max(0,Math.min(price,coverage(price)));
            const balance = price - covered - (refunded ? 0 : paid);
            const divided = balance > 0 && split.checked;
            const remainder = divided ? balance - this.cents(part.value) : 0;
            find('[data-total]').textContent = this.money(price);
            find('[data-gift-line]').hidden = !covered;
            find('[data-covered]').textContent = this.money(covered);
            find('[data-balance]').textContent = this.money(Math.max(0, balance));
            advanceMethod.disabled = !paid;
            find('[data-rest]').hidden = balance <= 0;
            part.parentElement.hidden = !divided;
            find('[data-split]').hidden = !divided;
            find('output').textContent = this.money(Math.max(0, remainder));
            if (divided) {
                if (!first.value) first.value = 'cash';
                second.value = first.value === 'cash' ? 'transfer' : 'cash';
                second.disabled = true;
            }
            let error = '';
            if (!advance.validity.valid || balance < 0) error = 'Проверьте предоплату. Максимум ' + this.money(price-covered);
            else if (divided && (!part.validity.valid || remainder <= 0 || (part.value && remainder >= balance))) {
                error = 'Обе части должны быть больше нуля';
            } else if (validate && paid && !advanceMethod.value) error = 'Выберите способ предоплаты';
            else if (validate && divided && (!first.value || !second.value || !part.value)) {
                error = 'Укажите сумму первой части';
            } else if (validate && balance > 0 && record.status !== 'completed' && root.dataset.checkout && !first.value) {
                error = 'Выберите способ оплаты для завершения';
            }
            find('.payment-error').textContent = error;
            if (error) {
                if (validate) find('.payment-error').scrollIntoView({block: 'center'});
                return null;
            }
            return {
                prepayment: paid / 100,
                prepayment_method: paid ? advanceMethod.value : null,
                payment_method: balance ? first.value || null : null,
                second_payment_method: divided ? second.value : null,
                second_payment_amount: remainder / 100
            };
        };
        root.closest('.modal').oninput = () => refresh();
        root.readPayments = () => refresh(true);
        root.refreshPayments = () => refresh();
        refresh();
    }
};
