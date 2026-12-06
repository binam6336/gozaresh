function initializeOrderFilters() {
    const filterPanel = document.querySelector('#order-filters');
    if (!filterPanel) return;
    const rows = [...document.querySelectorAll('#order-rows [data-barcode]')];
    const barcode = document.querySelector('#barcode-filter');
    const rules = document.querySelector('#filter-rules');
    const template = document.querySelector('#filter-rule');
    const count = document.querySelector('#filter-count');
    const choices = {
        method: [...new Set(rows.map(row => row.dataset.method))].filter(Boolean).sort(),
        status: [...new Set(rows.map(row => row.dataset.status))].filter(Boolean).sort(),
    };
    const number = new Intl.NumberFormat('fa-IR');

    function asciiDigits(value) {
        return value.replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) - (digit >= '۰' ? 0x06f0 : 0x0660)));
    }

    function jalaliDateKey(value) {
        const match = /^(1[34][0-9]{2})([-/])([0-9]{1,2})\2([0-9]{1,2})$/.exec(asciiDigits(value));
        if (!match) return null;
        const [, year, , month, day] = match;
        if (+month < 1 || +month > 12 || +day < 1 || +day > (+month <= 6 ? 31 : 30)) return null;
        return +year * 10000 + +month * 100 + +day;
    }

    function applyFilters() {
        const query = asciiDigits(barcode.value.trim());
        const predicates = [];
        let invalid = false;

        for (const rule of rules.children) {
            const field = rule.querySelector('.filter-field').value;
            if (Object.hasOwn(choices, field)) {
                const value = rule.querySelector('.filter-value').value;
                if (value) predicates.push(row => row.dataset[field] === value);
                continue;
            }

            const input = rule.querySelector('.filter-date');
            const value = input.value.trim();
            const date = jalaliDateKey(value);
            input.setCustomValidity(value && date === null ? 'تاریخ شمسی را مانند ۱۴۰۵/۰۲/۱۵ وارد کنید.' : '');
            input.toggleAttribute('aria-invalid', Boolean(value && date === null));
            if (!value) continue;
            if (date === null) {
                invalid = true;
                continue;
            }
            predicates.push(row => {
                if (!row.dataset.date) return false;
                const actual = Number(row.dataset.date);
                if (field === 'before') return actual < date;
                if (field === 'after') return actual > date;
                return actual === date;
            });
        }

        let visible = 0;
        for (const row of rows) {
            row.hidden = !asciiDigits(row.dataset.barcode).includes(query) || !predicates.every(matches => matches(row));
            if (!row.hidden) visible++;
        }
        count.textContent = invalid
            ? 'یک تاریخ نامعتبر است. تاریخ را مانند ۱۴۰۵/۰۲/۱۵ وارد کنید.'
            : visible === 0 ? 'هیچ سفارشی مطابق فیلترها نیست.' : `${number.format(visible)} از ${number.format(rows.length)} سفارش`;
    }

    function addRule() {
        const rule = template.content.firstElementChild.cloneNode(true);
        const field = rule.querySelector('.filter-field');
        const value = rule.querySelector('.filter-value');
        const date = rule.querySelector('.filter-date');

        function updateValueControl() {
            const options = choices[field.value];
            value.parentElement.hidden = !options;
            date.parentElement.hidden = Boolean(options);
            value.replaceChildren(new Option('انتخاب کنید', ''), ...(options ?? []).map(option => new Option(option, option)));
            date.value = '';
            date.setCustomValidity('');
            date.removeAttribute('aria-invalid');
            applyFilters();
        }

        rule.querySelector('.remove-filter').addEventListener('click', () => {
            rule.remove();
            applyFilters();
        });
        field.addEventListener('change', updateValueControl);
        value.addEventListener('change', applyFilters);
        date.addEventListener('input', applyFilters);
        rules.append(rule);
        updateValueControl();
        field.focus();
    }

    document.querySelector('#add-filter').addEventListener('click', addRule);
    document.querySelector('#clear-filters').addEventListener('click', () => {
        rules.replaceChildren();
        barcode.value = '';
        applyFilters();
    });
    barcode.addEventListener('input', applyFilters);
    filterPanel.hidden = false;
    applyFilters();
}

initializeOrderFilters();
document.addEventListener('reconciliation:rendered', initializeOrderFilters);
