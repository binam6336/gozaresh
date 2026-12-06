const reconciliationForm = document.querySelector('#reconciliation-form');
const uploadStatus = document.querySelector('#upload-status');
const uploadProgress = document.querySelector('#upload-progress');
const uploadError = document.querySelector('#upload-error');
const resultPanel = document.querySelector('#reconciliation-result');
const submitButton = reconciliationForm.querySelector('button[type="submit"]');
const maxFileSize = 150 * 1024 * 1024;
const chunkSize = 2 * 1024 * 1024;
const percent = new Intl.NumberFormat('fa-IR', { style: 'percent' });

function uploadFailure(status, phase) {
    if (status === 413) return 'سرور اندازهٔ درخواست را رد کرد. محدودیت آپلود هاست را بررسی کنید.';
    if (status === 504) return 'زمان انتظار سرور تمام شد. گزارش را در بازه‌های کوچک‌تر دریافت کنید.';
    if (status >= 500) return `سرور نتوانست مرحلهٔ ${phase} را کامل کند. دوباره تلاش کنید یا گزارش را در بازه‌های کوچک‌تر دریافت کنید.`;
    return `درخواست ${phase} کامل نشد. دوباره تلاش کنید.`;
}

async function sendChunkRequest(fields) {
    const body = new FormData();
    for (const [name, value] of Object.entries(fields)) body.append(name, value);
    const response = await fetch('upload.php', { method: 'POST', body });
    const data = (response.headers.get('Content-Type') ?? '').includes('application/json')
        ? await response.json()
        : null;
    if (!response.ok || !data?.ok) throw new Error(data?.error ?? uploadFailure(response.status, 'آپلود'));
    return data;
}

async function processReport(batch, manual) {
    const number = new Intl.NumberFormat('fa-IR');
    let version = 0;
    let size = 5000;
    let failures = 0;
    while (true) {
        let response;
        try {
            response = await fetch('process.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ batch, version, size, manual }),
            });
        } catch (error) {
            if (++failures > 3) throw error;
        }
        if (!response || response.status >= 500) {
            if (response && ++failures > 3) throw new Error(uploadFailure(response.status, 'پردازش'));
            size = Math.max(500, Math.floor(size / 2));
            uploadStatus.textContent = 'در حال تلاش دوباره با مرحله‌های کوچک‌تر…';
            await new Promise(resolve => setTimeout(resolve, 750));
            continue;
        }

        const state = await response.json();
        if (!response.ok) throw new Error(state.error ?? uploadFailure(response.status, 'پردازش'));
        if (state.stage === 'busy') {
            await new Promise(resolve => setTimeout(resolve, 750));
            continue;
        }
        failures = 0;
        version = state.version;
        size = Math.min(5000, size + 500);
        if (state.stage === 'done') return;
        if (state.stage === 'prepareCharges') {
            uploadStatus.textContent = 'در حال آماده‌سازی گزارش شارژ پنل…';
            continue;
        }
        if (state.total > 0) {
            uploadProgress.value = state.processed / state.total;
            uploadStatus.textContent = `پردازش ${number.format(state.processed)} از ${number.format(state.total)} ردیف`;
        }
    }
}

reconciliationForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (submitButton.disabled) return;
    const calculation = new FormData(reconciliationForm);
    const files = {
        orders: calculation.get('orders'),
        charges: calculation.get('charges'),
    };
    uploadError.hidden = true;
    if (Object.values(files).some(file => !(file instanceof File) || file.size < 1 || file.size > maxFileSize)) {
        uploadError.textContent = 'هر دو فایل را انتخاب کنید. اندازهٔ هر فایل باید بین ۱ بایت و ۱۵۰ مگابایت باشد.';
        uploadError.hidden = false;
        return;
    }

    calculation.delete('orders');
    calculation.delete('charges');
    submitButton.disabled = true;
    uploadStatus.hidden = false;
    uploadStatus.textContent = 'در حال آماده‌سازی آپلود…';
    uploadProgress.value = 0;
    uploadProgress.hidden = false;
    resultPanel.replaceChildren();
    let batch;
    try {
        const started = await sendChunkRequest({
            action: 'begin', orders_size: files.orders.size, charges_size: files.charges.size,
        });
        batch = started.batch;
        const total = files.orders.size + files.charges.size;
        let sent = 0;
        for (const [name, file] of Object.entries(files)) {
            const label = name === 'orders' ? 'سفارشات' : 'شارژ پنل';
            for (let offset = 0; offset < file.size; offset += chunkSize) {
                uploadStatus.textContent = `در حال آپلود گزارش ${label} — ${percent.format(sent / total)}`;
                const chunk = file.slice(offset, offset + chunkSize);
                await sendChunkRequest({ action: 'append', batch, file: name, offset, chunk });
                sent += chunk.size;
                uploadProgress.value = sent / total;
            }
        }

        uploadStatus.textContent = 'آپلود کامل شد. در حال آماده‌سازی گزارش سفارشات…';
        uploadProgress.removeAttribute('value');
        await processReport(batch, Object.fromEntries(calculation));
        uploadStatus.textContent = 'در حال دریافت نتیجهٔ نهایی…';
        calculation.set('report_job', batch);
        const response = await fetch(reconciliationForm.action, { method: 'POST', body: calculation });
        if (!response.ok) {
            const plain = (response.headers.get('Content-Type') ?? '').startsWith('text/plain');
            throw new Error(plain ? await response.text() : uploadFailure(response.status, 'پردازش'));
        }

        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const result = page.querySelector('#reconciliation-result');
        if (!result?.children.length) throw new Error('نتیجهٔ پردازش از سرور دریافت نشد.');
        resultPanel.replaceChildren(...result.childNodes);
        document.dispatchEvent(new Event('reconciliation:rendered'));
        batch = null;
    } catch (error) {
        uploadError.textContent = error instanceof TypeError
            ? 'ارتباط با سرور برقرار نشد. اتصال را بررسی و دوباره تلاش کنید.'
            : error.message;
        uploadError.hidden = false;
        if (batch) void sendChunkRequest({ action: 'discard', batch }).catch(() => {});
    } finally {
        uploadStatus.hidden = true;
        uploadProgress.hidden = true;
        submitButton.disabled = false;
    }
});
