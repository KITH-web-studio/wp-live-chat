(() => {
    'use strict';

    const screen = document.querySelector('[data-kith-appearance]');
    if (!screen) return;

    const form = screen.querySelector('[data-kith-appearance-form]');
    const preview = screen.querySelector('[data-kith-preview]');
    const field = (name) => form.elements.namedItem('appearance[' + name + ']');
    const target = (selector) => preview.querySelector(selector);
    const upload = form.elements.namedItem('kith_launcher_image');
    const customImage = target('[data-launcher-icon="custom"] img');
    const savedImage = customImage.getAttribute('src') || '';
    let temporaryImage = '';

    function foreground(hex) {
        const channels = hex.slice(1).match(/../g).map((channel) => {
            const value = parseInt(channel, 16) / 255;
            return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
        });
        const luminance = 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
        return luminance > 0.179 ? '#000000' : '#ffffff';
    }

    function applyColor(prefix, color) {
        if (color) {
            preview.style.setProperty('--kith-' + prefix + '-accent', color);
            preview.style.setProperty('--kith-' + prefix + '-on-accent', foreground(color));
        } else {
            preview.style.removeProperty('--kith-' + prefix + '-accent');
            preview.style.removeProperty('--kith-' + prefix + '-on-accent');
        }
    }

    function updatePreview() {
        target('[data-widget-title]').textContent = field('title').value.trim() || field('title').placeholder;
        const greeting = target('[data-widget-greeting]');
        const greetingField = field('greeting');
        greetingField.disabled = field('hide_greeting')?.checked ?? false;
        greeting.textContent = greetingField.disabled ? '' : greetingField.value.trim() || greetingField.placeholder;
        greeting.hidden = !greeting.textContent.trim();
        target('textarea').placeholder = field('placeholder').value.trim() || field('placeholder').placeholder;
        target('[data-launcher-label]').textContent = field('launcher_label').value.trim() || field('launcher_label').placeholder;

        if (!upload) return;
        preview.dataset.theme = field('theme').value;
        preview.dataset.position = field('position').value;
        preview.dataset.launcherStyle = field('launcher_style').value;

        const accent = field('accent').value;
        const launcher = field('launcher_color').value;
        const customColor = field('launcher_custom').checked;
        applyColor('widget', accent);
        applyColor('launch', customColor ? launcher : '');
        form.querySelector('[data-color-value="accent"]').value = accent;
        form.querySelector('[data-color-value="launcher_color"]').value = launcher;
        form.querySelector('[data-launcher-color-field]').hidden = !customColor;

        const icon = field('icon').value;
        form.querySelector('[data-icon-upload]').hidden = icon !== 'custom';
        const source = temporaryImage || savedImage;
        const currentIcon = icon === 'custom' && !source ? 'chat' : icon;
        preview.querySelectorAll('[data-launcher-icon]').forEach((node) => {
            node.hidden = node.dataset.launcherIcon !== currentIcon;
        });
        if (source) {
            customImage.setAttribute('src', source);
        } else {
            customImage.removeAttribute('src');
        }
    }

    upload?.addEventListener('change', () => {
        if (temporaryImage) URL.revokeObjectURL(temporaryImage);
        temporaryImage = upload.files[0] ? URL.createObjectURL(upload.files[0]) : '';
        updatePreview();
    });
    window.addEventListener('pagehide', (event) => {
        if (!event.persisted && temporaryImage) URL.revokeObjectURL(temporaryImage);
    });
    form.addEventListener('input', updatePreview);
    form.addEventListener('change', updatePreview);
    updatePreview();
})();
