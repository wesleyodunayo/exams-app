import './confirm.js';
import './modal.js';

/*
 * The colour theme: light, dark, or the device's setting (the default). partials/theme-head.blade.php
 * applies the saved choice before the page paints; this keeps it in step afterwards and tells
 * anything that draws in colour (the charts) with an "ems:theme" event.
 */
const KEY = 'ems-theme';
const deviceDark = window.matchMedia('(prefers-color-scheme: dark)');

function savedChoice() {
    try {
        return localStorage.getItem(KEY) || 'system';
    } catch {
        return 'system';
    }
}

function applyTheme(choice) {
    const dark = choice === 'dark' || (choice === 'system' && deviceDark.matches);
    const changed = document.documentElement.classList.contains('dark') !== dark;

    document.documentElement.classList.toggle('dark', dark);
    document.querySelectorAll('[data-theme-choice]').forEach((button) => {
        button.setAttribute('aria-pressed', String(button.dataset.themeChoice === choice));
    });

    if (changed) {
        window.dispatchEvent(new CustomEvent('ems:theme', { detail: { dark } }));
    }
}

document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-theme-choice]');
    if (!button) {
        return;
    }

    const choice = button.dataset.themeChoice;
    try {
        choice === 'system' ? localStorage.removeItem(KEY) : localStorage.setItem(KEY, choice);
    } catch {
        // Private browsing: the choice lasts for this page only
    }
    applyTheme(choice);
});

deviceDark.addEventListener('change', () => applyTheme(savedChoice()));
applyTheme(savedChoice());

/*
 * Charts load only on pages that have one. A page that swaps in new content (the live sitting view)
 * dispatches "ems:content" on what it swapped, and any charts there are drawn again.
 */
function drawChartsIn(root) {
    if (root.querySelector('[data-chart]')) {
        import('./charts.js').then(({ drawCharts }) => drawCharts(root));
    }
}

document.addEventListener('ems:content', (event) => drawChartsIn(event.target));
drawChartsIn(document);

/*
 * A university course form: the total of the credit units ticked, kept up to date as the student
 * ticks courses ([data-units] on each box, shown in [data-unit-total]).
 */
document.querySelectorAll('[data-unit-total]').forEach((total) => {
    const form = total.closest('form');
    const update = () => {
        total.textContent = [...form.querySelectorAll('input[data-units]:checked')]
            .reduce((sum, box) => sum + Number(box.dataset.units), 0);
    };
    form.addEventListener('change', update);
    update();
});
