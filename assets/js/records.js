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

const modal = document.querySelector('#delete-record');
modal?.addEventListener('show.bs.modal', event => {
    const {action, token, label} = event.relatedTarget.dataset;
    const form = modal.querySelector('form');
    form.action = action;
    form.elements._token.value = token;
    modal.querySelector('.modal-title span').textContent = label;
});
