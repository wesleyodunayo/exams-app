/*
 * The "are you sure?" box, styled to match the app, in place of the browser's own confirm().
 *
 * In a page: put data-confirm="Delete this question?" on a form, or on the button that submits it.
 * The text up to the first "?" is the question; anything after it is said underneath. The yes button
 * takes the submitting button's words, or data-confirm-ok; it is red for deleting and other
 * actions that take something away, or when data-confirm-tone="danger".
 *
 * In a script: `if (await window.emsConfirm('Move on without an answer?', { ok: 'Move on' })) { ... }`
 */
const TAKES_AWAY = /^(delete|remove|discard|deactivate|withdraw|reset|retire|undo)/i;

const ICONS = {
    ask: '<path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3"/><path d="M12 17h.01"/><circle cx="12" cy="12" r="10"/>',
    danger: '<path d="m21.7 18-8-14a2 2 0 0 0-3.4 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
};

let box = null;

function build() {
    box = document.createElement('dialog');
    box.className = 'confirm-dialog';
    box.setAttribute('aria-labelledby', 'confirm-title');
    box.setAttribute('aria-describedby', 'confirm-text');
    box.innerHTML = `
        <form method="dialog" class="p-6">
            <div class="flex items-start gap-4">
                <span class="confirm-icon" aria-hidden="true"><svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></svg></span>
                <div class="min-w-0 pt-1.5">
                    <h2 id="confirm-title" class="text-base font-semibold leading-snug"></h2>
                    <p id="confirm-text" class="mt-1.5 text-sm text-slate-600 dark:text-slate-300"></p>
                </div>
            </div>
            <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button value="no" class="btn btn-outline" data-confirm-cancel>Cancel</button>
                <button value="yes" class="btn" data-confirm-yes></button>
            </div>
        </form>`;

    // A click on the dimmed page around the box is a "no"
    box.addEventListener('click', (event) => {
        if (event.target === box) {
            box.close('no');
        }
    });
    document.body.append(box);
}

/**
 * Ask a question; resolves true for yes, false for cancel, Escape or a click outside.
 *
 * @param {string} message
 * @param {{ ok?: string, tone?: 'danger'|null }} options
 * @returns {Promise<boolean>}
 */
export function emsConfirm(message, { ok = null, tone = null } = {}) {
    if (!box || !box.isConnected) {
        build();
    }
    if (box.open) {
        return Promise.resolve(false);
    }

    const split = message.indexOf('?');
    const question = split === -1 ? message : message.slice(0, split + 1);
    const more = split === -1 ? '' : message.slice(split + 1).trim();
    const yesLabel = (ok || 'Yes').trim();
    const danger = tone === 'danger' || (tone === null && TAKES_AWAY.test(yesLabel));

    box.dataset.tone = danger ? 'danger' : 'ask';
    box.querySelector('svg').innerHTML = danger ? ICONS.danger : ICONS.ask;
    box.querySelector('#confirm-title').textContent = question;
    const text = box.querySelector('#confirm-text');
    text.textContent = more;
    text.hidden = more === '';
    const yes = box.querySelector('[data-confirm-yes]');
    yes.textContent = yesLabel;
    yes.className = 'btn ' + (danger ? 'btn-confirm-danger' : 'btn-primary');

    box.returnValue = 'no';
    box.showModal();
    // Something that takes away starts on Cancel, so a stray Enter does no harm
    (danger ? box.querySelector('[data-confirm-cancel]') : yes).focus();

    return new Promise((resolve) => {
        box.addEventListener('close', () => resolve(box.returnValue === 'yes'), { once: true });
    });
}

window.emsConfirm = emsConfirm;

// Forms (or their buttons) marked data-confirm ask first, then send themselves once the answer is yes
document.addEventListener(
    'submit',
    (event) => {
        const form = event.target;
        const button = event.submitter;
        const message = button?.dataset.confirm ?? form.dataset.confirm;

        if (!message || form.dataset.confirmed === '1') {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        const ok = button?.dataset.confirmOk ?? form.dataset.confirmOk ?? button?.textContent;
        const tone = button?.dataset.confirmTone ?? form.dataset.confirmTone ?? null;

        emsConfirm(message, { ok, tone }).then((yes) => {
            if (!yes) {
                return;
            }
            form.dataset.confirmed = '1';
            try {
                button && button.form === form ? form.requestSubmit(button) : form.requestSubmit();
            } finally {
                delete form.dataset.confirmed;
            }
        });
    },
    true,
);
