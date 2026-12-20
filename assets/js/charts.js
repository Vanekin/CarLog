import {format} from './api.js';

const colors = {
    fuel: '#438df9', repair: '#ed6472', maintenance: '#34b981',
    insurance: '#a882ef', fine: '#ff973d', other: '#95a1b2',
};
const ink = '#d7dce5';
const grid = {color: '#373f49'};

// Один локальный UMD-скрипт. После сетевого сбоя загрузку можно повторить.
let library;
export function loadChart(url) {
    if (!library) {
        library = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = url;
            script.onload = () => window.Chart ? resolve() : reject(new Error());
            script.onerror = () => {
                script.remove();
                reject(new Error());
            };
            document.head.append(script);
        }).catch(error => {
            library = null;
            throw error;
        });
    }
    return library;
}

export function chartStatus(text) {
    document.querySelectorAll('[data-chart]').forEach(area => {
        area.querySelector('canvas').hidden = true;
        const status = area.querySelector('p');
        status.hidden = false;
        status.textContent = text;
    });
}

function draw(key, rows, type) {
    const area = document.querySelector('[data-chart="' + key + '"]');
    const canvas = area.querySelector('canvas');
    const status = area.querySelector('p');
    const chart = window.Chart.getChart(canvas);
    const bar = type === 'bar';
    const empty = rows.every(row => row.amount === '0.00');
    canvas.hidden = empty;
    status.hidden = !empty;
    if (empty) {
        chart?.destroy();
        status.textContent = 'Нет данных для построения графика';
        return;
    }

    const data = {
        labels: rows.map(row => bar ? row.label : row.name),
        datasets: [{
            data: rows.map(row => Number(row.amount)),
            backgroundColor: bar ? colors.fuel : rows.map(row => colors[row.slug]),
            borderColor: '#222830',
            borderWidth: bar ? 0 : 2,
        }],
    };
    const plugins = {
        legend: {
            display: !bar, position: 'bottom',
            labels: {color: ink, boxWidth: 12, padding: 14},
            onClick: () => {},
        },
        tooltip: {
            callbacks: {
                title: items => items[0].label,
                label: item => {
                    const row = rows[item.dataIndex];
                    return format(row.amount, ' ₽') + (bar ? '' : ' · ' + format(row.percentage, '%'));
                },
            },
        },
    };
    if (chart) {
        chart.data = data;
        chart.options.plugins = plugins;
        chart.resize();
        chart.update('none');
        return;
    }
    const options = {responsive: true, maintainAspectRatio: false, animation: false, plugins};
    if (bar) {
        options.scales = {
            x: {grid: {display: false}, ticks: {color: ink, autoSkip: false, maxRotation: 55}},
            y: {beginAtZero: true, grid, ticks: {color: ink, callback: value => value.toLocaleString('ru-RU') + ' ₽'}},
        };
    }
    new window.Chart(canvas, {type, data, options});
}

export function renderCharts(stats) {
    draw('monthly', stats.monthlyExpenses, 'bar');
    const categories = Object.entries(stats.categories).map(([slug, row]) => ({slug, ...row}));
    draw('categories', categories, 'doughnut');
}
