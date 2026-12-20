import {decimal, format, message, requestJson} from './api.js';

function localUrl(url) {
    return typeof url === 'string' && url.startsWith('/') && new URL(url, location.href).origin === location.origin;
}

function recordRow(template, item) {
    if (!Number.isInteger(item.id) || !Number.isInteger(item.mileage) || !decimal(item.amount)
        || (item.liters !== null && !decimal(item.liters)) || !/^\d{4}-\d{2}-\d{2}$/.test(item.date)
        || ![item.editUrl, item.apiUrl, item.deleteUrl].every(localUrl)
        || ![item.category, item.slug, item.token].every(value => typeof value === 'string' && value)
        || (item.description !== null && typeof item.description !== 'string')) {
        throw new Error();
    }
    const row = template.cloneNode(true);
    row.dataset.record = item.id;
    row.querySelector('noscript')?.remove();
    const date = item.date.split('-').reverse().join('.');
    const mileage = format(item.mileage, ' км');
    const values = [date, item.category, mileage, item.slug === 'mileage' ? '—' : format(item.amount, ' ₽'),
        item.liters === null ? '—' : format(item.liters, ' л'), item.description ?? '—'];
    values.forEach((value, index) => row.cells[index].textContent = value);
    row.querySelector('a').href = item.editUrl;
    Object.assign(row.querySelector('button').dataset, {
        action: item.deleteUrl, apiUrl: item.apiUrl, token: item.token,
        label: '«' + item.category + '» от ' + date + ' (' + mileage + ')',
    });
    return row;
}

function pagination(container, url, page, pages) {
    container.replaceChildren();
    if (pages <= 1) return;
    const nav = document.createElement('nav');
    nav.className = 'mt-3 d-flex justify-content-center align-items-center gap-3';
    nav.setAttribute('aria-label', 'Страницы истории');
    function link(number, label) {
        const a = document.createElement('a');
        const target = new URL(url);
        target.searchParams.set('page', number);
        target.hash = 'history';
        a.href = target;
        a.textContent = label;
        nav.append(a);
    }
    if (page > 1) link(page - 1, 'Назад');
    nav.append('Страница ' + page + ' из ' + pages);
    if (page < pages) link(page + 1, 'Далее');
    container.append(nav);
}

function historyUrl() {
    const url = new URL(document.querySelector('#history').dataset.url, location.href);
    // Как в PHP, для повторяющихся параметров сохраняем последнее значение.
    for (const [key, value] of new URLSearchParams(location.search)) {
        url.searchParams.set(key, value);
    }
    url.hash = location.hash;
    return url;
}

function showHistory({items, total, expenses, page, pages}) {
    if (!Array.isArray(items) || ![total, page, pages].every(Number.isInteger) || !decimal(expenses)
        || page < 1 || page > pages || (items.length === 0) !== (total === 0)) throw new Error();

    const section = document.querySelector('#history');
    const body = section.querySelector('tbody');
    const rows = items.map(item => recordRow(body.rows[0], item));
    const url = historyUrl();
    if (url.searchParams.has('page') || page > 1) url.searchParams.set('page', page);
    history.replaceState(history.state, '', url);
    section.querySelector('[data-count]').textContent = 'Найдено записей: ' + total;
    section.querySelector('#filtered-expenses').textContent = 'Сумма расходов по фильтру: ' + format(expenses, ' ₽');
    pagination(section.querySelector('[data-pagination]'), url, page, pages);
    body.replaceChildren(...rows);
    if (!total) {
        const empty = document.createElement('div');
        empty.className = 'card bg-body-tertiary p-4 text-center d-block';
        if (['category', 'from', 'to'].some(key => url.searchParams.get(key))) {
            empty.textContent = 'По выбранным фильтрам записи не найдены';
        } else {
            const title = document.createElement('p');
            title.textContent = 'В бортжурнале пока нет записей';
            empty.append(title, document.querySelector('[data-new-record]').cloneNode(true));
        }
        body.closest('.table-responsive').replaceWith(empty);
    }
}

export function setupDelete(modal, refresh) {
    const form = modal.querySelector('form');
    const errorBox = modal.querySelector('[role=alert]');
    const success = document.querySelector('[data-delete-success]');
    const confirm = form.querySelector('[type=submit]');
    let button;
    let busy = false;
    let timer;
    modal.addEventListener('show.bs.modal', event => {
        button = event.relatedTarget;
        form.action = button.dataset.action;
        form.elements._token.value = button.dataset.token;
        modal.querySelector('.modal-title span').textContent = button.dataset.label;
        errorBox.hidden = true;
        success.hidden = true;
    });
    modal.addEventListener('hide.bs.modal', event => {
        if (busy) event.preventDefault();
    });
    form.addEventListener('submit', async event => {
        if (!window.fetch || !window.AbortController || !button?.dataset.apiUrl) return;
        event.preventDefault();
        if (busy) return;
        busy = confirm.disabled = true;
        errorBox.hidden = true;
        let deleted = false;
        try {
            const url = new URL(button.dataset.apiUrl, location.href);
            const query = historyUrl().searchParams;
            for (const key of ['category', 'from', 'to', 'page']) {
                if (query.has(key)) url.searchParams.set(key, query.get(key));
            }
            const result = await requestJson(url, {
                method: 'DELETE', headers: {'X-CSRF-TOKEN': button.dataset.token},
            });
            if (result.deletedId !== Number(button.closest('tr').dataset.record)) throw new Error();
            deleted = true;
            success.textContent = 'Запись успешно удалена.';
            showHistory(result.history);
        } catch (error) {
            if (deleted) {
                button.closest('tr').remove();
                success.textContent = 'Запись удалена. Обновите страницу для синхронизации истории.';
            } else {
                errorBox.querySelector('span').textContent = message(error,
                    'Не удалось подтвердить удаление. Запись могла быть удалена. Проверьте историю.');
                errorBox.querySelector('a').href = historyUrl();
                errorBox.hidden = false;
            }
        } finally {
            busy = confirm.disabled = false;
        }
        if (deleted) {
            window.bootstrap.Modal.getInstance(modal).hide();
            success.hidden = false;
            clearTimeout(timer);
            timer = setTimeout(() => success.hidden = true, 4500);
            refresh();
        }
    });
}
