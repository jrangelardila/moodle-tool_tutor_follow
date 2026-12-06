// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Landing dashboard of the teachers follow-up tool: charts, export menu and detail tables.
 *
 * Colours come from the CSS variables of .tfd, so following the site theme only means changing the
 * data-bs-theme attribute and drawing again. Every text that comes from the data is inserted with
 * textContent.
 *
 * @module     tool_tutor_follow/dashboard
 * @copyright  2026 Jhon Rangel <jrangelardila@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Chart from 'core/chartjs';

/**
 * Replaces {$a} and {$a->key} in a language string.
 *
 * @param {String} text
 * @param {Object|String|Number} a
 * @returns {String}
 */
const fmt = (text, a) => String(text)
    .replace(/\{\$a->(\w+)\}/g, (match, key) => (a && a[key] !== undefined ? String(a[key]) : ''))
    .replace(/\{\$a\}/g, () => String(a));

/**
 * Creates an element with classes, attributes and content.
 *
 * @param {String} tag
 * @param {Object} props
 * @param {String} props.className Classes.
 * @param {String|Number|null} props.text Text (inserted with textContent).
 * @param {Object} props.attrs Attributes.
 * @param {Array} props.children Child nodes.
 * @returns {HTMLElement}
 */
const el = (tag, {className = '', text = null, attrs = {}, children = []} = {}) => {
    const node = document.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (text !== null && text !== undefined) {
        node.textContent = String(text);
    }
    Object.entries(attrs).forEach(([key, value]) => {
        if (value !== null && value !== undefined && value !== false) {
            node.setAttribute(key, value === true ? '' : String(value));
        }
    });
    children.filter(Boolean).forEach((child) => node.append(child));
    return node;
};

/**
 * Decorative Font Awesome icon.
 *
 * @param {String} name
 * @returns {HTMLElement}
 */
const icon = (name) => el('i', {className: `fa ${name}`, attrs: {'aria-hidden': 'true'}});

/**
 * Lower case text without accents, for searching.
 *
 * @param {String} text
 * @returns {String}
 */
const fold = (text) => String(text ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

/**
 * Splits a long label into lines (Chart.js draws an array as several lines).
 *
 * @param {String} label
 * @param {Number} max Characters per line.
 * @returns {String|String[]}
 */
const wrapLabel = (label, max) => {
    if (label.length <= max) {
        return label;
    }
    const lines = [];
    label.split(' ').forEach((word) => {
        const last = lines.length - 1;
        if (last >= 0 && (lines[last] + ' ' + word).length <= max) {
            lines[last] += ' ' + word;
        } else {
            lines.push(word);
        }
    });
    return lines.slice(0, 3);
};

/**
 * One dashboard per page.
 */
class Dashboard {

    /**
     * @param {HTMLElement} root
     * @param {Boolean} withData Whether there is data to draw (false in the empty state).
     */
    constructor(root, withData) {
        this.root = root;
        this.withData = withData;
        this.charts = {};
        this.data = withData ? JSON.parse(root.querySelector('[data-region="payload"]').textContent || '{}') : {};
        this.str = this.data.strings || {};
        // The same separators Moodle uses for the language (langconfig), so the numbers drawn here match
        // the indicators formatted on the server.
        this.decsep = this.data.decsep || '.';
        this.thousandssep = this.data.thousandssep ?? ',';
        this.media = window.matchMedia('(prefers-color-scheme: dark)');
        this.tooltip = el('div', {className: 'tfd-tooltip', attrs: {role: 'presentation', hidden: true}});
        root.append(this.tooltip);
    }

    /**
     * Number with Moodle's separators for the language.
     *
     * @param {Number|null} value
     * @param {Number} decimals
     * @returns {String}
     */
    num(value, decimals = 0) {
        if (value === null || value === undefined || Number.isNaN(value)) {
            return '—';
        }
        const [integer, fraction] = Math.abs(value).toFixed(decimals).split('.');
        const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, this.thousandssep);
        return (value < 0 ? '-' : '') + grouped + (fraction ? this.decsep + fraction : '');
    }

    /**
     * Fraction as a percentage, written like the server does ("82.1 %").
     *
     * @param {Number|null} rate
     * @returns {String}
     */
    pct(rate) {
        return rate === null || rate === undefined || Number.isNaN(rate) ? '—' : `${this.num(rate * 100, 1)} %`;
    }

    /**
     * Number of days with one decimal, with its unit.
     *
     * @param {Number|null} days
     * @returns {String}
     */
    days(days) {
        return days === null || days === undefined ? '—' : fmt(this.str.days, this.num(days, 1));
    }

    /**
     * @param {String} name Without the --tfd- prefix.
     * @returns {String}
     */
    css(name) {
        return getComputedStyle(this.root).getPropertyValue(`--tfd-${name}`).trim();
    }

    /**
     * Theme, export menu and filters.
     */
    initChrome() {
        this.initTheme();
        this.initMenu();
        this.initFilters();
    }

    /**
     * Everything.
     */
    init() {
        this.initChrome();
        Chart.defaults.font.family = getComputedStyle(this.root).fontFamily;
        this.renderAll();
        this.initCardTools();
        this.initTabs();
        this.renderTables();
        this.initPrint();
        this.root.dataset.ready = '1';
    }

    // ------------------------------------------------------------------------------------------
    // Theme: follows the site (data-bs-theme on <html>); with "auto", the operating system.
    // ------------------------------------------------------------------------------------------

    /**
     * Applies the site theme and keeps following it.
     */
    initTheme() {
        this.applyTheme(false);
        const follow = () => this.applyTheme(true);
        this.media.addEventListener('change', follow);
        new MutationObserver(follow).observe(document.documentElement, {attributes: true, attributeFilter: ['data-bs-theme']});
    }

    /**
     * @returns {String} dark or light.
     */
    siteTheme() {
        const value = document.documentElement.getAttribute('data-bs-theme');
        if (value === 'dark' || value === 'light') {
            return value;
        }
        return value === 'auto' && this.media.matches ? 'dark' : 'light';
    }

    /**
     * Sets the theme and redraws if it changed.
     *
     * @param {Boolean} redraw
     * @param {String|null} force Theme to impose (for printing).
     */
    applyTheme(redraw, force = null) {
        const resolved = force || this.siteTheme();
        if (resolved === this.root.getAttribute('data-bs-theme') && this.rendered) {
            return;
        }
        this.root.setAttribute('data-bs-theme', resolved);
        if (redraw && this.withData) {
            this.renderAll();
        }
    }

    // ------------------------------------------------------------------------------------------
    // Export menu, filters and printing.
    // ------------------------------------------------------------------------------------------

    /**
     * Export drop-down (it does not depend on Bootstrap's JavaScript).
     */
    initMenu() {
        const menu = this.root.querySelector('[data-region="export-menu"]');
        const toggle = menu.querySelector('[data-action="toggle-menu"]');
        const popover = menu.querySelector('[data-region="popover"]');
        const dataset = popover.querySelector('[data-region="dataset"]');
        const help = popover.querySelector('[data-region="dataset-help"]');
        const close = (focusToggle) => {
            popover.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            if (focusToggle) {
                toggle.focus();
            }
        };
        const open = () => {
            popover.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            const first = popover.querySelector('a, select, button');
            if (first) {
                first.focus();
            }
        };
        toggle.addEventListener('click', () => (popover.hidden ? open() : close(false)));
        document.addEventListener('click', (e) => {
            if (!popover.hidden && !menu.contains(e.target)) {
                close(false);
            }
        });
        menu.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !popover.hidden) {
                e.preventDefault();
                close(true);
            }
        });
        const describe = () => {
            if (dataset && help) {
                help.textContent = dataset.selectedOptions[0]?.dataset.description || '';
            }
        };
        if (dataset) {
            dataset.addEventListener('change', describe);
            describe();
        }
        popover.addEventListener('click', (e) => {
            if (e.target.closest('[data-action="export-link"]')) {
                close(false);
            }
            if (e.target.closest('[data-action="print"]')) {
                close(false);
                window.print();
            }
        });
        popover.addEventListener('submit', () => close(false));
    }

    /**
     * The category filter applies as soon as it changes.
     */
    initFilters() {
        const form = this.root.querySelector('[data-region="filters"]');
        if (!form) {
            return;
        }
        form.addEventListener('change', (e) => {
            if (e.target.name === 'categoryid') {
                form.requestSubmit();
            }
        });
    }

    /**
     * Prints in light mode even if the dashboard is dark.
     */
    initPrint() {
        window.addEventListener('beforeprint', () => {
            if (this.root.getAttribute('data-bs-theme') === 'dark') {
                this.printing = true;
                this.applyTheme(true, 'light');
            }
            Object.values(this.charts).forEach((chart) => chart.resize());
        });
        window.addEventListener('afterprint', () => {
            if (this.printing) {
                this.printing = false;
                this.applyTheme(true);
            }
        });
    }

    // ------------------------------------------------------------------------------------------
    // Charts.
    // ------------------------------------------------------------------------------------------

    /**
     * Draws (or redraws) everything that depends on the theme.
     */
    renderAll() {
        Object.values(this.charts).forEach((chart) => chart.destroy());
        this.charts = {};
        this.renderPending();
        this.renderTurnaround();
        this.renderAccess();
        this.renderGrades();
        this.renderFeedback();
        this.rendered = true;
    }

    /**
     * @param {String} key
     * @returns {HTMLElement}
     */
    card(key) {
        return this.root.querySelector(`[data-chart="${key}"]`);
    }

    /**
     * Common tooltip options.
     *
     * @returns {Object}
     */
    tooltipOptions() {
        return {
            backgroundColor: this.css('ink'),
            titleColor: this.css('surface'),
            bodyColor: this.css('surface'),
            footerColor: this.css('surface'),
            padding: 10,
            cornerRadius: 9,
            boxPadding: 4,
            usePointStyle: true,
            titleFont: {weight: '600'},
            footerFont: {weight: '400'},
            caretSize: 5,
        };
    }

    /**
     * Plugin that paints the background, so the downloaded PNG is not transparent.
     *
     * @returns {Object}
     */
    surfacePlugin() {
        const color = this.css('surface');
        return {
            id: 'tfdSurface',
            beforeDraw: (chart) => {
                const ctx = chart.ctx;
                ctx.save();
                ctx.fillStyle = color;
                ctx.fillRect(0, 0, chart.width, chart.height);
                ctx.restore();
            },
        };
    }

    /**
     * Plugin that writes a label on top of each vertical bar.
     *
     * @param {Function} formatter (index) => text
     * @returns {Object}
     */
    topLabelPlugin(formatter) {
        const color = this.css('ink');
        const font = `600 11px ${Chart.defaults.font.family}`;
        return {
            id: 'tfdTopLabels',
            afterDatasetsDraw: (chart) => {
                const ctx = chart.ctx;
                ctx.save();
                ctx.font = font;
                ctx.fillStyle = color;
                ctx.textAlign = 'center';
                ctx.textBaseline = 'bottom';
                chart.getDatasetMeta(0).data.forEach((bar, index) => {
                    ctx.fillText(formatter(index), bar.x, Math.min(bar.y, chart.chartArea.bottom) - 4);
                });
                ctx.restore();
            },
        };
    }

    /**
     * Creates a Chart.js chart in a card.
     *
     * @param {String} key
     * @param {Object} config
     * @param {String} summary Accessible description.
     * @returns {Chart}
     */
    chart(key, config, summary) {
        const canvas = this.card(key).querySelector('canvas');
        canvas.setAttribute('aria-label', summary);
        config.plugins = [this.surfacePlugin(), ...(config.plugins || [])];
        config.options = Object.assign({
            responsive: true,
            maintainAspectRatio: false,
            animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : {duration: 450},
        }, config.options || {});
        this.charts[key] = new Chart(canvas, config);
        return this.charts[key];
    }

    /**
     * Axes of a vertical bar chart.
     *
     * @param {Number} max Highest value (for headroom above the labels).
     * @returns {Object}
     */
    verticalScales(max) {
        return {
            x: {
                grid: {display: false},
                border: {color: this.css('axis')},
                ticks: {color: this.css('ink-2'), font: {size: 11}, maxRotation: 0, autoSkip: false,
                    callback: function(value) {
                        return wrapLabel(this.getLabelForValue(value), 9);
                    }},
            },
            y: {
                beginAtZero: true,
                suggestedMax: Math.max(1, Math.ceil(max * 1.15)),
                grid: {color: this.css('grid')},
                border: {display: false},
                ticks: {color: this.css('ink-2'), precision: 0, maxTicksLimit: 5, font: {size: 11},
                    callback: (value) => this.num(value)},
            },
        };
    }

    /**
     * Ordinal ramp colours, as many as needed (from the darkest step).
     *
     * @param {Number} count
     * @returns {String[]}
     */
    ramp(count) {
        const steps = ['f1', 'f2', 'f3', 'f4', 'f5'].map((k) => this.css(k));
        return Array.from({length: count}, (v, i) => steps[Math.min(steps.length - 1,
            Math.round((i * (steps.length - 1)) / Math.max(1, count - 1)))]);
    }

    /**
     * Labels of day buckets: "≤ 1 day", "1–3 days", "> 14 days".
     *
     * @param {Number[]} bounds
     * @returns {String[]}
     */
    dayLabels(bounds) {
        const s = this.str;
        return [...bounds.map((b, i) => (i === 0 ? fmt(s.day_upto, b) : fmt(s.day_range, {from: bounds[i - 1], to: b}))),
            fmt(s.day_over, bounds[bounds.length - 1])];
    }

    /**
     * Courses with the most pending grades: graded and pending, stacked.
     */
    renderPending() {
        const s = this.str;
        const rows = this.data.courses.filter((c) => c.pending > 0).slice(0, 12);
        const shown = rows.length ? rows : this.data.courses.slice(0, 12);
        const colors = [this.css('s1'), this.css('s2')];
        const surface = this.css('surface');
        const keys = ['graded', 'pending'];
        this.chart('pending', {
            type: 'bar',
            data: {
                labels: shown.map((c) => c.fullname || c.shortname),
                datasets: keys.map((key, i) => ({
                    label: s[key],
                    data: shown.map((c) => c[key]),
                    backgroundColor: colors[i],
                    hoverBackgroundColor: colors[i],
                    borderColor: surface,
                    borderWidth: {left: 0, top: 0, bottom: 0, right: 2},
                    borderSkipped: false,
                    borderRadius: 3,
                    barPercentage: 0.7,
                    categoryPercentage: 0.9,
                })),
            },
            options: {
                indexAxis: 'y',
                interaction: {mode: 'index', axis: 'y', intersect: false},
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'start',
                        labels: {color: this.css('ink-2'), usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 10,
                            boxHeight: 10, padding: 16, font: {size: 12, weight: '500'}},
                    },
                    tooltip: Object.assign(this.tooltipOptions(), {
                        callbacks: {
                            title: (items) => (items.length ? shown[items[0].dataIndex].fullname : ''),
                            label: (item) => ` ${item.dataset.label}: ${this.num(item.parsed.x)}`,
                            footer: (items) => (items.length
                                ? `${s.gradingrate}: ${this.pct(shown[items[0].dataIndex].gradingrate)}` : ''),
                        },
                    }),
                },
                scales: {
                    x: {
                        stacked: true,
                        beginAtZero: true,
                        grid: {color: this.css('grid')},
                        border: {display: false},
                        ticks: {color: this.css('ink-2'), precision: 0, font: {size: 11}, callback: (value) => this.num(value)},
                    },
                    y: {
                        stacked: true,
                        grid: {display: false},
                        border: {display: false},
                        // One line per course and never skipped; the full name is in the tooltip.
                        ticks: {color: this.css('ink'), font: {size: 11, weight: '500'}, padding: 6, autoSkip: false,
                            callback: function(value) {
                                const label = this.getLabelForValue(value);
                                const max = this.chart.width < 480 ? 18 : 34;
                                return label.length > max ? label.slice(0, max - 1).trimEnd() + '…' : label;
                            }},
                    },
                },
            },
        }, fmt(s.summary_pending, {courses: this.num(shown.length), pending: this.num(this.data.summary.pending)}));
    }

    /**
     * Histogram of the grading turnaround.
     */
    renderTurnaround() {
        const s = this.str;
        const {bounds, counts} = this.data.turnaround;
        const labels = this.dayLabels(bounds);
        const total = counts.reduce((a, b) => a + b, 0);
        const colors = this.ramp(counts.length).reverse();
        const label = (i) => (total ? this.pct(counts[i] / total) : '');
        this.chart('turnaround', {
            type: 'bar',
            data: {labels, datasets: [{data: counts, backgroundColor: colors, hoverBackgroundColor: colors, borderRadius: 4,
                borderSkipped: 'start', barPercentage: 0.72, categoryPercentage: 0.9, minBarLength: 2}]},
            plugins: [this.topLabelPlugin(label)],
            options: {
                plugins: {
                    legend: {display: false},
                    tooltip: Object.assign(this.tooltipOptions(), {
                        displayColors: false,
                        callbacks: {
                            label: (item) => ` ${fmt(s.grades_in_bucket, this.num(item.parsed.y))}`,
                            afterLabel: (item) => ` ${this.pct(total ? counts[item.dataIndex] / total : null)} ${s.of_total}`,
                        },
                    }),
                },
                scales: this.verticalScales(Math.max(...counts, 1)),
            },
        }, fmt(s.summary_turnaround, {median: this.days(this.data.summary.mediandays), total: this.num(total)}));
    }

    /**
     * Teachers by days since their last access.
     */
    renderAccess() {
        const s = this.str;
        const {bounds, buckets, never} = this.data.access;
        const labels = [...this.dayLabels(bounds), s.never_accessed];
        const counts = [...buckets, never];
        const colors = [...this.ramp(buckets.length).reverse(), this.css('neutral')];
        const total = counts.reduce((a, b) => a + b, 0);
        this.chart('access', {
            type: 'bar',
            data: {labels, datasets: [{data: counts, backgroundColor: colors,
                hoverBackgroundColor: colors, borderRadius: 4, borderSkipped: 'start', barPercentage: 0.72,
                categoryPercentage: 0.9, minBarLength: 2}]},
            plugins: [this.topLabelPlugin((i) => (counts[i] ? this.num(counts[i]) : ''))],
            options: {
                plugins: {
                    legend: {display: false},
                    tooltip: Object.assign(this.tooltipOptions(), {
                        displayColors: false,
                        callbacks: {
                            title: (items) => (items.length ? labels[items[0].dataIndex] : ''),
                            label: (item) => ` ${fmt(s.teachers_in_bucket, this.num(item.parsed.y))}`,
                            afterLabel: (item) => ` ${this.pct(total ? counts[item.dataIndex] / total : null)} ${s.of_total}`,
                        },
                    }),
                },
                scales: this.verticalScales(Math.max(...counts, 1)),
            },
        }, fmt(s.summary_access, {total: this.num(total), inactive: this.num(this.data.summary.inactive)}));
    }

    /**
     * Grade distribution as a percentage of the maximum grade.
     */
    renderGrades() {
        const s = this.str;
        const {bounds, buckets, included, excluded} = this.data.grades;
        const labels = bounds.map((b, i) => fmt(s.grade_range, {from: b, to: i < bounds.length - 1 ? bounds[i + 1] : 100}));
        const colors = this.ramp(buckets.length).reverse();
        const subtitle = this.card('grades').querySelector('[data-region="subtitle"]');
        if (subtitle && !subtitle.dataset.base) {
            subtitle.dataset.base = subtitle.textContent;
        }
        if (subtitle) {
            subtitle.textContent = `${subtitle.dataset.base} ${fmt(s.grades_count, {included: this.num(included),
                excluded: this.num(excluded)})}`;
        }
        this.chart('grades', {
            type: 'bar',
            data: {labels, datasets: [{data: buckets, backgroundColor: colors, hoverBackgroundColor: colors, borderRadius: 4,
                borderSkipped: 'start', barPercentage: 0.72, categoryPercentage: 0.9, minBarLength: 2}]},
            plugins: [this.topLabelPlugin((i) => (included ? this.pct(buckets[i] / included) : ''))],
            options: {
                plugins: {
                    legend: {display: false},
                    tooltip: Object.assign(this.tooltipOptions(), {
                        displayColors: false,
                        callbacks: {
                            label: (item) => ` ${fmt(s.grades_in_bucket, this.num(item.parsed.y))}`,
                            afterLabel: (item) => {
                                const share = included ? buckets[item.dataIndex] / included : null;
                                return ` ${this.pct(share)} ${s.of_total}`;
                            },
                        },
                    }),
                },
                scales: this.verticalScales(Math.max(...buckets, 1)),
            },
        }, fmt(s.summary_grades, {included: this.num(included)}));
    }

    /**
     * Feedback: big figure plus a segmented bar with its legend.
     */
    renderFeedback() {
        const s = this.str;
        const sum = this.data.summary;
        const container = this.card('feedback').querySelector('[data-region="chart"]');
        container.replaceChildren();
        const without = Math.min(sum.withoutfeedback, sum.graded);
        const withfb = sum.graded - without;
        const parts = [['withfeedback', withfb, 'fa-circle-check', 'good'], ['withoutfeedback', without, 'fa-circle-exclamation',
            'warning']];
        container.append(el('p', {className: 'tfd-feedback-figure', children: [
            document.createTextNode(this.pct(sum.feedbackrate)),
            el('span', {text: fmt(s.feedback_title, this.num(sum.graded))}),
        ]}));
        const bar = el('div', {className: 'tfd-segbar', attrs: {role: 'img', 'aria-label': parts
            .map(([key, value]) => `${s[key]}: ${this.num(value)}`).join(', ')}});
        const legend = el('ul', {className: 'tfd-status-legend'});
        parts.forEach(([key, value, iconname, tone]) => {
            const share = sum.graded ? value / sum.graded : null;
            if (value > 0) {
                const seg = el('span', {className: `tfd-seg tfd-seg-${key}`});
                seg.style.flexGrow = String(value);
                seg.dataset.title = s[key];
                seg.dataset.body = `${this.num(value)} · ${this.pct(share)}`;
                bar.append(seg);
            }
            legend.append(el('li', {children: [
                el('i', {className: `fa ${iconname} tfd-ic-${tone === 'good' ? 'validated' : 'inprocess'}`,
                    attrs: {'aria-hidden': 'true'}}),
                el('span', {text: s[key]}),
                el('strong', {text: this.num(value)}),
                el('span', {text: sum.graded ? this.pct(share) : ''}),
            ]}));
        });
        container.append(sum.graded ? bar : el('p', {className: 'tfd-card-sub', text: s.nodata}), legend);
        this.bindTooltip(bar, '.tfd-seg');
    }

    /**
     * Custom tooltip for HTML elements (segments).
     *
     * @param {HTMLElement} container
     * @param {String} selector
     */
    bindTooltip(container, selector) {
        if (container.dataset.tooltipBound) {
            return;
        }
        container.dataset.tooltipBound = '1';
        container.addEventListener('mousemove', (e) => {
            const target = e.target.closest(selector);
            if (!target) {
                this.tooltip.hidden = true;
                return;
            }
            this.tooltip.replaceChildren(el('strong', {text: target.dataset.title}),
                document.createTextNode(target.dataset.body));
            this.tooltip.hidden = false;
            const rect = this.tooltip.getBoundingClientRect();
            const left = Math.min(e.clientX + 14, window.innerWidth - rect.width - 8);
            const top = e.clientY - rect.height - 12 < 8 ? e.clientY + 18 : e.clientY - rect.height - 12;
            this.tooltip.style.left = `${Math.max(8, left)}px`;
            this.tooltip.style.top = `${top}px`;
        });
        container.addEventListener('mouseleave', () => {
            this.tooltip.hidden = true;
        });
    }

    // ------------------------------------------------------------------------------------------
    // Card tools: table view and PNG.
    // ------------------------------------------------------------------------------------------

    /**
     * "View as table" and "download PNG" buttons.
     */
    initCardTools() {
        this.root.querySelectorAll('[data-chart]').forEach((card) => {
            card.addEventListener('click', (e) => {
                const button = e.target.closest('[data-action]');
                if (!button) {
                    return;
                }
                if (button.dataset.action === 'toggle-table') {
                    this.toggleTable(card, button);
                } else if (button.dataset.action === 'download-png') {
                    this.downloadPng(card.dataset.chart);
                }
            });
        });
    }

    /**
     * Switches between a chart and its table.
     *
     * @param {HTMLElement} card
     * @param {HTMLElement} button
     */
    toggleTable(card, button) {
        const chart = card.querySelector('[data-region="chart"]');
        const table = card.querySelector('[data-region="table"]');
        const showtable = table.hidden;
        if (showtable) {
            table.replaceChildren(this.chartTable(card.dataset.chart));
        }
        table.hidden = !showtable;
        chart.hidden = showtable;
        button.setAttribute('aria-pressed', showtable ? 'true' : 'false');
        const label = showtable ? this.str.show_chart : this.str.show_table;
        button.title = label;
        button.querySelector('.visually-hidden').textContent = label;
        button.querySelector('.fa').className = `fa ${showtable ? 'fa-chart-simple' : 'fa-table'}`;
    }

    /**
     * Table with the same data as a chart.
     *
     * @param {String} key
     * @returns {HTMLElement}
     */
    chartTable(key) {
        const s = this.str;
        let head = [];
        let rows = [];
        const shareRows = (labels, counts) => {
            const total = counts.reduce((a, b) => a + b, 0);
            return labels.map((label, i) => [label, this.num(counts[i]), this.pct(total ? counts[i] / total : null)]);
        };
        if (key === 'pending') {
            head = [s.course, s.graded, s.pending, s.gradingrate];
            rows = this.data.courses.map((c) => [c.fullname, this.num(c.graded), this.num(c.pending), this.pct(c.gradingrate)]);
        } else if (key === 'turnaround') {
            head = [s.col_range, s.col_count, s.col_share];
            rows = shareRows(this.dayLabels(this.data.turnaround.bounds), this.data.turnaround.counts);
        } else if (key === 'access') {
            head = [s.col_range, s.teachers, s.col_share];
            rows = shareRows([...this.dayLabels(this.data.access.bounds), s.never_accessed],
                [...this.data.access.buckets, this.data.access.never]);
        } else if (key === 'grades') {
            const {bounds, buckets} = this.data.grades;
            head = [s.col_range, s.col_count, s.col_share];
            rows = shareRows(bounds.map((b, i) => fmt(s.grade_range, {from: b, to: i < bounds.length - 1 ? bounds[i + 1] : 100})),
                buckets);
        }
        const table = el('table', {className: 'tfd-table'});
        table.append(el('thead', {children: [el('tr', {children: head.map((h, i) => el('th', {
            text: h, className: i ? 'tfd-num' : '', attrs: {scope: 'col'},
        }))})]}));
        table.append(el('tbody', {children: rows.map((row) => el('tr', {children: row.map((cell, i) => el(i ? 'td' : 'th', {
            text: cell, className: i ? 'tfd-num' : '', attrs: i ? {} : {scope: 'row'},
        }))}))}));
        return el('div', {className: 'tfd-table-wrap', children: [table]});
    }

    /**
     * Downloads a chart as PNG.
     *
     * @param {String} key
     */
    downloadPng(key) {
        const chart = this.charts[key];
        if (!chart) {
            return;
        }
        const link = document.createElement('a');
        link.href = chart.toBase64Image('image/png', 1);
        link.download = `tutor-follow-${key}-${new Date().toISOString().slice(0, 10)}.png`;
        document.body.append(link);
        link.click();
        link.remove();
    }

    // ------------------------------------------------------------------------------------------
    // Detail: tabs and tables with search, sorting and pages.
    // ------------------------------------------------------------------------------------------

    /**
     * Accessible tabs (arrows, Home and End).
     */
    initTabs() {
        const tablist = this.root.querySelector('[role="tablist"]');
        const tabs = [...tablist.querySelectorAll('[role="tab"]')];
        const select = (tab) => {
            tabs.forEach((t) => {
                const selected = t === tab;
                t.setAttribute('aria-selected', selected ? 'true' : 'false');
                t.tabIndex = selected ? 0 : -1;
                this.root.querySelector(`[data-panel="${t.dataset.tab}"]`).hidden = !selected;
            });
        };
        tablist.addEventListener('click', (e) => {
            const tab = e.target.closest('[role="tab"]');
            if (tab) {
                select(tab);
            }
        });
        tablist.addEventListener('keydown', (e) => {
            const index = tabs.indexOf(document.activeElement);
            if (index < 0) {
                return;
            }
            const moves = {ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: tabs.length - 1};
            if (!(e.key in moves)) {
                return;
            }
            e.preventDefault();
            const next = tabs[(moves[e.key] + tabs.length) % tabs.length];
            next.focus();
            select(next);
        });
        ['teachers', 'courses'].forEach((key) => {
            const badge = this.root.querySelector(`[data-count="${key}"]`);
            if (badge) {
                badge.textContent = this.num(this.data[key].length);
            }
        });
    }

    /**
     * Row action link with an icon.
     *
     * @param {String} href
     * @param {String} name Icon.
     * @param {String} label
     * @returns {HTMLElement|null}
     */
    actionLink(href, name, label) {
        if (!href) {
            return null;
        }
        return el('a', {attrs: {href, title: label, 'aria-label': label}, children: [icon(name)]});
    }

    /**
     * Rate cell with a bar.
     *
     * @param {Number|null} rate
     * @returns {HTMLElement}
     */
    rateCell(rate) {
        const bar = el('span', {className: 'tfd-rate-bar', attrs: {'aria-hidden': 'true'}});
        const fill = el('span');
        fill.style.width = `${Math.round(Math.min(1, rate || 0) * 100)}%`;
        bar.append(fill);
        return el('span', {className: 'tfd-rate', children: [bar, el('span', {text: this.pct(rate)})]});
    }

    /**
     * Main cell with a secondary text.
     *
     * @param {String} main
     * @param {String} sub
     * @param {String|null} href
     * @returns {HTMLElement[]}
     */
    mainCell(main, sub, href = null) {
        const label = href ? el('a', {text: main, attrs: {href}}) : document.createTextNode(main);
        const secondary = sub ? el('span', {className: 'tfd-cell-sub', text: sub}) : null;
        return [el('span', {className: 'tfd-cell-main', children: [label]}), secondary];
    }

    /**
     * The two detail tables.
     */
    renderTables() {
        const s = this.str;
        const num = (key, label) => ({key, label, numeric: true, render: (r) => this.num(r[key])});
        this.dataTable('teachers', {
            rows: this.data.teachers,
            sort: {key: 'pending', dir: 'desc'},
            search: (r) => r.name,
            columns: [
                {key: 'name', label: s.teacher, render: (r) => {
                    const person = el('span', {className: 'tfd-person'});
                    if (r.picture) {
                        person.append(el('img', {className: 'tfd-avatar', attrs: {src: r.picture, alt: '', loading: 'lazy'}}));
                    }
                    const sub = `${fmt(r.courses === 1 ? s.course_one : s.courses, this.num(r.courses))} · `
                        + fmt(r.students === 1 ? s.student_one : s.students_count, this.num(r.students));
                    person.append(el('span', {children: this.mainCell(r.name, sub, r.url)}));
                    return person;
                }},
                num('submissions', s.submissions),
                num('gradedbyteacher', s.gradedbyteacher),
                {key: 'pending', label: s.pending_in_courses, numeric: true, render: (r) => this.num(r.pending)},
                {key: 'gradingrate', label: s.gradingrate, numeric: true, render: (r) => this.rateCell(r.gradingrate)},
                {key: 'withoutfeedback', label: s.feedback_in_courses, numeric: true, render: (r) => this.num(r.withoutfeedback)},
                {key: 'mediandays', label: s.mediandays, numeric: true, render: (r) => this.days(r.mediandays)},
                {key: 'lastaccess', label: s.lastaccess, numeric: true, render: (r) => el('span', {
                    className: `tfd-badge tfd-badge-${r.inactive ? 'canceled' : 'valid'}`,
                    attrs: {title: r.lastaccess_title},
                    children: [icon(r.inactive ? 'fa-user-clock' : 'fa-user-check'),
                        el('span', {text: r.lastaccess ? r.lastaccess_label : s.never_accessed})],
                })},
                {key: 'actions', label: '', sortable: false, render: (r) => el('span', {className: 'tfd-row-actions',
                    children: [this.actionLink(r.url, 'fa-magnifying-glass-chart', s.open_details),
                        this.actionLink(r.profileurl, 'fa-user', s.open_profile)]})},
            ],
        });
        this.dataTable('courses', {
            rows: this.data.courses,
            sort: {key: 'pending', dir: 'desc'},
            search: (r) => `${r.fullname} ${r.shortname} ${r.category} ${r.teachers}`,
            columns: [
                {key: 'fullname', label: s.course, render: (r) => this.mainCell(r.fullname, r.category, r.url)},
                {key: 'teachers', label: s.teachers, render: (r) => el('span', {className: 'tfd-cell-sub', text: r.teachers})},
                num('students', s.students),
                num('activities', s.activities),
                num('submissions', s.submissions),
                num('graded', s.graded),
                num('pending', s.pending),
                {key: 'gradingrate', label: s.gradingrate, numeric: true, render: (r) => this.rateCell(r.gradingrate)},
                num('withoutfeedback', s.withoutfeedback),
                {key: 'mediandays', label: s.mediandays, numeric: true, render: (r) => this.days(r.mediandays)},
                {key: 'actions', label: '', sortable: false, render: (r) => el('span', {className: 'tfd-row-actions',
                    children: [this.actionLink(r.url, 'fa-magnifying-glass-chart', s.open_details),
                        this.actionLink(r.courseurl, 'fa-arrow-up-right-from-square', s.open_course)]})},
            ],
        });
    }

    /**
     * Table with accent-insensitive search, column sorting and pages.
     *
     * @param {String} key Panel.
     * @param {Object} options
     * @param {Array} options.rows Rows.
     * @param {Array} options.columns Columns: key, label, numeric, sortable, render.
     * @param {Object} options.sort Initial sorting: key and dir.
     * @param {Function} options.search Text searched for each row.
     */
    dataTable(key, {rows, columns, sort, search}) {
        const s = this.str;
        const panel = this.root.querySelector(`[data-panel="${key}"]`);
        const state = {query: '', sort: Object.assign({}, sort), page: 0, perPage: 10};
        const index = rows.map((row) => fold(search(row)));

        const input = el('input', {className: 'form-control form-control-sm', attrs: {
            type: 'search', placeholder: s.search, 'aria-label': s.search, 'data-region': 'search'}});
        const tools = el('div', {className: 'tfd-table-tools', children: [
            el('div', {className: 'tfd-search', children: [icon('fa-magnifying-glass'), input]}),
        ]});
        const wrap = el('div', {className: 'tfd-table-wrap'});
        const pagerInfo = el('span', {attrs: {'aria-live': 'polite'}});
        const perPage = el('select', {className: 'form-select form-select-sm', attrs: {'aria-label': s.perpage}});
        [10, 25, 50].forEach((n) => perPage.append(el('option', {text: n, attrs: {value: n}})));
        const prev = el('button', {className: 'tfd-btn tfd-btn-secondary', attrs: {type: 'button', 'aria-label': s.prev},
            children: [icon('fa-chevron-left')]});
        const next = el('button', {className: 'tfd-btn tfd-btn-secondary', attrs: {type: 'button', 'aria-label': s.next},
            children: [icon('fa-chevron-right')]});
        const pager = el('div', {className: 'tfd-pager', children: [
            pagerInfo,
            el('span', {className: 'tfd-pager-nav', children: [perPage, prev, next]}),
        ]});
        panel.replaceChildren(tools, wrap, pager);

        const value = (row, column) => {
            const v = row[column];
            return v === null || v === undefined ? -Infinity : v;
        };
        const compare = (a, b) => {
            const va = value(a, state.sort.key);
            const vb = value(b, state.sort.key);
            const result = (typeof va === 'string' || typeof vb === 'string')
                ? String(va).localeCompare(String(vb), undefined, {sensitivity: 'base', numeric: true})
                : va - vb;
            return state.sort.dir === 'asc' ? result : -result;
        };

        const render = () => {
            const q = fold(state.query.trim());
            const filtered = rows.filter((row, i) => !q || index[i].includes(q)).sort(compare);
            const pages = Math.max(1, Math.ceil(filtered.length / state.perPage));
            state.page = Math.min(state.page, pages - 1);
            const start = state.page * state.perPage;
            const pageRows = filtered.slice(start, start + state.perPage);

            const thead = el('thead', {children: [el('tr', {children: columns.map((column) => {
                const th = el('th', {className: column.numeric ? 'tfd-num' : '', attrs: {scope: 'col'}});
                if (column.sortable === false) {
                    th.append(column.label ? el('span', {text: column.label}) : el('span', {className: 'visually-hidden',
                        text: s.open_details}));
                    return th;
                }
                const active = state.sort.key === column.key;
                th.setAttribute('aria-sort', active ? (state.sort.dir === 'asc' ? 'ascending' : 'descending') : 'none');
                th.append(el('button', {className: 'tfd-sort', attrs: {type: 'button', 'data-sort': column.key},
                    children: [el('span', {text: column.label}),
                        icon(active ? (state.sort.dir === 'asc' ? 'fa-arrow-up' : 'fa-arrow-down') : 'fa-sort')]}));
                return th;
            })})]});
            const tbody = el('tbody');
            pageRows.forEach((row) => {
                const tr = el('tr');
                columns.forEach((column) => {
                    const content = column.render(row);
                    const td = el('td', {className: column.numeric ? 'tfd-num' : ''});
                    (Array.isArray(content) ? content : [content]).filter((c) => c !== null && c !== undefined)
                        .forEach((c) => td.append(typeof c === 'string' ? document.createTextNode(c) : c));
                    tr.append(td);
                });
                tbody.append(tr);
            });
            const table = el('table', {className: 'tfd-table', children: [thead, tbody]});
            wrap.replaceChildren(filtered.length ? table : el('p', {className: 'tfd-noresults', text: s.noresults}));
            pagerInfo.textContent = filtered.length ? fmt(s.showing, {
                from: this.num(start + 1), to: this.num(start + pageRows.length), total: this.num(filtered.length),
            }) : '';
            prev.disabled = state.page === 0;
            next.disabled = state.page >= pages - 1;
        };

        input.addEventListener('input', () => {
            state.query = input.value;
            state.page = 0;
            render();
        });
        wrap.addEventListener('click', (e) => {
            const button = e.target.closest('[data-sort]');
            if (!button) {
                return;
            }
            const column = button.dataset.sort;
            state.sort = {key: column, dir: state.sort.key === column && state.sort.dir === 'desc' ? 'asc' : 'desc'};
            state.page = 0;
            render();
            const again = wrap.querySelector(`[data-sort="${column}"]`);
            if (again) {
                again.focus();
            }
        });
        perPage.addEventListener('change', () => {
            state.perPage = parseInt(perPage.value, 10);
            state.page = 0;
            render();
        });
        prev.addEventListener('click', () => {
            state.page = Math.max(0, state.page - 1);
            render();
        });
        next.addEventListener('click', () => {
            state.page += 1;
            render();
        });
        render();
    }
}

/**
 * Starts the dashboard with data.
 *
 * @param {String} id Container id.
 */
export const init = (id) => {
    const root = document.getElementById(id);
    if (!root || root.dataset.initialised) {
        return;
    }
    root.dataset.initialised = '1';
    const dashboard = new Dashboard(root, true);
    dashboard.init();
    root.tfdDashboard = dashboard;
};

/**
 * Starts only the theme, the menu and the filter (empty state, nothing to draw).
 *
 * @param {String} id Container id.
 */
export const initChrome = (id) => {
    const root = document.getElementById(id);
    if (!root || root.dataset.initialised) {
        return;
    }
    root.dataset.initialised = '1';
    const dashboard = new Dashboard(root, false);
    dashboard.initChrome();
    root.tfdDashboard = dashboard;
};
