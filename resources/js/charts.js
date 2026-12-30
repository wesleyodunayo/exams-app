/*
 * Charts, drawn with Chart.js from a description the server writes on the canvas (x-chart):
 *
 *   { type: 'bar' | 'hbar' | 'line' | 'doughnut', labels: [...], stacked: false, unit: '%', max: 100, slant: false,
 *     centre: 'Booked', series: [{ label: 'Passed', data: [...], colour: 1..6 | 'good' | 'warn' | 'bad' | 'muted' }] }
 *
 * A series' colour may also be a list, one per bar or ring segment, for a chart of separate things.
 *
 * Colours come from the CSS variables in app.css (--chart-*), so a chart follows light and dark mode
 * and is drawn again when the theme switch changes it. Each chart also has a table view under it.
 */
import { ArcElement, BarController, BarElement, CategoryScale, Chart, DoughnutController, Filler, Legend, LinearScale, LineController, LineElement, PointElement, Tooltip } from 'chart.js';

Chart.register(ArcElement, BarController, BarElement, CategoryScale, DoughnutController, Filler, Legend, LinearScale, LineController, LineElement, PointElement, Tooltip);

const drawn = new Map();

function token(name) {
    return getComputedStyle(document.documentElement).getPropertyValue(`--chart-${name}`).trim();
}

function colourOf(colour, index) {
    if (Array.isArray(colour)) {
        return colour.map((c, i) => token(c ?? i + 1) || token(1));
    }

    return token(colour ?? index + 1) || token(1);
}

function withAlpha(hex, alpha) {
    const value = hex.replace('#', '');
    const [r, g, b] = [0, 2, 4].map((i) => parseInt(value.slice(i, i + 2), 16));

    return `rgba(${r}, ${g}, ${b}, ${alpha})`;
}

function formatted(value, unit) {
    const number = typeof value === 'number' ? value.toLocaleString(undefined, { maximumFractionDigits: 1 }) : value;

    return unit === '%' ? `${number}%` : unit ? `${number} ${unit}` : number;
}

function config(spec) {
    const horizontal = spec.type === 'hbar';
    const line = spec.type === 'line';
    const ink = token('ink');
    const ink2 = token('ink-2');
    const grid = token('grid');
    const surface = token('surface');
    const many = spec.series.length > 1;

    if (spec.type === 'doughnut') {
        return doughnut(spec, { ink, ink2, surface });
    }

    const datasets = spec.series.map((series, index) => {
        const colour = colourOf(series.colour, index);

        return line
            ? {
                  label: series.label,
                  data: series.data,
                  borderColor: colour,
                  backgroundColor: many ? colour : withAlpha(colour, 0.12),
                  fill: !many,
                  borderWidth: 2,
                  tension: 0.3,
                  pointRadius: series.data.length > 24 ? 0 : 3,
                  pointHoverRadius: 5,
                  pointBackgroundColor: colour,
                  pointBorderColor: surface,
                  pointBorderWidth: 2,
              }
            : {
                  label: series.label,
                  data: series.data,
                  backgroundColor: colour,
                  hoverBackgroundColor: colour,
                  borderColor: surface,
                  borderWidth: spec.stacked ? { [horizontal ? 'left' : 'bottom']: 2 } : 0,
                  borderRadius: 4,
                  borderSkipped: spec.stacked ? false : 'start',
                  maxBarThickness: 32,
                  categoryPercentage: 0.7,
                  barPercentage: many && !spec.stacked ? 0.9 : 1,
              };
    });

    const valueAxis = {
        beginAtZero: true,
        stacked: Boolean(spec.stacked),
        max: spec.max ?? undefined,
        border: { display: false },
        grid: { color: grid, drawTicks: false },
        ticks: { color: ink2, padding: 8, precision: 0, maxTicksLimit: 6, callback: (value) => formatted(value, spec.unit) },
    };
    const categoryAxis = {
        stacked: Boolean(spec.stacked),
        border: { color: grid },
        grid: { display: false },
        ticks: {
            color: ink2,
            padding: 6,
            autoSkipPadding: 12,
            // A handful of named steps are all worth reading; only long runs (months, bands) may thin out
            autoSkip: spec.labels.length > 7,
            maxRotation: spec.slant || spec.labels.length <= 7 ? 35 : 0,
            minRotation: spec.slant ? 35 : 0,
            // Long names are shortened; the tooltip and the table view keep them whole
            callback(value) {
                const label = String(this.getLabelForValue(value));
                const most = horizontal ? 22 : spec.slant ? 18 : Infinity;

                return label.length > most ? `${label.slice(0, most - 1).trimEnd()}…` : label;
            },
        },
    };

    return {
        type: line ? 'line' : 'bar',
        data: { labels: spec.labels, datasets },
        options: {
            indexAxis: horizontal ? 'y' : 'x',
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 350 },
            interaction: { mode: 'index', intersect: false, axis: horizontal ? 'y' : 'x' },
            font: { family: getComputedStyle(document.body).fontFamily },
            scales: horizontal ? { x: valueAxis, y: categoryAxis } : { x: categoryAxis, y: valueAxis },
            plugins: {
                legend: {
                    display: many,
                    position: 'bottom',
                    align: 'center',
                    labels: { color: ink, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, boxHeight: 8, padding: 14 },
                },
                tooltip: {
                    backgroundColor: ink,
                    titleColor: surface,
                    bodyColor: surface,
                    padding: 10,
                    cornerRadius: 8,
                    boxPadding: 4,
                    usePointStyle: true,
                    callbacks: { label: (item) => ` ${item.dataset.label}: ${formatted(item.raw, spec.unit)}` },
                },
            },
        },
    };
}

/**
 * A ring of the parts of a whole, with the total in the middle. Its key, with each part's count and
 * share, is written by x-chart beside it, so Chart.js draws no legend of its own.
 */
function doughnut(spec, { ink, ink2, surface }) {
    const series = spec.series[0];
    const total = series.data.reduce((sum, value) => sum + Number(value), 0);

    const centre = {
        id: 'centreTotal',
        afterDraw(chart) {
            const { ctx, chartArea } = chart;
            const x = (chartArea.left + chartArea.right) / 2;
            const y = (chartArea.top + chartArea.bottom) / 2;
            const family = getComputedStyle(document.body).fontFamily;

            ctx.save();
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = ink;
            ctx.font = `700 26px ${family}`;
            ctx.fillText(total.toLocaleString(), x, spec.centre ? y - 8 : y);
            if (spec.centre) {
                ctx.fillStyle = ink2;
                ctx.font = `500 12px ${family}`;
                ctx.fillText(spec.centre, x, y + 16);
            }
            ctx.restore();
        },
    };

    return {
        type: 'doughnut',
        data: {
            labels: spec.labels,
            datasets: [{ label: series.label, data: series.data, backgroundColor: colourOf(series.colour, 0), borderColor: surface, borderWidth: 2, hoverOffset: 4 }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '64%',
            animation: { duration: 350 },
            layout: { padding: 6 },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: ink,
                    titleColor: surface,
                    bodyColor: surface,
                    padding: 10,
                    cornerRadius: 8,
                    boxPadding: 4,
                    usePointStyle: true,
                    callbacks: { label: (item) => ` ${item.label}: ${Number(item.raw).toLocaleString()} (${total ? Math.round((item.raw / total) * 100) : 0}%)` },
                },
            },
        },
        plugins: [centre],
    };
}

function draw(canvas) {
    drawn.get(canvas)?.destroy();

    const spec = JSON.parse(canvas.dataset.chart);
    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    const settings = config(spec);
    // Charts that are redrawn every few seconds (the live sitting view) do not grow in each time
    if (canvas.closest('[data-chart-still]')) {
        settings.options.animation = false;
    }
    drawn.set(canvas, new Chart(canvas, settings));
}

/** Draw every chart under root, replacing any drawn before on the same canvas. */
export function drawCharts(root = document) {
    // Canvases that were swapped out of the page are let go
    for (const [canvas, chart] of drawn) {
        if (!canvas.isConnected) {
            chart.destroy();
            drawn.delete(canvas);
        }
    }

    root.querySelectorAll('canvas[data-chart]').forEach(draw);
}

window.addEventListener('ems:theme', () => drawn.forEach((_, canvas) => draw(canvas)));
