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
    if (!form.hasAttribute('data-confirmation-form') && !approvedForms.has(form) && confirmation) {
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
document.querySelectorAll('select[data-searchable-select]').forEach((select, index) => {
    const wrapper = document.createElement('span');
    const input = document.createElement('input');
    const list = document.createElement('ul');
    const options = [...select.options];
    let matches = options;
    let activeIndex = -1;
    wrapper.className = 'searchable-select';
    input.type = 'text';
    input.id = `searchable-select-${index}`;
    input.autocomplete = 'off';
    input.placeholder = 'Chọn hoặc tìm sinh viên...';
    input.disabled = select.disabled;
    input.setAttribute('aria-label', select.closest('label').firstChild.textContent.trim());
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    list.id = `${input.id}-options`;
    list.className = 'searchable-options';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', 'Người đóng góp');
    list.hidden = true;
    input.setAttribute('aria-controls', list.id);
    const normalize = (value) => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd').replace(/Đ/g, 'D').toLocaleLowerCase('vi-VN');
    const close = () => {
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        activeIndex = -1;
    };
    const reset = () => {
        input.value = select.value ? select.selectedOptions[0].text : '';
        input.setCustomValidity('');
    };
    const choose = (option) => {
        select.value = option.value;
        reset();
        close();
        select.dispatchEvent(new Event('change', { bubbles: true }));
    };
    const show = () => {
        const exact = options.some((option) => option.text === input.value);
        matches = options.filter((option) => exact || normalize(option.text).includes(normalize(input.value)));
        activeIndex = -1;
        input.removeAttribute('aria-activedescendant');
        list.replaceChildren();
        matches.forEach((option, optionIndex) => {
            const item = document.createElement('li');
            item.id = `${list.id}-${optionIndex}`;
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', String(option.value === select.value));
            item.textContent = option.text;
            item.addEventListener('pointerdown', (event) => event.preventDefault());
            item.addEventListener('click', (event) => { event.preventDefault(); choose(option); });
            list.append(item);
        });
        if (!matches.length) {
            const empty = document.createElement('li');
            empty.setAttribute('role', 'option');
            empty.setAttribute('aria-disabled', 'true');
            empty.textContent = 'Không tìm thấy sinh viên';
            list.append(empty);
        }
        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    };
    input.addEventListener('focus', () => { input.select(); show(); });
    input.addEventListener('click', show);
    input.addEventListener('input', () => {
        const option = options.find((option) => option.text === input.value);
        select.value = option?.value || '';
        input.setCustomValidity(input.value && !option ? 'Chọn sinh viên trong danh sách hoặc xóa nội dung để không gắn sinh viên.' : '');
        show();
    });
    input.addEventListener('blur', close);
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !list.hidden) {
            event.preventDefault();
            event.stopPropagation();
            close();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (list.hidden) show();
            if (!matches.length) return;
            activeIndex = activeIndex < 0 ? (event.key === 'ArrowDown' ? 0 : matches.length - 1) : (activeIndex + (event.key === 'ArrowDown' ? 1 : -1) + matches.length) % matches.length;
            [...list.children].forEach((item, index) => item.classList.toggle('is-active', index === activeIndex));
            input.setAttribute('aria-activedescendant', list.children[activeIndex].id);
            list.children[activeIndex].scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter' && !list.hidden) {
            event.preventDefault();
            if (matches.length) choose(matches[activeIndex < 0 ? 0 : activeIndex]);
        }
    });
    select.form?.addEventListener('reset', () => setTimeout(() => { reset(); close(); }));
    select.closest('label').htmlFor = input.id;
    wrapper.append(input, list);
    select.before(wrapper);
    select.hidden = true;
    reset();
});
document.getElementById(document.body.dataset.openDialog)?.showModal();
