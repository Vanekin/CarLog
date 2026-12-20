import {decimal, format, message, requestJson} from './api.js';
import {chartStatus, loadChart, renderCharts} from './charts.js';

const colors = {normal: 'text-bg-success', soon: 'text-bg-warning', due: 'service-due', overdue: 'text-bg-danger'};
const units = {
    total: ' ₽', distance: ' км', costPerKilometer: ' ₽/км', consumption: ' л/100 км',
    currentMileage: ' км', initialMileage: ' км', fuelExpenses: ' ₽', liters: ' л', averagePrice: ' ₽/л',
};

function valid(stats, carId) {
    const {car, maintenance: service, monthlyExpenses: months, categories} = stats;
    return car?.id === carId && typeof car.hasMileageConflict === 'boolean'
        && [car.initialMileage, car.currentMileage, stats.distance, stats.refuelings,
            service.interval, service.next, service.remaining, service.overdue].every(Number.isInteger)
        && (service.last === null || Number.isInteger(service.last))
        && Object.hasOwn(colors, service.state) && typeof service.fromPurchase === 'boolean'
        && [stats.total, stats.liters, stats.fuelExpenses].every(decimal)
        && [stats.averagePrice, stats.consumption, stats.costPerKilometer].every(v => v === null || decimal(v))
        && Array.isArray(months) && months.length === 12
        && months.every(m => /^\d{4}-\d{2}$/.test(m.month) && typeof m.label === 'string' && decimal(m.amount))
        && Object.keys(categories).length === 6
        && [...document.querySelectorAll('tr[data-category]')].every(tr => {
            const row = categories[tr.dataset.category];
            return typeof row?.name === 'string' && decimal(row.amount) && decimal(row.percentage);
        });
}

function updateText(stats) {
    const values = {...stats, ...stats.car};
    document.querySelectorAll('[data-stat]').forEach(node => {
        const key = node.dataset.stat;
        const value = values[key];
        node.textContent = key === 'refuelings' ? value : format(value, units[key]);
        if (node.closest('#metrics')) {
            node.classList.toggle('text-body-secondary', value === null);
            node.classList.toggle('fs-5', value !== null);
            node.classList.toggle('fw-semibold', value !== null);
        }
    });
    const warning = document.querySelector('#mileage-conflict');
    warning.hidden = !stats.car.hasMileageConflict;
    warning.classList.toggle('alert-warning', !warning.hidden);

    const service = stats.maintenance;
    document.querySelectorAll('[data-service]').forEach(node => {
        const value = service[node.dataset.service];
        node.textContent = value === null ? 'Нет данных' : format(value, ' км');
    });
    const badge = document.querySelector('#statistics [data-maintenance]');
    badge.classList.remove(...Object.values(colors));
    badge.classList.add(colors[service.state]);
    badge.dataset.maintenance = service.state;
    badge.textContent = service.state === 'due' ? 'Пора пройти ТО'
        : service.state === 'overdue' ? 'ТО просрочено на ' + format(service.overdue, ' км')
        : 'До ТО ' + format(service.remaining, ' км');
    document.querySelector('[data-purchase-note]').hidden = !service.fromPurchase;
    document.querySelectorAll('tr[data-category]').forEach(tr => {
        const row = stats.categories[tr.dataset.category];
        tr.cells[1].textContent = format(row.amount, ' ₽');
        tr.cells[2].textContent = format(row.percentage, '%');
    });
}

export function setupStatistics(section) {
    const panel = section.querySelector('#statistics');
    const charts = panel.querySelector('[data-charts]');
    const errorBox = section.querySelector('[data-stats-error]');
    charts.hidden = false;
    let generation = 0;
    let loading = false;
    let data = null;
    let rendered = false;
    let needsRefresh = false;

    async function load(afterDelete = false) {
        if (afterDelete) {
            data = null;
            rendered = false;
            needsRefresh = true;
        } else if (loading || rendered) {
            return;
        }
        const current = ++generation;
        loading = true;
        errorBox.hidden = true;
        chartStatus('Загрузка графика…');
        try {
            if (!data) {
                const stats = await requestJson(section.dataset.statsUrl);
                if (current !== generation) return;
                if (!valid(stats, Number(section.dataset.carId))) throw new Error();
                updateText(stats);
                data = stats;
                needsRefresh = false;
            }
            if (!panel.classList.contains('show')) return;
            await loadChart(charts.dataset.charts);
            if (current !== generation || !panel.classList.contains('show')) return;
            renderCharts(data);
            rendered = true;
        } catch (error) {
            if (current !== generation) return;
            const problem = message(error, data ? 'Не удалось построить графики.' : 'Не удалось загрузить данные графика.');
            chartStatus(problem);
            errorBox.querySelector('span').textContent = needsRefresh
                ? 'Запись удалена, но обновить статистику не удалось. Обновите страницу или повторите загрузку данных. '
                    + message(error, '')
                : problem;
            errorBox.hidden = false;
            if (needsRefresh) errorBox.scrollIntoView({block: 'nearest'});
        } finally {
            if (current === generation) loading = false;
        }
    }

    panel.addEventListener('shown.bs.collapse', () => load());
    errorBox.querySelector('button').addEventListener('click', () => load());
    return () => load(true);
}
