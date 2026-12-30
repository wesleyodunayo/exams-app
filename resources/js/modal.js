/*
 * Pop-up forms (resources/views/components/modal-form.blade.php).
 *
 * A button with data-modal-open="add-category" opens the box with that id; Escape or the close
 * button shuts it. Each form in a box sends a hidden "_modal" field with the box's id, so that when
 * the form comes back with errors the page knows which box to open again.
 */
function openModal(dialog) {
    if (dialog.open) {
        return;
    }
    dialog.showModal();
    const first = dialog.querySelector('[aria-invalid="true"], input:not([type="hidden"]):not([disabled]), select, textarea');
    first?.focus();
}

document.addEventListener('click', (event) => {
    const opener = event.target.closest('[data-modal-open]');
    if (opener) {
        const dialog = document.getElementById(opener.dataset.modalOpen);
        if (dialog) {
            event.preventDefault();
            openModal(dialog);
        }
        return;
    }

    const closer = event.target.closest('[data-modal-close]');
    if (closer) {
        closer.closest('dialog')?.close();
    }
});

document.querySelectorAll('dialog[data-modal]').forEach((dialog) => {
    dialog.querySelectorAll('form').forEach((form) => {
        if (!form.querySelector('input[name="_modal"]')) {
            const marker = document.createElement('input');
            marker.type = 'hidden';
            marker.name = '_modal';
            marker.value = dialog.id;
            form.append(marker);
        }
    });

    if (dialog.hasAttribute('data-modal-start-open')) {
        openModal(dialog);
    }
});
