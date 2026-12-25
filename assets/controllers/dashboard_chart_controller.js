import { Controller } from '@hotwired/stimulus';
import { visit } from '@hotwired/turbo';
import { ArcElement, BarController, BarElement, CategoryScale, Chart, LinearScale, LineController, LineElement, PieController, PointElement, Tooltip } from 'chart.js';

Chart.register(ArcElement, BarController, BarElement, CategoryScale, LinearScale, LineController, LineElement, PieController, PointElement, Tooltip);

/* stimulusFetch: 'lazy' */
/*
 * The drawing of a chart tile (templates/dashboard/tile.html.twig) with Chart.js. Its values come
 * with their texts, in the reader's formats, and with the page of the records behind each, which a
 * click opens. The same values, with the same links, are in the table next to it.
 *
 * The colors are the page's own (--md-chart-*, --gv-*): read when it is drawn, and again when the
 * theme changes. It is drawn with a movement but when the page refreshes by itself (dashboard-refresh).
 */
export default class extends Controller {
    static targets = ['canvas'];
    static values = { type: String, across: Boolean, label: String, points: Array };

    connect() {
        this.draw = this.draw.bind(this);
        this.scheme = window.matchMedia('(prefers-color-scheme: dark)');
        this.scheme.addEventListener('change', this.draw);
        this.theme = new MutationObserver(this.draw);
        this.theme.observe(document.documentElement, { attributes: true, attributeFilter: ['data-gv-theme'] });
        this.draw();
    }

    disconnect() {
        this.scheme.removeEventListener('change', this.draw);
        this.theme.disconnect();
        this.chart?.destroy();
        this.chart = null;
    }

    draw() {
        const first = !this.chart;
        this.chart?.destroy();
        const pie = 'pie' === this.typeValue;
        this.chart = new Chart(this.canvasTarget, {
            type: this.typeValue,
            data: {
                labels: this.pointsValue.map((point) => point.label),
                datasets: [{ label: this.labelValue, data: this.pointsValue.map((point) => point.value), ...this.marks() }],
            },
            options: {
                maintainAspectRatio: false,
                animation: first && !this.element.closest('[data-quiet]') && !window.matchMedia('(prefers-reduced-motion: reduce)').matches ? { duration: 300 } : false,
                indexAxis: this.acrossValue ? 'y' : 'x',
                // The whole band of a bar or a point answers, not the mark alone.
                interaction: pie ? { mode: 'nearest', intersect: true } : { mode: 'index', axis: this.acrossValue ? 'y' : 'x', intersect: false },
                scales: pie ? {} : this.scales(),
                plugins: { tooltip: this.tooltip() },
                onClick: (event, elements) => this.open(event, elements),
                onHover: (event, elements) => {
                    this.canvasTarget.style.cursor = this.url(elements) ? 'pointer' : 'default';
                },
            },
        });
    }

    marks() {
        const surface = this.color('--gv-color-bg');
        if ('pie' === this.typeValue) {
            return {
                backgroundColor: this.pointsValue.map((point) => this.color(`--md-chart-${point.slot}`)),
                borderColor: surface,
                // A slice alone has no other to be told from.
                borderWidth: this.pointsValue.length > 1 ? 2 : 0,
                hoverOffset: 4,
            };
        }
        const accent = this.color('--gv-color-primary');
        if ('line' === this.typeValue) {
            return {
                borderColor: accent,
                borderWidth: 2,
                borderJoinStyle: 'round',
                borderCapStyle: 'round',
                pointBackgroundColor: accent,
                pointBorderColor: surface,
                pointBorderWidth: 2,
                // Many points would hide their line: they then show under the pointer.
                pointRadius: this.pointsValue.length > 40 ? 0 : 5,
                pointHoverRadius: 6,
            };
        }

        return { backgroundColor: accent, maxBarThickness: 24, borderRadius: 4 };
    }

    scales() {
        const text = this.color('--gv-color-text-muted');
        const line = this.color('--gv-color-border');
        const number = new Intl.NumberFormat(document.documentElement.lang || undefined, { notation: 'compact', maximumFractionDigits: 1 });
        const plain = new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: 2 });
        const labels = this.pointsValue.map((point) => point.label);
        const values = {
            beginAtZero: true,
            grid: { color: line, drawTicks: false },
            border: { display: false },
            ticks: { color: text, padding: 6, maxTicksLimit: 6, precision: this.pointsValue.every((point) => Number.isInteger(point.value ?? 0)) ? 0 : undefined, callback: (value) => (Math.abs(value) >= 10000 ? number : plain).format(value) },
        };
        const names = {
            grid: { display: false },
            border: { color: line },
            ticks: {
                color: text,
                maxRotation: 0,
                autoSkip: !this.acrossValue,
                autoSkipPadding: 12,
                callback: (value, index) => (this.acrossValue && labels[index].length > 24 ? `${labels[index].slice(0, 23)}…` : labels[index]),
            },
        };

        return this.acrossValue ? { x: values, y: names } : { x: names, y: values };
    }

    tooltip() {
        return {
            backgroundColor: this.color('--gv-color-bg'),
            titleColor: this.color('--gv-color-text'),
            bodyColor: this.color('--gv-color-text'),
            borderColor: this.color('--gv-color-border'),
            borderWidth: 1,
            padding: 10,
            displayColors: 'pie' === this.typeValue,
            callbacks: {
                title: (items) => (items[0] ? this.pointsValue[items[0].dataIndex].label : ''),
                label: (item) => `${this.labelValue}: ${this.pointsValue[item.dataIndex].text || '—'}`,
            },
        };
    }

    open(event, elements) {
        const url = this.url(elements);
        if (!url) {
            return;
        }
        if (event.native?.ctrlKey || event.native?.metaKey) {
            window.open(url, '_blank', 'noopener');
        } else {
            visit(url);
        }
    }

    url(elements) {
        return elements[0] ? this.pointsValue[elements[0].index].url : null;
    }

    /*
     * A custom property as a color a canvas takes: written light-dark(…), it is only worked out on
     * an element that uses it.
     */
    color(name) {
        this.element.style.color = `var(${name})`;
        const color = getComputedStyle(this.element).color;
        this.element.style.color = '';

        return color;
    }
}
