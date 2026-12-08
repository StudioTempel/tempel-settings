(function () {
    'use strict';

    const input = document.getElementById('pluginzip');
    const toggle = document.querySelector('.upload-view-toggle');
    const wrapper = input?.closest('.upload-plugin-wrap');
    const submit = input?.form?.querySelector('#install-plugin-submit');

    if (!wrapper || !toggle || !submit) {
        return;
    }

    const zone = document.createElement('div');
    zone.className = 'tempel-plugin-upload-drop-zone';
    zone.textContent = tempelPluginUpload.label;

    const feedback = document.createElement('span');
    feedback.setAttribute('role', 'status');
    zone.append(feedback);
    wrapper.before(zone);

    zone.addEventListener('dragover', (event) => {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
        zone.classList.add('is-dragging');
    });

    zone.addEventListener('dragleave', (event) => {
        if (!zone.contains(event.relatedTarget)) {
            zone.classList.remove('is-dragging');
        }
    });

    zone.addEventListener('drop', (event) => {
        event.preventDefault();
        zone.classList.remove('is-dragging');

        const files = event.dataTransfer.files;
        if (files.length !== 1 || !/\.zip$/i.test(files[0].name)) {
            feedback.textContent = tempelPluginUpload.invalid;
            return;
        }

        feedback.textContent = '';
        if (!document.body.classList.contains('show-upload-view')) {
            toggle.click();
        }

        input.files = files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
        submit.focus();
    });
}());
