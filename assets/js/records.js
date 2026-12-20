import {setupStatistics} from './statistics.js';
import {setupDelete} from './record-delete.js';

const editor = document.querySelector('#record-form');
if (editor) {
    const category = editor.querySelector('#record_category');

    function toggleField(id, visible) {
        const field = editor.querySelector(id);
        const input = field.querySelector('input');
        field.hidden = !visible;
        input.disabled = !visible;
        input.required = visible;
    }

    function updateFields() {
        toggleField('#liters-field', category.value === 'fuel');
        toggleField('#amount-field', category.value !== 'mileage');
    }

    category.addEventListener('change', updateFields);
    updateFields();
}

const section = document.querySelector('[data-stats-url]');
if (section) {
    const refresh = setupStatistics(section);
    const modal = document.querySelector('#delete-record');
    if (modal) setupDelete(modal, refresh);
}
