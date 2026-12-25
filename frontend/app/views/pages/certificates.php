<?php
$activePage = 'certificates';
require __DIR__ . '/../layout/nav.php';
?>
<main class="admin-container gc-page" id="gc-page">
    <div class="dashboard-header gc-heading">
        <div>
            <div class="gc-eyebrow">SOROUSH / GIFT CERTIFICATE</div>
            <h1>Подарочные сертификаты</h1>
            <p>Выпуск, проверка и однократное погашение.</p>
        </div>
    </div>

    <div class="gc-panels">
        <section class="gc-panel" aria-labelledby="gc-create-title">
            <h2 id="gc-create-title">Выпустить сертификат</h2>
            <p class="gc-muted">Внесите номинал после оплаты. Сертификат одноразовый, действует три календарных месяца, включая последний день.</p>
            <form id="gc-create-form">
                <div class="gc-field">
                    <label for="gc-amount">Номинал (₽)</label>
                    <input id="gc-amount" name="amount" type="number" min="0.01" max="99999999.99" step="0.01" inputmode="decimal" placeholder="Например, 3000" required>
                </div>
                <div class="gc-field">
                    <label for="gc-recipient">Для кого <span>необязательно</span></label>
                    <input id="gc-recipient" name="recipient" maxlength="100" placeholder="Имя получателя">
                </div>
                <div class="gc-field">
                    <label for="gc-comment">Комментарий для себя <span>не печатается</span></label>
                    <textarea id="gc-comment" name="comment" maxlength="500" rows="2" placeholder="Необязательно"></textarea>
                </div>
                <button class="gc-button gc-primary" id="gc-issue" type="submit">Выпустить сертификат</button>
                <p class="gc-feedback" id="gc-create-feedback" role="status" hidden></p>
            </form>
        </section>

        <section class="gc-panel" aria-labelledby="gc-verify-title">
            <h2 id="gc-verify-title">Проверить сертификат</h2>
            <p class="gc-muted">Сканирование показывает статус и номинал. Погашайте сертификат только после подтверждения суммы.</p>
            <button type="button" class="gc-button gc-primary gc-scan" id="gc-open-camera">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 9V3h6m6 0h6v6m0 6v6h-6m-6 0H3v-6M3 12h18"/><path d="M8 8h2v2H8zm6 6h2v2h-2z"/></svg>
                Сканировать QR
            </button>
            <label for="gc-photo" class="gc-button gc-secondary gc-photo-label">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="m3 17 6-5 4 4 4-5 4 5"/><circle cx="8" cy="8" r="1"/></svg>
                Загрузить фото с QR
            </label>
            <input id="gc-photo" type="file" accept="image/*" class="gc-visually-hidden">
            <div class="gc-or"><span>или введите код вручную</span></div>
            <form id="gc-lookup-form">
                <div class="gc-field">
                    <label for="gc-code">Код с сертификата <small>(32 символа, можно с пробелами и дефисами)</small></label>
                    <input id="gc-code" name="code" type="text" maxlength="80" placeholder="XXXXXXXX-XXXXXXXX-XXXXXXXX-XXXXXXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" required>
                </div>
                <button class="gc-button gc-secondary" id="gc-lookup" type="submit">Проверить по коду</button>
                <p class="gc-feedback" id="gc-lookup-feedback" role="status" hidden></p>
            </form>
            <p class="gc-note">QR подтверждается сервером. Сертификат применяется к одной записи или погашается вручную один раз. Зарезервированный, просроченный или погашенный сертификат недоступен для нового использования. Не публикуйте код до вручения.</p>
        </section>
    </div>

    <section class="gc-panel gc-register" aria-labelledby="gc-register-title">
        <div class="gc-register-header">
            <div><h2 id="gc-register-title">Реестр сертификатов</h2><p class="gc-muted" id="gc-register-summary" aria-live="polite"></p></div>
            <button class="gc-button gc-secondary" type="button" id="gc-refresh">Обновить</button>
        </div>

        <div class="gc-register-tabs" id="gc-register-tabs" role="tablist" aria-label="Категории сертификатов">
            <button type="button" role="tab" id="gc-tab-issued" data-tab="issued" aria-selected="true" aria-controls="gc-register-panel" tabindex="0"><span>Активные</span><strong id="gc-count-issued">—</strong></button>
            <button type="button" role="tab" id="gc-tab-redeemed" data-tab="redeemed" aria-selected="false" aria-controls="gc-register-panel" tabindex="-1"><span>Использованные</span><strong id="gc-count-redeemed">—</strong></button>
            <button type="button" role="tab" id="gc-tab-expired" data-tab="expired" aria-selected="false" aria-controls="gc-register-panel" tabindex="-1"><span>Просроченные</span><strong id="gc-count-expired">—</strong></button>
        </div>

        <form class="gc-register-search" id="gc-register-search" role="search">
            <label for="gc-search" class="gc-visually-hidden">Поиск сертификата по имени, номеру или коду</label>
            <input id="gc-search" type="search" maxlength="120" placeholder="Имя, № или код" autocomplete="off" spellcheck="false" aria-describedby="gc-search-hint">
            <button class="gc-button gc-secondary" type="submit" id="gc-search-submit">Найти</button>
        </form>
        <p class="gc-muted gc-search-hint" id="gc-search-hint">По имени, номеру или последним 4 знакам. Для полного кода нажмите «Найти».</p>
        <p class="gc-feedback" id="gc-register-feedback" role="status" hidden></p>

        <details class="gc-register-filters" id="gc-register-filters">
            <summary>Фильтры и сортировка</summary>
            <div class="gc-filter-grid">
                <label for="gc-filter-from">Выпущен с<input id="gc-filter-from" type="date"></label>
                <label for="gc-filter-to">Выпущен по<input id="gc-filter-to" type="date"></label>
                <label for="gc-filter-min">Номинал от, ₽<input id="gc-filter-min" type="number" min="0" max="99999999.99" step="0.01" inputmode="decimal" placeholder="Любой"></label>
                <label for="gc-filter-max">Номинал до, ₽<input id="gc-filter-max" type="number" min="0" max="99999999.99" step="0.01" inputmode="decimal" placeholder="Любой"></label>
                <label for="gc-filter-reserve">Доступность<select id="gc-filter-reserve">
                    <option value="all">Все</option><option value="free">Свободные</option><option value="reserved">С резервом</option><option value="reconcile">Требуют сверки</option>
                </select></label>
                <label for="gc-filter-sort">Сортировка<select id="gc-filter-sort">
                    <option value="newest">Сначала новые</option><option value="oldest">Сначала старые</option><option value="high">Номинал по убыванию</option><option value="low">Номинал по возрастанию</option>
                </select></label>
            </div>
        </details>

        <div class="gc-register-meta">
            <p class="gc-muted" id="gc-filter-summary" role="status"></p>
            <button class="gc-button gc-secondary gc-reset" id="gc-filter-reset" type="button" hidden>Сбросить всё</button>
        </div>
        <div id="gc-register-panel" role="tabpanel" aria-labelledby="gc-tab-issued" tabindex="0">
            <div class="gc-register-grid" id="gc-register-grid"></div>
            <p class="gc-empty" id="gc-list-message" role="status">Загрузка...</p>
            <button class="gc-button gc-secondary gc-more" id="gc-register-more" type="button" hidden>Показать ещё</button>
        </div>
    </section>

    <dialog id="gc-camera-dialog" class="gc-dialog gc-camera-dialog" aria-labelledby="gc-camera-title">
        <div class="gc-dialog-heading"><h2 id="gc-camera-title">Сканирование QR</h2><button class="gc-close" id="gc-camera-close" type="button" aria-label="Закрыть">×</button></div>
        <p class="gc-muted">Наведите камеру на QR-код сертификата.</p>
        <div class="gc-camera-view">
            <video id="gc-video" playsinline muted></video>
            <div class="gc-scan-frame" aria-hidden="true"></div>
        </div>
        <p id="gc-camera-feedback" class="gc-feedback" role="status">Запрашиваем доступ к камере...</p>
        <button id="gc-camera-cancel" class="gc-button gc-secondary" type="button">Закрыть</button>
    </dialog>

    <dialog id="gc-detail-dialog" class="gc-dialog gc-detail-dialog" aria-labelledby="gc-detail-title">
        <div class="gc-dialog-heading"><h2 id="gc-detail-title">Сертификат</h2><button class="gc-close" id="gc-detail-close" type="button" aria-label="Закрыть">×</button></div>
        <div class="gc-detail-info">
            <span class="gc-badge" id="gc-detail-status"></span>
            <div><small class="gc-muted">Исходный номинал</small><div class="gc-detail-nominal" id="gc-detail-amount"></div></div>
            <div class="gc-balance-grid">
                <div><span>Использовано</span><strong id="gc-detail-spent"></strong></div>
                <div><span>В резерве</span><strong id="gc-detail-reserved"></strong></div>
                <div><span>Доступно</span><strong id="gc-detail-available"></strong></div>
            </div>
            <dl class="gc-details">
                <div><dt>Для кого</dt><dd id="gc-detail-recipient"></dd></div>
                <div><dt>Выпущен</dt><dd id="gc-detail-issued"></dd></div>
                <div><dt>Действителен до (включительно)</dt><dd id="gc-detail-expires"></dd></div>
                <div id="gc-detail-redeemed-row" hidden><dt>Погашен</dt><dd id="gc-detail-redeemed"></dd></div>
                <div id="gc-detail-unused-row" hidden><dt>Неиспользованная сумма</dt><dd id="gc-detail-unused"></dd></div>
                <div id="gc-detail-comment-row" hidden><dt>Комментарий</dt><dd id="gc-detail-comment"></dd></div>
            </dl>
        </div>

        <section id="gc-history-wrap" class="gc-history" hidden><h3>История сертификата</h3><div id="gc-history"></div></section>
        <div id="gc-card-wrap" class="gc-card-wrap" hidden>
            <article id="gc-card" class="gc-certificate" aria-label="Макет подарочного сертификата">
                <?php require __DIR__ . '/../layout/gift_certificate_design.php'; ?>
            </article>
        </div>
        <details id="gc-qr-expand" class="gc-qr-expand" hidden>
            <summary>Увеличить QR для проверки</summary>
            <div class="gc-qr-large" id="gc-qr-large"></div>
        </details>
        <p class="gc-feedback" id="gc-detail-feedback" role="status" hidden></p>
        <div class="gc-detail-actions">
            <button id="gc-print" class="gc-button gc-secondary" type="button" hidden>Печать / сохранить PDF</button>
            <button id="gc-copy" class="gc-button gc-secondary" type="button" hidden>Копировать код</button>
            <button id="gc-redeem" class="gc-button gc-primary" type="button" hidden>Погасить сертификат</button>
            <button id="gc-detail-cancel" class="gc-button gc-secondary" type="button">Закрыть</button>
        </div>
        <section class="gc-confirm" id="gc-confirm" hidden aria-labelledby="gc-confirm-title">
            <h3 id="gc-confirm-title">На какую сумму применён сертификат?</h3>
            <p>После подтверждения код закрывается и повторно не используется. Неиспользованная сумма остаётся в истории; возврат автоматически не выполняется.</p>
            <div class="gc-field"><label for="gc-spend-amount">Сумма списания (₽)</label>
                <input id="gc-spend-amount" type="number" step="0.01" min="0.01" inputmode="decimal" placeholder="Например, 3000" required>
                <small class="gc-muted" id="gc-spend-available"></small>
                <small class="gc-muted" id="gc-spend-unused"></small>
            </div>
            <div class="gc-detail-actions">
                <button id="gc-confirm-cancel" class="gc-button gc-secondary" type="button">Отмена</button>
                <button id="gc-confirm-redeem" class="gc-button gc-danger" type="button">Подтвердить погашение</button>
            </div>
        </section>
    </dialog>
</main>
