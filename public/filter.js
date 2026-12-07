function initializeOrderFilters() {
    const filterPanel = document.querySelector('#order-filters');
    if (!filterPanel) return;
    const rows = document.querySelector('#order-rows');
    const barcode = document.querySelector('#barcode-filter');
    const rules = document.querySelector('#filter-rules');
    const template = document.querySelector('#filter-rule');
    const count = document.querySelector('#filter-count');
    const navigation = document.querySelector('#report-pages');
    const previous = document.querySelector('#report-previous');
    const next = document.querySelector('#report-next');
    const pageLabel = document.querySelector('#report-page');
    const exportForm = document.querySelector('#filtered-export');
    const exportButton = exportForm.querySelector('button');
    const choices = JSON.parse(filterPanel.dataset.options);
    const total = Number(filterPanel.dataset.total);
    const number = new Intl.NumberFormat('fa-IR');
    let page = 1;
    let timer;
    let request;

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

    function updateNavigation(matches, pageSize) {
        const pages = Math.ceil(matches / pageSize);
        exportButton.disabled = matches === 0;
        navigation.hidden = pages < 2;
        previous.disabled = page <= 1;
        next.disabled = page >= pages;
        pageLabel.textContent = `صفحهٔ ${number.format(page)} از ${number.format(pages)}`;
        count.textContent = matches === 0
            ? 'هیچ سفارشی مطابق فیلترها نیست.'
            : `${number.format(matches)} از ${number.format(total)} سفارش`;
    }

    async function loadPage(target) {
        const filters = [];
        for (const rule of rules.children) {
            const field = rule.querySelector('.filter-field').value;
            if (Object.hasOwn(choices, field)) {
                const value = rule.querySelector('.filter-value').value;
                if (value) filters.push({ field, value });
                continue;
            }

            const input = rule.querySelector('.filter-date');
            const value = input.value.trim();
            const date = jalaliDateKey(value);
            input.toggleAttribute('aria-invalid', Boolean(value && date === null));
            if (!value) continue;
            if (date === null) {
                count.textContent = 'تاریخ شمسی را مانند ۱۴۰۵/۰۲/۱۵ وارد کنید.';
                return;
            }
            filters.push({ field, value: date });
        }

        const query = barcode.value.trim();
        const controller = new AbortController();
        request = controller;
        try {
            const response = await fetch('report.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ report: filterPanel.dataset.report, page: target, barcode: query, filters }),
                signal: controller.signal,
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error);
            if (request !== controller) return;
            rows.innerHTML = data.html;
            exportForm.elements.namedItem('barcode').value = query;
            exportForm.elements.namedItem('filters').value = JSON.stringify(filters);
            page = target;
            updateNavigation(data.matches, data.pageSize);
        } catch (error) {
            if (request !== controller || error.name === 'AbortError') return;
            count.textContent = error instanceof SyntaxError
                ? 'دریافت صفحهٔ گزارش کامل نشد. دوباره تلاش کنید.'
                : error.message;
        }
    }

    function applyFilters(target = 1) {
        exportButton.disabled = true;
        clearTimeout(timer);
        request?.abort();
        timer = setTimeout(() => loadPage(target), 180);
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
        value.addEventListener('change', () => applyFilters());
        date.addEventListener('input', () => applyFilters());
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
    barcode.addEventListener('input', () => applyFilters());
    previous.addEventListener('click', () => applyFilters(page - 1));
    next.addEventListener('click', () => applyFilters(page + 1));
    filterPanel.hidden = false;
    exportForm.hidden = false;
    updateNavigation(total, 100);
}

initializeOrderFilters();
document.addEventListener('reconciliation:rendered', initializeOrderFilters);
