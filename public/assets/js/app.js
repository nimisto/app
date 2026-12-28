// Nimisto Panel – main application JavaScript
// Alpine.js components and shared utilities

document.addEventListener('alpine:init', () => {

    // Individual toast notification (server-side flash messages)
    Alpine.data('toast', () => ({
        visible: false,
        title: '',
        message: '',
        type: 'info',
        timeout: null,

        show(type, title, message) {
            this.type = type;
            this.title = title;
            this.message = message;
            this.visible = true;
            this.timeout = setTimeout(() => this.dismiss(), 8000);
        },

        dismiss() {
            this.visible = false;
            if (this.timeout) clearTimeout(this.timeout);
        },
    }));

    // Global toast store – for JS-triggered notifications
    Alpine.store('toasts', {
        items: [],
        titles: {},

        add(type, message) {
            const id = Date.now();
            const title = this.titles[type] || '';
            this.items.push({ id, type, title, message, visible: true });
            setTimeout(() => this.dismiss(id), 8000);
        },

        dismiss(id) {
            const item = this.items.find(t => t.id === id);
            if (item) item.visible = false;
            setTimeout(() => {
                this.items = this.items.filter(t => t.id !== id);
            }, 300);
        },
    });

    // Bar chart of the last 12 months, from rows keyed by `month` (dashboard).
    Alpine.data('recordList', () => ({
        typeFilter: 'ALL',
        query: '',
        none: false,
        selected: [],
        selectAll: false,

        init() {
            // A selection never holds a record the filter hides: it would be deleted unseen.
            const refresh = () => {
                this.selected = [];
                this.selectAll = false;
                this.none = !Array.from(this.$root.querySelectorAll('tr[data-type]')).some(row => this.matches(row));
            };
            this.$watch('typeFilter', refresh);
            this.$watch('query', refresh);
        },

        matches(row) {
            return (this.typeFilter === 'ALL' || this.typeFilter === row.dataset.type)
                && row.dataset.search.includes(this.query.trim().toLowerCase());
        },

        toggleAll() {
            this.selected = this.selectAll
                ? Array.from(this.$root.querySelectorAll('[data-record-id]')).filter(el => this.matches(el.closest('tr'))).map(el => el.dataset.recordId)
                : [];
        },

        toggleRecord(id) {
            this.selected = this.selected.includes(id) ? this.selected.filter(r => r !== id) : [...this.selected, id];
            this.selectAll = false;
        },
    }));

    Alpine.data('barChart', (rawData, valueKey) => ({
        rawData: Array.isArray(rawData) ? rawData : [],
        valueKey: valueKey,
        slots() {
            const monthName = new Intl.DateTimeFormat(document.documentElement.lang || 'en', { month: 'short' });

            const dataMap = {};
            this.rawData.forEach(d => { dataMap[d.month] = (dataMap[d.month] || 0) + (parseFloat(d[this.valueKey]) || 0); });

            const now = new Date();
            const slots = [];
            for (let i = 11; i >= 0; i--) {
                const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
                const key = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
                const val = dataMap[key] || 0;
                const label = monthName.format(d);
                slots.push({ label: label, val: val, title: label + ' ' + d.getFullYear() + ': ' + val });
            }

            return slots;
        },
        render() {
            const chart = this.$refs.chart;
            if (!chart) return;
            const slots = this.slots();
            const maxVal = Math.max(...slots.map(s => s.val), 1);
            chart.innerHTML = '';
            slots.forEach((s, i) => {
                const pct = s.val > 0 ? Math.max((s.val / maxVal) * 100, 3) : 0;
                const col = document.createElement('div');
                col.className = 'flex min-w-0 flex-1 flex-col gap-1.5';
                col.title = s.title;
                // The bar is measured against an area of its own, so the labels do not distort its height.
                const area = document.createElement('div');
                area.className = 'relative grow border-b border-gray-200';
                const bar = document.createElement('div');
                bar.className = 'absolute inset-x-0 bottom-0 mx-auto max-w-12 rounded-t bg-nimisto-600';
                bar.style.height = 'calc((100% - 1.25rem) * ' + pct / 100 + ')';
                area.appendChild(bar);
                if (s.val > 0) {
                    const val = document.createElement('span');
                    val.className = 'absolute inset-x-0 text-center text-xs font-medium text-gray-600';
                    val.style.bottom = 'calc((100% - 1.25rem) * ' + pct / 100 + ' + 0.125rem)';
                    val.textContent = s.val;
                    area.appendChild(val);
                }
                const lbl = document.createElement('span');
                // On a phone only every other month has room for its name, the current one included.
                lbl.className = 'flex justify-center whitespace-nowrap text-[10px] text-gray-400' + (i % 2 === 0 ? ' max-sm:invisible' : '');
                lbl.textContent = s.label;
                col.appendChild(area);
                col.appendChild(lbl);
                chart.appendChild(col);
            });
        },
    }));

    // Command palette (Cmd+K / Ctrl+K)
    Alpine.data('commandPalette', () => ({
        open: false,
        query: '',
        results: [],
        selectedIndex: 0,
        loading: false,
        debounceTimer: null,

        init() {
            document.addEventListener('keydown', (e) => {
                if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
                    e.preventDefault();
                    this.toggle();
                }
                if (e.key === 'Escape' && this.open) {
                    this.close();
                }
            });
        },

        toggle() {
            this.open = !this.open;
            if (this.open) {
                this.query = '';
                this.results = [];
                this.selectedIndex = 0;
                this.$nextTick(() => this.$refs.searchInput?.focus());
            }
        },

        close() {
            this.open = false;
            this.query = '';
            this.results = [];
        },

        onInput() {
            if (this.debounceTimer) clearTimeout(this.debounceTimer);
            if (this.query.length < 2) {
                this.results = [];
                return;
            }
            this.debounceTimer = setTimeout(() => this.search(), 200);
        },

        async search() {
            this.loading = true;
            try {
                const resp = await fetch('/search?q=' + encodeURIComponent(this.query));
                const data = await resp.json();
                this.results = data.results || [];
                this.selectedIndex = 0;
            } catch (e) {
                this.results = [];
            }
            this.loading = false;
        },

        onKeydown(e) {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                this.selectedIndex = Math.min(this.selectedIndex + 1, this.results.length - 1);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                this.selectedIndex = Math.max(this.selectedIndex - 1, 0);
            } else if (e.key === 'Enter' && this.results[this.selectedIndex]) {
                e.preventDefault();
                window.location.href = this.results[this.selectedIndex].url;
            }
        },

        navigate(url) {
            window.location.href = url;
        },

        typeIcon(type) {
            if (type === 'zone') return 'M12 21a9.004 9.004 0 0 0 8.716-6.747M12 21a9.004 9.004 0 0 1-8.716-6.747M12 21c2.485 0 4.5-4.03 4.5-9S14.485 3 12 3m0 18c-2.485 0-4.5-4.03-4.5-9S9.515 3 12 3m0 0a8.997 8.997 0 0 1 7.843 4.582M12 3a8.997 8.997 0 0 0-7.843 4.582m15.686 0A11.953 11.953 0 0 1 12 10.5c-2.998 0-5.74-1.1-7.843-2.918m15.686 0A8.959 8.959 0 0 1 21 12c0 .778-.099 1.533-.284 2.253m0 0A17.919 17.919 0 0 1 12 16.5a17.92 17.92 0 0 1-8.716-2.247m0 0A9.015 9.015 0 0 1 3 12c0-1.605.42-3.113 1.157-4.418';
            return 'M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3';
        },
    }));

    // Custom select dropdown (Tailwind Plus "Simple custom" pattern)
    Alpine.data('customSelect', (config) => ({
        open: false,
        value: String(config.value ?? ''),
        options: config.options || [],
        highlightedIndex: -1,

        get selectedLabel() {
            const opt = this.options.find(o => String(o.value) === this.value);
            return opt ? opt.label : '';
        },

        toggle() {
            this.open = !this.open;
            if (this.open) {
                this.highlightedIndex = this.options.findIndex(o => String(o.value) === this.value);
                this.$nextTick(() => this.scrollToHighlighted());
            }
        },

        close() { this.open = false; },

        select(option) {
            this.value = String(option.value);
            this.open = false;
            this.$dispatch('select-change', this.value);
        },

        onKeydown(e) {
            if (!this.open) {
                if (['Enter', ' ', 'ArrowDown'].includes(e.key)) {
                    e.preventDefault();
                    this.toggle();
                }
                return;
            }
            switch (e.key) {
                case 'ArrowDown':
                    e.preventDefault();
                    this.highlightedIndex = Math.min(this.highlightedIndex + 1, this.options.length - 1);
                    this.scrollToHighlighted();
                    break;
                case 'ArrowUp':
                    e.preventDefault();
                    this.highlightedIndex = Math.max(this.highlightedIndex - 1, 0);
                    this.scrollToHighlighted();
                    break;
                case 'Enter':
                    e.preventDefault();
                    if (this.highlightedIndex >= 0) this.select(this.options[this.highlightedIndex]);
                    break;
                case 'Escape':
                    e.preventDefault();
                    this.close();
                    break;
            }
        },

        scrollToHighlighted() {
            this.$nextTick(() => {
                const list = this.$refs.listbox;
                if (list && list.children[this.highlightedIndex]) {
                    list.children[this.highlightedIndex].scrollIntoView({ block: 'nearest' });
                }
            });
        },
    }));

    // Combobox / Autocomplete – Tailwind Plus "Simple" pattern
    Alpine.data('combobox', (config) => ({
        isOpen: false,
        value: String(config.value ?? ''),
        options: config.options || [],
        filteredOptions: config.options || [],
        selectedIndex: -1,

        get selectedLabel() {
            const opt = this.options.find(o => String(o.value) === this.value);
            return opt ? opt.label : '';
        },

        init() {
            this.$refs.input.value = this.selectedLabel;
        },

        open() {
            if (this.isOpen) return;
            this.isOpen = true;
            this.filterByInput();
        },

        close() {
            if (!this.isOpen) return;
            this.isOpen = false;
            this.$refs.input.value = this.selectedLabel;
        },

        toggle() {
            this.isOpen ? this.close() : this.open();
        },

        filterByInput() {
            const q = this.$refs.input.value.toLowerCase().trim();
            this.filteredOptions = q
                ? this.options.filter(o => o.label.toLowerCase().includes(q))
                : this.options;
            this.selectedIndex = -1;
        },

        onInput() {
            this.filterByInput();
            if (!this.isOpen) this.isOpen = true;
        },

        select(option) {
            this.value = String(option.value);
            this.isOpen = false;
            this.$refs.input.value = option.label;
        },

        onKeydown(e) {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (!this.isOpen) { this.open(); return; }
                this.selectedIndex = Math.min(this.selectedIndex + 1, this.filteredOptions.length - 1);
                this.scrollTo();
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (!this.isOpen) { this.open(); return; }
                this.selectedIndex = Math.max(this.selectedIndex - 1, 0);
                this.scrollTo();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (this.isOpen && this.selectedIndex >= 0 && this.filteredOptions[this.selectedIndex]) {
                    this.select(this.filteredOptions[this.selectedIndex]);
                }
            } else if (e.key === 'Escape' || e.key === 'Tab') {
                this.close();
            }
        },

        scrollTo() {
            this.$nextTick(() => {
                const el = this.$refs.listbox?.children[this.selectedIndex];
                if (el) el.scrollIntoView({ block: 'nearest' });
            });
        },
    }));

    // Reverse-zone create form – narrows the zone-size options to the address
    // family the user typed. Purely a UX filter: ReverseDnsService stays the
    // authoritative validator and re-checks whatever is submitted, so this only
    // removes choices that could never have been valid. The two families' prefix
    // sets are disjoint, which is what makes the map unambiguous.
    Alpine.data('reverseZoneForm', ({ ip = '', prefixOptions = [], prefixFamilies = {} }) => ({
        submitting: false,
        ip: String(ip),
        allPrefixOptions: prefixOptions,
        prefixFamilies: prefixFamilies,

        // '' means "cannot tell yet": empty, still being typed, or not an address
        // at all. Deliberately not a strict parse – a filter that empties the list
        // mid-keystroke is worse than one that waits, and an address that is
        // genuinely malformed is rejected server-side with an ip_address error.
        get ipFamily() {
            const value = this.ip.trim();
            if (value === '') return '';
            if (value.includes(':')) return 'v6';
            if (/^\d{1,3}(\.\d{1,3}){3}$/.test(value)) return 'v4';
            return '';
        },

        // Before the family is known, offer everything: the field is optional and
        // the filter must never block a user who picks the size first.
        get prefixOptions() {
            const family = this.ipFamily;
            if (family === '') return this.allPrefixOptions;

            return this.allPrefixOptions.filter(o => o.value === '' || this.prefixFamilies[o.value] === family);
        },
    }));

    // DNS record editor – type selector and TTL presets
    Alpine.data('recordEditor', (initialType = 'A', initialTtl = 3600) => ({
        type: initialType,
        ttl: initialTtl,

        setTtl(value) {
            this.ttl = value;
        },

        // Record types share field names (`value`, `priority`). A hidden block must not
        // be submitted, or its field overwrites the visible one of the same name.
        setFieldsActive(block, active) {
            block.querySelectorAll('input, textarea').forEach(field => { field.disabled = !active; });
        },
    }));

    // DNS record edit modal – single modal for editing any record
    Alpine.data('editRecordModal', (zonePublicId) => ({
        show: false,
        loading: false,
        zonePublicId: zonePublicId,
        record: {
            id: '',
            type: '',
            short_name: '@',
            ttl: 3600,
            fields: {}
        },
        errors: {},

        get formAction() {
            return `/zones/${this.zonePublicId}/records/${this.record.id}`;
        },

        openModal(recordData) {
            // Deep clone to avoid modifying original data
            this.record = JSON.parse(JSON.stringify(recordData));
            // Ensure fields object exists
            if (!this.record.fields) {
                this.record.fields = {};
            }
            this.errors = {};
            this.loading = false;
            this.show = true;
        },

        close() {
            if (!this.loading) {
                this.show = false;
                this.errors = {};
            }
        },

        async submitForm(event) {
            event.preventDefault();
            this.loading = true;
            this.errors = {};

            const form = event.target;
            const formData = new FormData(form);

            try {
                const response = await fetch(this.formAction, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });

                const data = await response.json();

                if (data.success) {
                    // Reload page to show updated record
                    window.location.reload();
                } else {
                    this.errors = data.errors || {};
                    this.loading = false;
                }
            } catch (error) {
                this.errors = { general: form.dataset.networkError || 'Network error. Please try again.' };
                this.loading = false;
            }
        }
    }));

    // DNS record create modal – handles AJAX form submission
    Alpine.data('createRecordModal', (zoneId) => ({
        loading: false,
        errors: {},

        async submitForm(event) {
            event.preventDefault();
            this.loading = true;
            this.errors = {};

            const form = event.target;
            const formData = new FormData(form);

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });

                const data = await response.json();

                if (data.success) {
                    // Reload page to show new record
                    window.location.reload();
                } else {
                    this.errors = data.errors || {};
                    this.loading = false;
                }
            } catch (error) {
                this.errors = { general: form.dataset.networkError || 'Network error. Please try again.' };
                this.loading = false;
            }
        },

        resetErrors() {
            this.errors = {};
        }
    }));

    // Resend verification email countdown timer
    Alpine.data('resendTimer', (initialCountdown) => ({
        countdown: initialCountdown,
        submitting: false,

        init() {
            if (this.countdown > 0) {
                this.startTimer();
            }
        },

        startTimer() {
            const interval = setInterval(() => {
                this.countdown--;
                if (this.countdown <= 0) {
                    clearInterval(interval);
                }
            }, 1000);
        },
    }));

});

// Convert PHP date format to Moment.js format
function phpToMomentFormat(phpFormat) {
    const map = {
        'd': 'DD', 'j': 'D', 'D': 'ddd', 'l': 'dddd',
        'm': 'MM', 'n': 'M', 'M': 'MMM', 'F': 'MMMM',
        'Y': 'YYYY', 'y': 'YY',
        'H': 'HH', 'G': 'H', 'h': 'hh', 'g': 'h',
        'i': 'mm', 's': 'ss', 'A': 'A', 'a': 'a',
    };
    let result = '';
    for (let i = 0; i < phpFormat.length; i++) {
        result += map[phpFormat[i]] || phpFormat[i];
    }
    return result;
}

// Read system date format from <html data-date-format>, default DD.MM.YYYY
function getDateFormat() {
    const phpFormat = document.documentElement.dataset.dateFormat || 'd.m.Y';
    return phpToMomentFormat(phpFormat);
}

// Modal dialogs. The browser opens and closes a <dialog> for a button with `command` and `commandfor`;
// browsers without invoker commands (before Chrome 135, Firefox 144, Safari 26.2) get the same here.
if (!('commandForElement' in HTMLButtonElement.prototype)) {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('button[commandfor]');
        const dialog = button && document.getElementById(button.getAttribute('commandfor'));
        if (!dialog) return;
        if (button.getAttribute('command') === 'show-modal' && !dialog.open) dialog.showModal();
        if (button.getAttribute('command') === 'close') dialog.close();
    });
}

// A click beside the box closes the dialog. The press has to start there too: selecting text in a field
// and letting go outside must not throw the form away.
document.addEventListener('mousedown', (event) => {
    const dialog = event.target.closest('dialog.modal[open]');
    if (!dialog || event.target.closest('[data-modal-panel]')) return;
    dialog.addEventListener('mouseup', (up) => {
        if (!up.target.closest('[data-modal-panel]')) dialog.close();
    }, { once: true });
});

// Daterangepicker – global initialization for all .datepicker inputs
function initDatepickers() {
    if (typeof $ === 'undefined' || typeof $.fn.daterangepicker === 'undefined') return;

    const locale = document.documentElement.lang || 'en';
    const displayFormat = getDateFormat();

    $('.datepicker').each(function() {
        if ($(this).data('daterangepicker')) return;

        const $input = $(this);
        const $hidden = $input.prev('input[type="hidden"]');

        // Parse initial value - hidden is YYYY-MM-DD, display uses system format
        let startDate;
        if ($hidden.length && $hidden.val()) {
            startDate = moment($hidden.val(), 'YYYY-MM-DD');
        } else if ($input.val()) {
            startDate = moment($input.val(), displayFormat);
        } else {
            startDate = moment();
        }

        // Find parent dialog or modal to append calendar inside it (for top-layer support)
        const $parentEl = $input.closest('dialog, [x-data]').first();

        const locales = {
            en: {
                daysOfWeek: ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'],
                monthNames: ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
                firstDay: 1
            },
            ru: {
                daysOfWeek: ['Вс', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб'],
                monthNames: ['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'],
                firstDay: 1
            },
            cs: {
                daysOfWeek: ['Ne', 'Po', 'Út', 'St', 'Čt', 'Pá', 'So'],
                monthNames: ['Leden', 'Únor', 'Březen', 'Duben', 'Květen', 'Červen', 'Červenec', 'Srpen', 'Září', 'Říjen', 'Listopad', 'Prosinec'],
                firstDay: 1
            },
            de: {
                daysOfWeek: ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'],
                monthNames: ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
                firstDay: 1
            },
            es: {
                daysOfWeek: ['Do', 'Lu', 'Ma', 'Mi', 'Ju', 'Vi', 'Sá'],
                monthNames: ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'],
                firstDay: 1
            },
            fr: {
                daysOfWeek: ['Di', 'Lu', 'Ma', 'Me', 'Je', 'Ve', 'Sa'],
                monthNames: ['Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'],
                firstDay: 1
            },
            it: {
                daysOfWeek: ['Do', 'Lu', 'Ma', 'Me', 'Gi', 'Ve', 'Sa'],
                monthNames: ['Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre'],
                firstDay: 1
            },
            pl: {
                daysOfWeek: ['Nd', 'Pn', 'Wt', 'Śr', 'Cz', 'Pt', 'So'],
                monthNames: ['Styczeń', 'Luty', 'Marzec', 'Kwiecień', 'Maj', 'Czerwiec', 'Lipiec', 'Sierpień', 'Wrzesień', 'Październik', 'Listopad', 'Grudzień'],
                firstDay: 1
            },
            tr: {
                daysOfWeek: ['Pz', 'Pt', 'Sa', 'Ça', 'Pe', 'Cu', 'Ct'],
                monthNames: ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'],
                firstDay: 1
            }
        };
        const localeSettings = Object.assign({ format: displayFormat }, locales[locale] || locales.en);

        // Use input's parent div as container for proper positioning
        const $container = $input.closest('div');
        $container.css('position', 'relative');

        $input.daterangepicker({
            singleDatePicker: true,
            showDropdowns: false,
            autoApply: true,
            autoUpdateInput: !$input.prop('required') ? false : true,
            startDate: startDate,
            parentEl: $container,
            drops: 'auto',
            opens: 'right',
            locale: localeSettings
        }, function(start) {
            $input.val(start.format(displayFormat));
            if ($hidden.length) {
                $hidden.val(start.format('YYYY-MM-DD'));
            }
        });

        $input.on('apply.daterangepicker', function(ev, picker) {
            $(this).val(picker.startDate.format(displayFormat));
            if ($hidden.length) {
                $hidden.val(picker.startDate.format('YYYY-MM-DD'));
            }
        });
    });
}

// Initialize datepickers on page load and modal open
$(function() {
    initDatepickers();
    $(document).on('click', '[command="show-modal"]', function() {
        setTimeout(initDatepickers, 100);
    });
    window.addEventListener('open-modal', function() {
        setTimeout(initDatepickers, 100);
    });
});
