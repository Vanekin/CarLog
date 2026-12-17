import '../bootstrap/bootstrap.bundle.min.js';

const modal = document.querySelector('.modal[data-show-errors]');
if (modal) {
    window.bootstrap.Modal.getOrCreateInstance(modal).show();
}
