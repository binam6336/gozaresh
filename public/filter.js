const filter = document.querySelector('#barcode-filter');
if (filter) {
    const rows = document.querySelectorAll('#order-rows [data-barcode]');
    filter.parentElement.hidden = false;
    filter.addEventListener('input', () => {
        const digits = filter.value.trim().replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) - (digit >= "۰" ? 0x06f0 : 0x0660)));
        for (const row of rows) {
            row.hidden = !row.dataset.barcode.includes(digits);
        }
    });
}
