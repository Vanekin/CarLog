const editor = document.querySelector('form[data-purchase]');
if (editor) {
    const category = editor.querySelector('#record_category');
    const date = editor.querySelector('#record_date');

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

    function updateWarning() {
        editor.querySelector('#before-purchase').hidden = !date.value || date.value >= editor.dataset.purchase;
    }

    category.addEventListener('change', updateFields);
    date.addEventListener('input', updateWarning);
    updateFields();
    updateWarning();
}

const modal = document.querySelector('#delete-record');
modal?.addEventListener('show.bs.modal', event => {
    const {action, token, label} = event.relatedTarget.dataset;
    const form = modal.querySelector('form');
    form.action = action;
    form.elements._token.value = token;
    modal.querySelector('.modal-title span').textContent = label;
});
