/* Gift certificate workspace. Server is the only source of status and nominal. */
var Certificates = {
    root: null,
    rows: [],
    selected: null,
    proof: null,
    listVersion: 0,
    searchVersion: 0,
    detailVersion: 0,
    scanVersion: 0,
    photoVersion: 0,
    stream: null,
    frame: null,
    video: null,
    printCleanup: null,

    element: function(id) { return document.getElementById(id); },

    active: function(root) { return this.root === root && !!root && root.isConnected; },

    feedback: function(id, message, error) {
        var node = this.element(id);
        if (!node) return;
        node.textContent = message || '';
        node.hidden = !message;
        node.dataset.error = error ? 'true' : 'false';
    },

    request: function(method, path, data) {
        return new Promise(function(resolve) {
            var xhr = new XMLHttpRequest();
            xhr.open(method, ws_globals.apiBase + '/gift-certificates' + path, true);
            xhr.timeout = 20000;
            xhr.setRequestHeader('Content-Type', 'application/json');
            xhr.setRequestHeader('Accept', 'application/json');
            if (ws_globals.token) xhr.setRequestHeader('Authorization', 'Bearer ' + ws_globals.token);
            xhr.onload = function() {
                var response;
                try { response = JSON.parse(xhr.responseText || '{}'); } catch (e) { response = {}; }
                if (!response || typeof response !== 'object') response = {};
                if (xhr.status < 200 || xhr.status >= 300 || !('error' in response)) {
                    response.error = true;
                    response.message = response.message || 'Ошибка ответа сервера';
                }
                resolve({response: response, status: xhr.status});
            };
            var failed = function(message) { resolve({response:{error:true,message:message},status:0}); };
            xhr.onerror = function() { failed('Ошибка сети'); };
            xhr.ontimeout = function() { failed('Сервер не ответил вовремя'); };
            xhr.onabort = function() { failed('Запрос прерван'); };
            xhr.send(data ? JSON.stringify(data) : null);
        });
    },

    enter: function() {
        this.leave();
        this.root = this.element('gc-page');
        if (!this.root) return;
        this.rows = [];
        this.registrySelection='issued';
        this.registryLimit=20;
        this.registryLoading=false;
        this.registryError='';
        this.exactSearchId=null;
        this.exactSearchState=null;
        this.exactSearchInitial=false;
        this.selected = null;
        this.proof = null;
        this.creating = false;
        this.redeeming = false;
        this.printing = false;
        this.checking = false;
        this.readingPhoto = false;
        var self = this;
        var bind = function(id, event, fn) { self.element(id).addEventListener(event, fn); };
        bind('gc-create-form', 'submit', function(event) { event.preventDefault(); self.issue(); });
        bind('gc-lookup-form', 'submit', function(event) { event.preventDefault(); self.manualLookup(); });
        bind('gc-code', 'paste', function(event) {
            var code = event.clipboardData && self.normalizeManualCode(event.clipboardData.getData('text/plain'));
            if (code) {
                event.preventDefault();
                this.value = self.groupedCode(code);
            }
        });
        bind('gc-open-camera', 'click', function() { self.openCamera(); });
        bind('gc-camera-close', 'click', function() { self.closeCamera(); });
        bind('gc-camera-cancel', 'click', function() { self.closeCamera(); });
        bind('gc-camera-dialog', 'close', function() { if (!this.open) self.stopCamera(); });
        bind('gc-photo', 'change', function(event) { self.readPhoto(event.target); });
        bind('gc-refresh', 'click', function() { self.loadList(); });
        ['issued','redeemed','expired'].forEach(function(tab) {
            bind('gc-tab-'+tab,'click',function(){self.selectRegistryTab(tab,false);});
            bind('gc-tab-'+tab,'keydown',function(event){self.registryTabKeys(event);});
        });
        bind('gc-search','input',function(){self.registrySearchChanged();});
        bind('gc-register-search','submit',function(event){event.preventDefault();self.submitRegistrySearch();});
        ['gc-filter-from','gc-filter-to','gc-filter-min','gc-filter-max','gc-filter-reserve','gc-filter-sort'].forEach(function(id){
            var field=self.element(id);
            var update=function(){self.exactSearchInitial=false;self.registryLimit=20;self.renderList();};
            field.addEventListener('change',update);
            if (field.tagName!=='SELECT') field.addEventListener('input',update);
        });
        bind('gc-filter-reset','click',function(){self.resetRegistry();});
        bind('gc-register-more','click',function(){
            self.registryLimit+=20;
            self.renderList();
            if (this.hidden) self.element('gc-register-panel').focus();
        });
        bind('gc-detail-close', 'click', function() { self.closeDetail(); });
        bind('gc-detail-cancel', 'click', function() { self.closeDetail(); });
        bind('gc-detail-dialog', 'cancel', function(event) { if (self.redeeming) event.preventDefault(); });
        bind('gc-detail-dialog', 'close', function() {
            if (!this.open) { self.selected = null; self.proof = null; }
        });
        bind('gc-print', 'click', function() { self.print(); });
        bind('gc-copy', 'click', function() { self.copyCode(); });
        bind('gc-redeem', 'click', function() {
            if (!self.selected || !self.proof || self.selected.status !== 'issued' || self.selected.reconciliation_required || self.redeeming || Number(self.selected.available_amount)<=0) return;
            try {
                self.requestKey=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('').toUpperCase();
            } catch(e) { self.feedback('gc-detail-feedback','Не удалось создать защищённый ключ операции. Проверьте браузер.',true); return; }
            self.element('gc-confirm').hidden = false;
            self.element('gc-redeem').hidden = true;
            var input=self.element('gc-spend-amount');
            input.value='';
            input.max=self.selected.available_amount;
            self.element('gc-spend-available').textContent='Доступно: '+self.money(self.selected.available_amount);
            self.updateActions();
            input.focus();
        });
        bind('gc-confirm-cancel', 'click', function() {
            self.element('gc-confirm').hidden = true;
            self.requestKey=null;
            self.updateActions();
        });
        bind('gc-spend-amount','input',function(){self.updateActions();});
        bind('gc-confirm-redeem', 'click', function() { self.redeem(); });
        this.loadList();
    },

    leave: function() {
        this.stopCamera();
        if (this.printCleanup) this.printCleanup();
        this.root = null;
        this.rows = [];
        this.selected = null;
        this.proof = null;
        this.listVersion++;
        this.searchVersion++;
        this.exactSearchId=null;
        this.exactSearchState=null;
        this.exactSearchInitial=false;
        this.detailVersion++;
        this.photoVersion++;
    },

    money: function(value) {
        return ws_globals.formatMoney(value);
    },

    date: function(value, short) {
        if (!value) return '—';
        var match = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(value));
        if (!match) return String(value);
        return match[3] + '.' + match[2] + '.' + match[1] + (!short && match[4] ? ' · ' + match[4] + ':' + match[5] : '');
    },

    statusLabel: function(status) {
        return status === 'issued' ? 'Действующий' : status === 'reserved' ? 'Зарезервирован' : status === 'reconcile' ? 'Требуется сверка' : status === 'redeemed' ? 'Погашен' : status === 'expired' ? 'Просрочен' : 'Неизвестный статус';
    },

    validQr: function(value) {
        return typeof value === 'string' && value.length === 77 && /^SOROUSH-GC1:[A-F0-9]{32}\.[A-F0-9]{32}$/.test(value);
    },

    normalizeManualCode: function(value) {
        if (typeof value !== 'string' || value.length > 80) return null;
        // Match the server grammar; never strip arbitrary characters or downgrade a signed QR.
        var space = '[ \\t\\r\\n\\u00A0\\u2000-\\u200A\\u2028\\u2029\\u202F\\u205F\\u3000]';
        var separator = '(?:' + space + '+|' + space + '*[-\\u2010-\\u2014\\u2212]' + space + '*)?';
        var block = '([0-9A-Fa-f]{8})';
        var pattern = new RegExp('^' + space + '*' + [block,block,block,block].join(separator) + space + '*$(?![\\s\\S])');
        var matches = pattern.exec(value);
        return matches ? (matches[1] + matches[2] + matches[3] + matches[4]).toUpperCase() : null;
    },

    groupedCode: function(code) { return code.match(/.{8}/g).join('-'); },

    badge: function(status) {
        var badge = document.createElement('span');
        badge.className = 'gc-badge';
        badge.dataset.status = status;
        badge.textContent = this.statusLabel(status);
        return badge;
    },

    // The authenticated list already contains every certificate, but only a
    // short suffix of its code. Full-code search must use the existing POST
    // proof lookup, never infer an ID from its suffix or put the code in a URL.
    registryTab: function(row) {
        return row.status === 'redeemed' || row.status === 'expired' ? row.status : 'issued';
    },

    registryBadge: function(row) {
        if (row.reconciliation_required) return 'reconcile';
        return row.status === 'issued' && Number(row.reserved_amount)>0 ? 'reserved' : row.status;
    },

    registryText: function(value) {
        return String(value || '').trim().toLocaleLowerCase('ru-RU').replace(/ё/g,'е');
    },

    registrySearchMatch: function(row, query, exactId) {
        if (exactId !== null && exactId !== undefined) return Number(row.id) === Number(exactId);
        var q = this.registryText(query);
        if (!q) return true;
        // A complete proof is never matched approximately against code_suffix.
        if (this.normalizeManualCode(query)) return false;
        if (this.registryText(row.recipient).includes(q)) return true;
        var id = /^(?:№|#)?\s*(\d+)$/.exec(q);
        if (id && Number(id[1])===Number(row.id)) return true;
        var suffix = q.replace(/^(?:…|\.\.\.)\s*/,'');
        return /^[a-f0-9]{1,4}$/.test(suffix) && this.registryText(row.code_suffix).includes(suffix);
    },

    registryFilters: function() {
        var from=this.element('gc-filter-from'), to=this.element('gc-filter-to');
        var min=this.element('gc-filter-min'), max=this.element('gc-filter-max');
        return {from:from.value,to:to.value,min:min.value,max:max.value,
            reserve:this.element('gc-filter-reserve').value,sort:this.element('gc-filter-sort').value,
            invalid: !from.validity.valid || !to.validity.valid || !min.validity.valid || !max.validity.valid};
    },

    registryFilterError: function(filters) {
        if (filters.invalid) return 'Проверьте даты и номинал в фильтрах.';
        if (filters.from && filters.to && filters.from>filters.to) return 'Дата начала должна быть не позже даты окончания.';
        if ((filters.min!=='' && (!Number.isFinite(Number(filters.min)) || Number(filters.min)<0)) ||
            (filters.max!=='' && (!Number.isFinite(Number(filters.max)) || Number(filters.max)<0))) return 'Укажите неотрицательный номинал.';
        if (filters.min!=='' && filters.max!=='' && Number(filters.min)>Number(filters.max)) return 'Минимальный номинал не должен превышать максимальный.';
        return '';
    },

    registryFilterMatch: function(row, filters) {
        var date=String(row.issued_at || '').slice(0,10), amount=Math.round(Number(row.amount)*100);
        if (filters.from && (!date || date<filters.from)) return false;
        if (filters.to && (!date || date>filters.to)) return false;
        if (filters.min!=='' && amount<Math.round(Number(filters.min)*100)) return false;
        if (filters.max!=='' && amount>Math.round(Number(filters.max)*100)) return false;
        if (filters.reserve==='free') return row.status==='issued' && !row.reconciliation_required
            && Number(row.reserved_amount)===0 && Number(row.available_amount)>0;
        if (filters.reserve==='reserved') return Number(row.reserved_amount)>0;
        if (filters.reserve==='reconcile') return !!row.reconciliation_required;
        return true;
    },

    registryOrder: function(rows, sort) {
        return rows.slice().sort(function(a,b) {
            var date=String(b.issued_at || '').localeCompare(String(a.issued_at || ''));
            var newest=date || Number(b.id)-Number(a.id);
            var amount=Math.round(Number(a.amount)*100)-Math.round(Number(b.amount)*100);
            if (sort==='oldest') return -newest;
            if (sort==='high') return -amount || newest;
            if (sort==='low') return amount || newest;
            return newest;
        });
    },

    registryCounts: function(rows) {
        var counts={issued:0,redeemed:0,expired:0};
        rows.forEach(row=>counts[this.registryTab(row)]++);
        return counts;
    },

    selectRegistryTab: function(tab, focus) {
        if (!['issued','redeemed','expired'].includes(tab)) return;
        this.registrySelection=tab;
        this.exactSearchInitial=false;
        this.registryLimit=20;
        this.renderList();
        if (focus) this.element('gc-tab-'+tab).focus();
    },

    registryTabKeys: function(event) {
        var tabs=['issued','redeemed','expired'], index=tabs.indexOf(this.registrySelection);
        if (index<0) index=0;
        if (event.key==='ArrowRight' || event.key==='ArrowDown') index=(index+1)%tabs.length;
        else if (event.key==='ArrowLeft' || event.key==='ArrowUp') index=(index+tabs.length-1)%tabs.length;
        else if (event.key==='Home') index=0;
        else if (event.key==='End') index=tabs.length-1;
        else return;
        event.preventDefault();
        this.selectRegistryTab(tabs[index],true);
    },

    resetRegistryAdvanced: function() {
        ['gc-filter-from','gc-filter-to','gc-filter-min','gc-filter-max'].forEach(id=>this.element(id).value='');
        this.element('gc-filter-reserve').value='all';
        this.element('gc-filter-sort').value='newest';
    },

    resetRegistry: function() {
        this.resetRegistryAdvanced();
        this.element('gc-search').value='';
        this.registrySearchChanged();
    },

    registrySearchChanged: function() {
        this.searchVersion++;
        this.exactSearchId=null;
        this.exactSearchInitial=false;
        this.exactSearchState=this.normalizeManualCode(this.element('gc-search').value)?'ready':null;
        this.element('gc-search-submit').disabled=false;
        this.registryLimit=20;
        this.feedback('gc-register-feedback','');
        this.renderList();
    },

    submitRegistrySearch: async function() {
        var root=this.root;
        if (!this.active(root) || this.exactSearchState==='pending') return;
        var proof=this.normalizeManualCode(this.element('gc-search').value);
        if (!proof) { this.renderList(); return; }
        var version=++this.searchVersion;
        this.exactSearchState='pending';
        this.exactSearchId=null;
        this.element('gc-search-submit').disabled=true;
        this.feedback('gc-register-feedback','Проверяем полный код...');
        this.renderList();
        var result=await this.request('POST','/lookup',{code:proof});
        if (!this.active(root) || version!==this.searchVersion) return;
        this.element('gc-search-submit').disabled=false;
        var row=result.response.data;
        if (result.response.error || !row || !Number.isSafeInteger(Number(row.id)) || Number(row.id)<=0) {
            this.exactSearchState='failed';
            this.feedback('gc-register-feedback',result.response.message || 'Сертификат с таким кодом не найден.',true);
            this.renderList();
            return;
        }
        // Keep only the matched ID, not the proof/QR returned in detail.
        this.exactSearchId=Number(row.id);
        this.exactSearchState='found';
        this.exactSearchInitial=true;
        this.registrySelection=this.registryTab(row);
        this.registryLimit=20;
        var filters=this.registryFilters(), reset=!!this.registryFilterError(filters) || !this.registryFilterMatch(row,filters);
        if (reset) this.resetRegistryAdvanced();
        this.feedback('gc-register-feedback','Сертификат найден по полному коду.'+(reset?' Остальные фильтры сброшены, чтобы показать результат.':''));
        this.loadList();
    },

    loadList: async function() {
        var root = this.root, version = ++this.listVersion;
        if (!this.active(root)) return;
        var button = this.element('gc-refresh');
        button.disabled = true;
        this.registryLoading=true;
        this.registryError='';
        this.renderList();
        var result = await this.request('GET', '', null);
        if (!this.active(root) || version !== this.listVersion) return;
        button.disabled = false;
        this.registryLoading=false;
        if (result.response.error || !Array.isArray(result.response.data)) {
            this.rows=[];
            this.registryError=result.response.message || 'Не удалось загрузить реестр';
            this.renderList();
            return;
        }
        this.rows = result.response.data;
        if (this.exactSearchState==='found') {
            var matched=this.rows.find(row=>Number(row.id)===this.exactSearchId);
            if (!matched) {
                this.feedback('gc-register-feedback','Сертификат найден по полному коду, но запись не пришла в обновлённом реестре. Нажмите «Обновить».',true);
            } else if (this.exactSearchInitial) {
                // Use the effective status from the fresh list, which may have
                // changed after the lookup. Only the initial exact search
                // overrides conflicting filters; later refreshes respect them.
                this.registrySelection=this.registryTab(matched);
                var filters=this.registryFilters();
                if (this.registryFilterError(filters) || !this.registryFilterMatch(matched,filters)) {
                    this.resetRegistryAdvanced();
                    this.feedback('gc-register-feedback','Сертификат найден по полному коду. Остальные фильтры сброшены, чтобы показать результат.');
                }
                this.exactSearchInitial=false;
            }
        }
        this.renderList();
    },

    renderList: function() {
        var grid = this.element('gc-register-grid');
        if (!grid) return;
        var tab=this.registrySelection || 'issued';
        var counts=this.registryCounts(this.rows);
        var message=this.element('gc-list-message'), summary=this.element('gc-filter-summary'), more=this.element('gc-register-more');
        var query=this.element('gc-search').value, filters=this.registryFilters();
        var filterError=this.registryFilterError(filters);
        var exactCode=!!this.normalizeManualCode(query);
        var filterActive=!!query.trim()||!!filters.from||!!filters.to||filters.min!==''||filters.max!==''||filters.reserve!=='all'||filters.sort!=='newest'||!!filterError;
        this.element('gc-filter-reset').hidden=!filterActive;
        ['issued','redeemed','expired'].forEach(status=>{
            var button=this.element('gc-tab-'+status);
            button.setAttribute('aria-selected',String(status===tab));
            button.tabIndex=status===tab?0:-1;
            this.element('gc-count-'+status).textContent=this.registryLoading||this.registryError?'—':String(counts[status]);
        });
        this.element('gc-register-panel').setAttribute('aria-labelledby','gc-tab-'+tab);
        this.element('gc-register-panel').setAttribute('aria-busy',String(!!this.registryLoading||this.exactSearchState==='pending'));
        grid.replaceChildren();
        more.hidden=true;
        summary.textContent='';
        message.hidden=false;
        message.removeAttribute('data-error');
        this.element('gc-register-summary').textContent=this.registryLoading?'Обновляем реестр…':this.registryError?'Реестр недоступен':'Всего в реестре: '+this.rows.length;
        if (this.registryLoading) { message.textContent='Загрузка сертификатов...'; return; }
        if (this.registryError) { message.textContent=this.registryError+'. Нажмите «Обновить», чтобы повторить.'; message.dataset.error='true'; return; }
        if (filterError) { message.textContent=filterError; message.dataset.error='true'; return; }
        if (exactCode && this.exactSearchState!=='found') {
            message.textContent=this.exactSearchState==='pending'?'Проверяем полный код...':this.exactSearchState==='failed'
                ?'Точное совпадение не найдено или проверка недоступна.':'Для поиска по полному коду нажмите «Найти».';
            return;
        }
        var matches=this.rows.filter(row=>this.registrySearchMatch(row,query,exactCode?this.exactSearchId:null)&&this.registryFilterMatch(row,filters));
        var rows=this.registryOrder(matches.filter(row=>this.registryTab(row)===tab),filters.sort);
        var shown=Math.min(rows.length,this.registryLimit||20);
        summary.textContent='Найдено '+rows.length+' из '+counts[tab]+' в этой вкладке'+(rows.length>shown?' · Показано '+shown:'')
            +(filterActive&&matches.length>rows.length?' · В других вкладках: '+(matches.length-rows.length):'');
        message.hidden=rows.length>0;
        message.textContent=!this.rows.length?'Сертификаты пока не выпущены.'
            :filterActive?'В этой вкладке нет совпадений. Проверьте другие вкладки или измените фильтры.'
            :tab==='issued'?'Нет активных сертификатов.':tab==='redeemed'?'Нет использованных сертификатов.':'Нет просроченных сертификатов.';
        if (rows.length>shown) {
            more.textContent='Показать ещё '+Math.min(20,rows.length-shown);
            more.hidden=false;
        }
        var self=this;
        rows.slice(0,shown).forEach(function(row) {
            var item = document.createElement('article');
            item.className = 'gc-register-item';
            item.dataset.id=String(row.id);
            var value = document.createElement('div');
            var amount = document.createElement('strong');
            amount.textContent = self.money(row.amount);
            var codeSuffix = document.createElement('small');
            codeSuffix.textContent = '№ '+String(row.id)+' · Код …' + String(row.code_suffix || '');
            var used=document.createElement('small');
            used.textContent='Использовано: '+self.money(row.spent_amount);
            var available=document.createElement('small');
            available.textContent='Доступно: '+self.money(row.available_amount);
            value.append(amount,used,available);
            if (Number(row.reserved_amount)>0) {
                var reserve=document.createElement('small');
                reserve.textContent='В резерве: '+self.money(row.reserved_amount);
                value.append(reserve);
            }
            if (Number(row.unused_amount)>0) {
                var unused=document.createElement('small');
                unused.textContent='Неиспользованная сумма: '+self.money(row.unused_amount);
                value.append(unused);
            }
            value.append(codeSuffix);
            var recipient = document.createElement('div');
            recipient.className = 'gc-recipient-text';
            recipient.textContent = row.recipient || 'Без получателя';
            var date = document.createElement('small');
            date.textContent = 'Выпущен: ' + self.date(row.issued_at, true);
            var expiry = document.createElement('small');
            expiry.textContent = 'До: ' + self.date(row.expires_on, true);
            recipient.append(date, expiry);
            var state = document.createElement('div');
            state.append(self.badge(self.registryBadge(row)));
            if (row.reconciliation_required && row.status!=='issued') {
                var effective=document.createElement('small');
                effective.textContent=self.statusLabel(row.status);
                state.append(effective);
            }
            if (row.redeemed_at) {
                var spent = document.createElement('small');
                spent.textContent = self.date(row.redeemed_at, true);
                state.append(spent);
            }
            var detail = document.createElement('button');
            detail.className = 'gc-button gc-secondary';
            detail.type = 'button';
            detail.textContent = 'Открыть';
            detail.setAttribute('aria-label','Открыть сертификат № '+String(row.id));
            detail.addEventListener('click', function() { self.openDetail(row.id, detail); });
            item.append(value, recipient, state, detail);
            grid.append(item);
        });
    },

    issue: async function() {
        var root = this.root;
        if (!this.active(root) || this.creating) return;
        var button = this.element('gc-issue');
        var form = this.element('gc-create-form');
        if (!form.reportValidity()) return;
        var amount = this.element('gc-amount').value.trim();
        if (!/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/.test(amount) || Number(amount) <= 0) {
            this.feedback('gc-create-feedback', 'Введите положительный номинал с точностью до копеек.', true);
            return;
        }
        this.creating = true;
        button.disabled = true;
        this.feedback('gc-create-feedback', 'Выпускаем сертификат...');
        var result = await this.request('POST', '', {
            amount: amount,
            recipient: this.element('gc-recipient').value,
            comment: this.element('gc-comment').value
        });
        if (!this.active(root)) return;
        this.creating = false;
        button.disabled = false;
        if (result.response.error || !result.response.data) {
            var tip = ' Если ответ сервера потерялся, сначала обновите реестр.';
            this.feedback('gc-create-feedback', (result.response.message || 'Сертификат не подтверждён.') + tip, true);
            this.loadList();
            return;
        }
        form.reset();
        this.feedback('gc-create-feedback', 'Сертификат выпущен.');
        this.loadList();
        if (!this.redeeming) this.showDetail(result.response.data, null);
    },

    manualLookup: function() {
        var code = this.normalizeManualCode(this.element('gc-code').value);
        if (!code) {
            this.feedback('gc-lookup-feedback', 'Введите 32 символа: цифры 0–9 и буквы A–F. Можно скопировать обе строки целиком, с пробелами и дефисами.', true);
            return;
        }
        this.lookup(code);
    },

    lookup: async function(proof) {
        var root = this.root;
        if (!this.active(root) || this.redeeming) return;
        this.closeDetail();
        var version = ++this.detailVersion;
        this.checking = true;
        this.element('gc-lookup').disabled = true;
        this.feedback('gc-lookup-feedback', 'Проверяем реестр...');
        var result = await this.request('POST', '/lookup', {code: proof});
        if (!this.active(root) || version !== this.detailVersion) return;
        this.checking = false;
        this.element('gc-lookup').disabled = false;
        if (result.response.error || !result.response.data) {
            this.feedback('gc-lookup-feedback', result.response.message || 'Сертификат не найден.', true);
            return;
        }
        this.element('gc-code').value = '';
        this.feedback('gc-lookup-feedback', 'Сертификат найден. Проверьте статус и номинал.');
        if (!this.redeeming) this.showDetail(result.response.data, proof);
    },

    openDetail: async function(id, button) {
        var root = this.root;
        if (!this.active(root) || this.redeeming) return;
        this.closeDetail();
        var version = ++this.detailVersion;
        this.element('gc-lookup').disabled = false;
        button.disabled = true;
        var result = await this.request('GET', '/' + Number(id), null);
        if (!this.active(root)) return;
        button.disabled = false;
        if (version !== this.detailVersion) return;
        if (result.response.error || !result.response.data) {
            this.feedback('gc-register-feedback', result.response.message || 'Не удалось открыть сертификат.', true);
            return;
        }
        // Opening the register entry does not authorize redemption: scan or enter the certificate.
        if (!this.redeeming) this.showDetail(result.response.data, null);
    },

    closeDetail: function() {
        if (this.redeeming) return;
        var dialog = this.element('gc-detail-dialog');
        if (dialog && dialog.open) {
            this.detailVersion++;
            dialog.close();
        }
        this.selected = null;
        this.proof = null;
    },

    qrSvg: function(payload) {
        if (typeof qrcode !== 'function' || !this.validQr(payload)) throw new Error('QR generation unavailable');
        var qr = qrcode(0, 'M');
        qr.addData(payload, 'Byte');
        qr.make();
        var count = qr.getModuleCount(), size = count + 8;
        var ns = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('class','gc-qr-vector');
        svg.setAttribute('viewBox', '0 0 ' + size + ' ' + size);
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', 'QR сертификата');
        svg.setAttribute('shape-rendering', 'crispEdges');
        var bg = document.createElementNS(ns, 'rect');
        bg.setAttribute('width', size);
        bg.setAttribute('height', size);
        bg.setAttribute('fill', '#fff');
        svg.append(bg);
        var path = document.createElementNS(ns, 'path');
        var commands = [];
        for (var y = 0; y < count; y++) {
            for (var x = 0; x < count; x++) {
                if (qr.isDark(y, x)) commands.push('M' + (x + 4) + ' ' + (y + 4) + 'h1v1h-1z');
            }
        }
        path.setAttribute('d', commands.join(''));
        path.setAttribute('fill', '#000');
        svg.append(path);
        return svg;
    },

    cardMoney: function(value) {
        var amount=String(value);
        if (!/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/.test(amount) || Number(amount)<=0) return null;
        var fraction=amount.split('.')[1] || '';
        return new Intl.NumberFormat('ru-RU',{style:'currency',currency:'RUB',
            minimumFractionDigits:/[1-9]/.test(fraction)?2:0,maximumFractionDigits:2}).format(Number(amount));
    },

    cardTextWidth: function(text, size, family) {
        try {
            if (!this.cardMeasureCanvas) this.cardMeasureCanvas=document.createElement('canvas');
            var ctx=this.cardMeasureCanvas.getContext('2d');
            if (ctx) {
                ctx.font=size+'px '+family;
                return ctx.measureText(String(text)).width;
            }
        } catch(e) { /* Text fitting also works conservatively without canvas. */ }
        return Array.from(String(text)).length*size;
    },

    cardGraphemes: function(text) {
        if (typeof Intl.Segmenter==='function') {
            return Array.from(new Intl.Segmenter('ru',{granularity:'grapheme'}).segment(text),item=>item.segment);
        }
        return Array.from(text);
    },

    wrapCardText: function(text, size, width, family) {
        var self=this, lines=[], line='';
        var fits=function(value){return self.cardTextWidth(value,size,family)<=width;};
        String(text).split(' ').forEach(function(word) {
            if (!word) return;
            var candidate=line?line+' '+word:word;
            if (fits(candidate)) { line=candidate; return; }
            if (fits(word)) {
                if (line) lines.push(line);
                line=word;
                return;
            }
            // A long unbroken Unicode word may use the remaining part of the
            // current line (e.g. after "Для: "), then wrap each grapheme.
            if (line) line+=' ';
            self.cardGraphemes(word).forEach(function(char) {
                if (line && !fits(line+char)) { lines.push(line.trimEnd()); line=''; }
                line+=char;
            });
        });
        if (line) lines.push(line);
        return lines;
    },

    cardRecipientLayout: function(value) {
        var name=String(value || '').trim().replace(/\s+/gu,' ');
        if (!name) return {lines:[],size:18};
        var text='Для: '+name, family='Arial, sans-serif', width=440;
        // A maximum of three lines in the reserved gift-message space.
        for (var size=18;size>=8;size--) {
            var lines=this.wrapCardText(text,size,width,family);
            if (lines.length===1 || (lines.length===2&&size<=15) || (lines.length===3&&size<=13)) {
                return {lines:lines,size:size};
            }
        }
        // Unusually wide fallback glyphs: keep the complete text in three lines.
        var chars=this.cardGraphemes(text), perLine=Math.ceil(chars.length/3), fallback=[];
        for (var start=0;start<chars.length;start+=perLine) fallback.push(chars.slice(start,start+perLine).join(''));
        return {lines:fallback,size:10,width:width};
    },

    renderCard: function(row) {
        var code=this.normalizeManualCode(row.code), money=this.cardMoney(row.amount);
        if (!this.validQr(row.qr) || !code || row.qr.slice(12,44)!==code || !money || !/^\d{4}-\d{2}-\d{2}$/.test(row.expires_on || '')) return false;
        var qr;
        try { qr = this.qrSvg(row.qr); } catch (e) { return false; }
        // 138 viewBox units -> 28.98 mm at 210 x 99 mm, including a
        // four-module white quiet zone supplied by qrSvg.
        qr.setAttribute('width','138');
        qr.setAttribute('height','138');
        this.element('gc-card-qr').replaceChildren(qr);
        var large=qr.cloneNode(true);
        large.setAttribute('width','220');
        large.setAttribute('height','220');
        this.element('gc-qr-large').replaceChildren(large);

        var recipient = this.element('gc-card-recipient');
        var layout=this.cardRecipientLayout(row.recipient);
        recipient.replaceChildren();
        if (layout.lines.length) {
            recipient.removeAttribute('display');
            recipient.setAttribute('font-size',String(layout.size));
            var firstY=layout.lines.length===1?274:layout.lines.length===2?268:266;
            layout.lines.forEach(function(line,index) {
                var tspan=document.createElementNS('http://www.w3.org/2000/svg','tspan');
                tspan.setAttribute('x','504');
                tspan.setAttribute('y',String(firstY+index*14));
                if (layout.width && Certificates.cardTextWidth(line,layout.size,'Arial, sans-serif')>layout.width) {
                    tspan.setAttribute('textLength',String(layout.width));
                    tspan.setAttribute('lengthAdjust','spacingAndGlyphs');
                }
                tspan.textContent=line;
                recipient.append(tspan);
            });
        } else recipient.setAttribute('display','none');

        var amount=this.element('gc-card-amount');
        amount.textContent=money;
        var base=layout.lines.length===3?48:layout.lines.length===2?60:layout.lines.length===1?66:76;
        var width=this.cardTextWidth(money,base,'Georgia, "Times New Roman", serif');
        var fitted=Math.max(1,Math.min(base,Math.floor(base*288/Math.max(1,width))));
        amount.setAttribute('font-size',String(fitted));
        amount.setAttribute('y',layout.lines.length===3?'345':layout.lines.length?'344':'336');
        this.element('gc-card-date').textContent='Действителен до '+this.date(row.expires_on,true);
        this.element('gc-card-code-first').textContent=code.slice(0,8)+'-'+code.slice(8,16);
        this.element('gc-card-code-second').textContent=code.slice(16,24)+'-'+code.slice(24,32);
        return true;
    },

    cloneCardForPrint: function() {
        var copy=this.element('gc-card').cloneNode(true);
        copy.removeAttribute('id');
        // SVG paint-server IDs must be unique in the print clone, not deleted.
        // Match all of the original artwork's local references to the new IDs.
        var ids=new Map();
        copy.querySelectorAll('[id]').forEach(function(node) {
            var old=node.getAttribute('id');
            if (old.startsWith('gc-art-')) {
                var next='gc-print-'+old;
                ids.set(old,next);
                node.setAttribute('id',next);
            } else node.removeAttribute('id');
        });
        copy.querySelectorAll('*').forEach(function(node) {
            Array.from(node.attributes).forEach(function(attr) {
                var value=attr.value.replace(/url\(#([^)]+)\)/g,function(reference,id) {
                    return ids.has(id)?'url(#'+ids.get(id)+')':reference;
                });
                if (attr.localName==='href' && value.startsWith('#') && ids.has(value.slice(1))) value='#'+ids.get(value.slice(1));
                if (value!==attr.value) node.setAttribute(attr.name,value);
            });
        });
        return copy;
    },

    showDetail: function(row, proof) {
        this.selected = row;
        this.proof = proof;
        this.requestKey = null;
        this.element('gc-detail-title').textContent = 'Сертификат № ' + row.id;
        var badge = this.element('gc-detail-status');
        badge.textContent = this.statusLabel(this.registryBadge(row));
        badge.dataset.status = this.registryBadge(row);
        this.element('gc-detail-amount').textContent = this.money(row.amount);
        this.element('gc-detail-spent').textContent=this.money(row.spent_amount);
        this.element('gc-detail-unused-row').hidden=!(Number(row.unused_amount)>0);
        this.element('gc-detail-unused').textContent=this.money(row.unused_amount);
        this.element('gc-detail-reserved').textContent=this.money(row.reserved_amount);
        this.element('gc-detail-available').textContent=this.money(row.available_amount);
        var history=this.element('gc-history');
        history.replaceChildren();
        (row.history||[]).slice().reverse().forEach(entry=>{
            var line=document.createElement('div'), label=document.createElement('span'), value=document.createElement('strong');
            line.className='gc-history-row';
            var state={reserved:'Резерв',spent:'Списание',released:'Резерв снят'}[entry.state]||'Операция';
            label.textContent=state+(entry.source==='visit'?' · Запись №'+entry.record_ref:' · Вручную')+' · '+this.date(entry.spent_at||entry.released_at||entry.updated_at||entry.created_at);
            value.textContent=this.money(entry.amount);
            line.append(label,value);history.append(line);
        });
        if(row.legacy_spent){
            var legacy=document.createElement('p');legacy.className='gc-muted';legacy.textContent='Полностью погашен до появления истории списаний.';history.append(legacy);
        }
        this.element('gc-history-wrap').hidden=!history.childElementCount;
        this.element('gc-detail-recipient').textContent = row.recipient || 'Не указан';
        this.element('gc-detail-issued').textContent = this.date(row.issued_at);
        this.element('gc-detail-expires').textContent = this.date(row.expires_on, true);
        this.element('gc-detail-redeemed-row').hidden = !row.redeemed_at;
        this.element('gc-detail-redeemed').textContent = this.date(row.redeemed_at);
        this.element('gc-detail-comment-row').hidden = !row.comment;
        this.element('gc-detail-comment').textContent = row.comment || '';
        this.element('gc-confirm').hidden = true;
        this.feedback('gc-detail-feedback', '');
        var printable = row.status === 'issued' && !row.reconciliation_required && this.renderCard(row);
        this.element('gc-card-wrap').hidden = !printable;
        var zoom=this.element('gc-qr-expand');
        zoom.hidden=!printable;
        zoom.open=false;
        if (!printable) {
            this.element('gc-card-qr').replaceChildren();
            this.element('gc-qr-large').replaceChildren();
        }
        if (row.reconciliation_required) this.feedback('gc-detail-feedback','Сертификат требует сверки истории или резервов. Новое использование недоступно.',true);
        else if (row.status === 'redeemed') this.feedback('gc-detail-feedback', 'Этот сертификат уже погашен. Повторное использование невозможно.', true);
        else if (row.status === 'expired') this.feedback('gc-detail-feedback', 'Срок действия сертификата истёк. Погашение недоступно.', true);
        else if (!printable) this.feedback('gc-detail-feedback', 'Не удалось подготовить макет QR. Проверьте загрузку приложения.', true);
        else if(Number(row.available_amount)<=0) this.feedback('gc-detail-feedback','Сертификат зарезервирован для записи целиком. Ручное списание недоступно.');
        else if (!proof) this.feedback('gc-detail-feedback', 'Для списания отсканируйте QR или введите код с сертификата.');
        this.updateActions();
        var dialog = this.element('gc-detail-dialog');
        if (!dialog.open) dialog.showModal();
    },

    updateActions: function() {
        var active = this.selected && this.selected.status === 'issued' && !this.selected.reconciliation_required;
        var printable = active && !this.element('gc-card-wrap').hidden;
        this.element('gc-print').hidden = !printable;
        this.element('gc-copy').hidden = !(active && this.normalizeManualCode(this.selected.code || ''));
        this.element('gc-redeem').hidden = !(active && this.proof && Number(this.selected.available_amount)>0 && this.element('gc-confirm').hidden);
        ['gc-print','gc-copy','gc-redeem','gc-confirm-redeem','gc-confirm-cancel'].forEach(function(id) {
            document.getElementById(id).disabled = !!(Certificates.redeeming || Certificates.printing);
        });
        var spend=this.element('gc-spend-amount');
        spend.disabled=!!this.redeeming;
        var validAmount = !!spend.value && spend.validity.valid && Number(spend.value)>0;
        var amount = Math.round(Number(spend.value||0)*100), available=Math.round(Number(this.selected?.available_amount||0)*100);
        this.element('gc-spend-unused').textContent=validAmount
            ? 'Неиспользованная сумма после закрытия: '+this.money(Math.max(0,available-amount)/100)
            : '';
        this.element('gc-confirm-redeem').disabled=!!this.redeeming||!!this.printing||!active||!this.requestKey||!validAmount||amount>available;
        this.element('gc-detail-close').disabled = !!this.redeeming;
        this.element('gc-detail-cancel').disabled = !!this.redeeming;
    },

    redeem: async function() {
        var root = this.root;
        if (!this.active(root) || this.redeeming || !this.selected || this.selected.status !== 'issued' ||
            !this.proof || this.selected.reconciliation_required || this.element('gc-confirm').hidden) return;
        var proof=this.proof, id=this.selected.id, requestKey=this.requestKey;
        var spend=this.element('gc-spend-amount'), amount=spend.value.trim();
        if(!requestKey||!spend.reportValidity()||!/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/.test(amount)||Number(amount)<=0||Number(amount)>Number(this.selected.available_amount)){
            this.feedback('gc-detail-feedback','Введите положительную сумму в пределах доступного номинала.',true);return;
        }
        this.redeeming = true;
        this.updateActions();
        this.feedback('gc-detail-feedback', 'Списываем сумму...');
        var result = await this.request('POST', '/redeem', {code: proof,amount:amount,request_key:requestKey});
        if (!this.active(root)) return;
        this.redeeming = false;
        this.element('gc-confirm').hidden = true;
        this.loadList();
        if (!result.response.error && result.response.data) {
            this.showDetail(result.response.data, null);
            this.feedback('gc-detail-feedback','Сертификат погашен. Использовано: '+this.money(result.response.data.spent_amount)+'. Неиспользованная сумма: '+this.money(result.response.data.unused_amount)+'.');
            App.showNotify('Сертификат погашен','success');
            return;
        }
        // Never repeat a possibly committed mutation. Re-read state on conflicts or network failure.
        this.proof = null;
        this.requestKey = null;
        this.updateActions();
        var current = await this.request('GET', '/' + Number(id), null);
        if (!this.active(root)) return;
        if (!this.element('gc-detail-dialog').open || !this.selected || this.selected.id !== id) return;
        if (!current.response.error && current.response.data) this.showDetail(current.response.data, null);
        this.feedback('gc-detail-feedback',
            this.selected.reconciliation_required
                ? 'Сертификат требует сверки истории или резервов. Повторное списание не выполнялось автоматически.'
                : this.selected.status === 'redeemed'
                ? 'Сертификат погашен. Проверьте сумму и историю. Повторное списание не выполнялось автоматически.'
                : this.selected.status === 'expired'
                    ? 'Срок действия сертификата истёк. Погашение не выполнено.'
                    : 'Проверьте обновлённый статус и историю. '+(result.response.message||'Ответ о списании не получен.')+' Повтор не выполнялся автоматически; для новой операции проверьте сертификат заново.',
            true);
    },

    copyCode: async function() {
        if (!this.selected || this.selected.status !== 'issued') return;
        var root = this.root;
        var value = this.groupedCode(this.selected.code);
        try {
            await navigator.clipboard.writeText(value);
            if (this.active(root)) this.feedback('gc-detail-feedback', 'Код скопирован.');
        } catch (e) {
            if (this.active(root)) this.feedback('gc-detail-feedback', 'Код: ' + value + ' (можно выделить и скопировать)');
        }
    },

    print: async function() {
        var root = this.root, row = this.selected;
        if (!this.active(root) || this.printing || this.redeeming || !row || row.status !== 'issued') return;
        this.printing = true;
        this.updateActions();
        this.feedback('gc-detail-feedback', 'Проверяем состояние перед печатью...');
        var result = await this.request('GET', '/' + Number(row.id), null);
        if (!this.active(root)) return;
        if (!this.selected || this.selected.id !== row.id || !this.element('gc-detail-dialog').open) {
            this.printing = false;
            return;
        }
        if (result.response.error || !result.response.data || result.response.data.status !== 'issued') {
            this.printing = false;
            if (result.response.data) this.showDetail(result.response.data, null);
            this.updateActions();
            this.feedback('gc-detail-feedback', result.response.data?.status === 'expired'
                ? 'Срок действия сертификата истёк. Печать недоступна.'
                : 'Сертификат не подтверждён как действующий. Печать недоступна.', true);
            this.loadList();
            return;
        }
        this.selected = result.response.data;
        if (!this.renderCard(this.selected)) {
            this.printing = false;
            this.updateActions();
            this.feedback('gc-detail-feedback', 'Не удалось сформировать QR для печати.', true);
            return;
        }
        var copy = this.cloneCardForPrint();
        var sheet = document.createElement('div');
        sheet.className = 'gc-print-sheet';
        sheet.append(copy);
        var style = document.createElement('style');
        style.textContent = '@page { size: 210mm 99mm; margin: 0; }';
        document.head.append(style);
        document.body.append(sheet);
        document.body.classList.add('gc-printing');
        var self = this, timer;
        var cleanup = function() {
            window.removeEventListener('afterprint', cleanup);
            clearTimeout(timer);
            sheet.remove();
            style.remove();
            document.body.classList.remove('gc-printing');
            if (self.printCleanup === cleanup) self.printCleanup = null;
            self.printing = false;
            if (self.active(root) && self.selected) self.updateActions();
        };
        this.printCleanup = cleanup;
        window.addEventListener('afterprint', cleanup, {once:true});
        try {
            // Font and image must be ready before invoking system Print / Save as PDF.
            var img = copy.querySelector('img');
            if (img && typeof img.decode === 'function') await img.decode();
            if (document.fonts && document.fonts.ready) await document.fonts.ready;
            if (!this.active(root) || this.printCleanup !== cleanup) return;
            this.feedback('gc-detail-feedback', 'В диалоге печати выберите сохранение в PDF или принтер.');
            timer = setTimeout(cleanup, 120000);
            window.print();
        } catch (e) {
            cleanup();
            if (this.active(root)) this.feedback('gc-detail-feedback', 'Не удалось подготовить сертификат к печати.', true);
        }
    },

    openCamera: async function() {
        var root = this.root;
        if (!this.active(root)) return;
        if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            this.feedback('gc-lookup-feedback', 'Камера доступна через HTTPS или localhost. Можно загрузить фото либо ввести код.', true);
            return;
        }
        if (typeof jsQR !== 'function') {
            this.feedback('gc-lookup-feedback', 'Не удалось загрузить сканер QR. Введите код вручную.', true);
            return;
        }
        this.stopCamera();
        var version = this.scanVersion;
        var dialog = this.element('gc-camera-dialog');
        dialog.showModal();
        this.video = this.element('gc-video');
        this.feedback('gc-camera-feedback', 'Запрашиваем доступ к камере...');
        var stream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}},audio:false});
            if (!this.active(root) || version !== this.scanVersion || !dialog.open) {
                stream.getTracks().forEach(function(track) { track.stop(); });
                return;
            }
            this.stream = stream;
            this.video.srcObject = stream;
            await this.video.play();
            if (!this.active(root) || version !== this.scanVersion || !dialog.open) return;
            this.feedback('gc-camera-feedback', 'Наведите камеру на QR-код.');
            this.scanFrames(root, version);
        } catch (e) {
            if (stream) stream.getTracks().forEach(function(track) { track.stop(); });
            if (!this.active(root) || version !== this.scanVersion) return;
            this.stopCamera();
            this.feedback('gc-camera-feedback', 'Камера недоступна или разрешение отклонено. Закройте окно и загрузите фото или введите код.', true);
        }
    },

    scanFrames: function(root, version) {
        var self = this, canvas = document.createElement('canvas');
        var context = canvas.getContext('2d', {willReadFrequently:true});
        if (!context) { this.stopCamera(); this.feedback('gc-camera-feedback', 'Сканер недоступен. Используйте фото или код.', true); return; }
        var last = 0;
        var tick = function(now) {
            if (!self.active(root) || version !== self.scanVersion || !self.video || !self.element('gc-camera-dialog').open) return;
            var video = self.video;
            if (now - last >= 140 && video.readyState >= 2 && video.videoWidth > 0) {
                last = now;
                try {
                    var scale = Math.min(1, 960 / Math.max(video.videoWidth, video.videoHeight));
                    var width = Math.max(1, Math.round(video.videoWidth * scale));
                    var height = Math.max(1, Math.round(video.videoHeight * scale));
                    if (canvas.width !== width || canvas.height !== height) { canvas.width = width; canvas.height = height; }
                    context.drawImage(video, 0, 0, width, height);
                    var pixels = context.getImageData(0, 0, width, height);
                    var found = jsQR(pixels.data, width, height, {inversionAttempts:'dontInvert'});
                    if (found) {
                        if (self.validQr(found.data)) {
                            self.closeCamera();
                            self.lookup(found.data);
                            return;
                        }
                        self.feedback('gc-camera-feedback', 'Это не подписанный QR сертификата Soroush. Наведите на нужный код.', true);
                    }
                } catch (e) {
                    self.stopCamera();
                    self.feedback('gc-camera-feedback', 'Не удалось обработать кадр. Используйте фото или код.', true);
                    return;
                }
            }
            self.frame = requestAnimationFrame(tick);
        };
        this.frame = requestAnimationFrame(tick);
    },

    stopCamera: function() {
        this.scanVersion++;
        if (this.frame !== null) cancelAnimationFrame(this.frame);
        this.frame = null;
        if (this.stream) this.stream.getTracks().forEach(function(track) { track.stop(); });
        this.stream = null;
        if (this.video) {
            this.video.pause();
            this.video.srcObject = null;
        }
        this.video = null;
    },

    closeCamera: function() {
        this.stopCamera();
        var dialog = this.element('gc-camera-dialog');
        if (dialog && dialog.open) dialog.close();
    },

    readPhoto: async function(input) {
        var root = this.root, file = input.files && input.files[0];
        input.value = '';
        if (!file || !this.active(root)) return;
        if (typeof jsQR !== 'function') {
            this.feedback('gc-lookup-feedback', 'Не удалось загрузить сканер. Введите код вручную.', true);
            return;
        }
        if (!file.type.startsWith('image/') || file.size > 20 * 1024 * 1024) {
            this.feedback('gc-lookup-feedback', 'Выберите изображение до 20 МБ.', true);
            return;
        }
        var version = ++this.photoVersion;
        this.feedback('gc-lookup-feedback', 'Ищем QR на фото...');
        var url = URL.createObjectURL(file), image = new Image();
        try {
            await new Promise(function(resolve,reject) { image.onload = resolve; image.onerror = reject; image.src = url; });
            if (!this.active(root) || version !== this.photoVersion) return;
            var scale = Math.min(1, 1800 / Math.max(image.naturalWidth, image.naturalHeight));
            var width = Math.max(1, Math.round(image.naturalWidth * scale));
            var height = Math.max(1, Math.round(image.naturalHeight * scale));
            var canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            var context = canvas.getContext('2d', {willReadFrequently:true});
            if (!context) throw new Error('Canvas unavailable');
            context.fillStyle = '#fff';
            context.fillRect(0, 0, width, height);
            context.drawImage(image, 0, 0, width, height);
            var pixels = context.getImageData(0, 0, width, height);
            var result = jsQR(pixels.data, width, height, {inversionAttempts:'attemptBoth'});
            if (!result || !this.validQr(result.data)) {
                this.feedback('gc-lookup-feedback', 'Подписанный QR сертификата Soroush не распознан. Попробуйте более чёткое фото или введите код.', true);
                return;
            }
            this.lookup(result.data);
        } catch (e) {
            if (this.active(root) && version === this.photoVersion) this.feedback('gc-lookup-feedback', 'Не удалось прочитать изображение. Попробуйте обычный JPG / PNG или код.', true);
        } finally {
            URL.revokeObjectURL(url);
        }
    }
};

window.addEventListener('pagehide', function() { Certificates.stopCamera(); });
document.addEventListener('visibilitychange', function() {
    if (document.hidden && Certificates.root) Certificates.closeCamera();
});
