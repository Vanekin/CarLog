export async function requestJson(url, options = {}) {
    // Завершаем ожидание ответа. Операция на сервере уже могла выполниться.
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 20000);
    try {
        const response = await fetch(url, {
            ...options,
            headers: {Accept: 'application/json', ...options.headers},
            signal: controller.signal,
            cache: 'no-store',
            redirect: 'error',
        });
        const type = response.headers.get('content-type')?.split(';')[0].trim().toLowerCase();
        if (type !== 'application/json') throw new Error();

        const result = await response.json();
        if (!response.ok || response.status !== 200 || !result || result.error) {
            throw new Error('API', {cause: response.status});
        }
        return result;
    } finally {
        clearTimeout(timer);
    }
}

export function message(error, fallback) {
    return ({
        401: 'Ваша сессия завершена. Войдите в систему повторно.',
        403: 'Нет доступа или форма устарела.',
        404: 'Запись или автомобиль не найдены.',
        409: 'Запись изменилась.',
        422: 'Проверьте параметры фильтра.',
    })[error.cause] ?? fallback;
}

export function decimal(value) {
    return typeof value === 'string' && /^\d+\.\d{2}$/.test(value);
}

// Группируем цифры без преобразования точной строки в число.
export function format(value, unit = '') {
    if (value === null) return 'Недостаточно данных';
    return String(value).replace(/\B(?=(\d{3})+(?!\d))/g, ' ').replace('.', ',') + unit;
}
