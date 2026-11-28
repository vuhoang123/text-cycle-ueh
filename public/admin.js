document.addEventListener('click', (event) => {
    const passwordToggle = event.target.closest('[data-password-toggle]');
    if (passwordToggle) {
        const password = document.getElementById(passwordToggle.dataset.passwordToggle);
        const visible = password.type === 'password';
        password.type = visible ? 'text' : 'password';
        passwordToggle.setAttribute('aria-pressed', String(visible));
        passwordToggle.setAttribute('aria-label', visible ? 'Ẩn mật khẩu' : 'Hiện mật khẩu');
    }
    const opener = event.target.closest('[data-dialog]');
    if (opener) {
        if (opener.hasAttribute('data-replace-dialog')) opener.closest('dialog')?.close();
        document.getElementById(opener.dataset.dialog)?.showModal();
    }
    if (event.target.closest('[data-close]')) event.target.closest('dialog')?.close();
    if (event.target.closest('[data-print]')) window.print();
});
const confirmation = document.getElementById('action-confirm');
const approvedForms = new WeakSet();
let pendingSubmission;
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (form.method.toLowerCase() === 'dialog' || form.method.toLowerCase() === 'get') return;
    if (!approvedForms.has(form) && confirmation) {
        event.preventDefault();
        pendingSubmission = { form, submitter: event.submitter };
        const label = event.submitter?.textContent.trim() || 'Lưu thay đổi';
        document.getElementById('confirm-title').textContent = label;
        document.getElementById('confirm-description').textContent = form.dataset.confirm || `Xác nhận ${label.toLocaleLowerCase('vi-VN')}?`;
        const confirmButton = document.getElementById('confirm-submit');
        confirmButton.textContent = label;
        confirmButton.classList.toggle('danger', event.submitter?.matches('.danger, .danger-outline') || false);
        confirmation.showModal();
        return;
    }
    approvedForms.delete(form);
    if (!event.defaultPrevented && event.submitter) {
        event.submitter.disabled = true;
        event.submitter.dataset.label = event.submitter.textContent;
        event.submitter.textContent = 'Đang xử lý...';
    }
});
document.getElementById('confirm-submit')?.addEventListener('click', () => {
    const submission = pendingSubmission;
    if (!submission) return;
    confirmation.close();
    approvedForms.add(submission.form);
    if (submission.submitter) submission.form.requestSubmit(submission.submitter);
    else submission.form.requestSubmit();
});
confirmation?.addEventListener('close', () => { pendingSubmission = null; });

document.querySelectorAll('input[type="date"], input[type="time"], input[type="datetime-local"]').forEach((input) => {
    const wrapper = document.createElement('span');
    wrapper.className = 'date-time-field';
    input.before(wrapper);
    wrapper.append(input);
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'picker-button';
    const fieldLabel = input.labels?.[0]?.textContent.trim().replace(/\s*\*$/, '');
    if (fieldLabel && !input.hasAttribute('aria-label')) input.setAttribute('aria-label', fieldLabel);
    button.setAttribute('aria-label', fieldLabel ? `Chọn ${fieldLabel.toLocaleLowerCase('vi-VN')}` : input.type === 'time' ? 'Chọn giờ' : 'Chọn ngày');
    button.innerHTML = `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${input.type === 'time' ? '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>' : '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/>'}</svg>`;
    button.addEventListener('click', () => { if (input.showPicker) input.showPicker(); else input.focus(); });
    wrapper.append(button);
});

document.querySelectorAll('input[data-image-preview]').forEach((input) => {
    let urls = [];
    input.addEventListener('change', () => {
        urls.forEach((url) => URL.revokeObjectURL(url));
        urls = [];
        const preview = document.getElementById(input.dataset.imagePreview);
        preview.replaceChildren();
        for (const file of input.files) {
            if (!file.type.startsWith('image/')) continue;
            const image = document.createElement('img');
            image.src = URL.createObjectURL(file);
            urls.push(image.src);
            image.alt = file.name;
            preview.append(image);
        }
    });
});
window.addEventListener('pageshow', () => {
    document.querySelectorAll('[data-label]').forEach((button) => {
        button.disabled = false;
        button.textContent = button.dataset.label;
        delete button.dataset.label;
    });
});
document.getElementById(document.body.dataset.openDialog)?.showModal();
