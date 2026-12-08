(function () {
    'use strict';

    if (typeof tempelAI === 'undefined' || typeof wp === 'undefined' || !wp.apiFetch) return;
    wp.apiFetch.use(wp.apiFetch.createNonceMiddleware(tempelAI.nonce));

    var state = { result: '', resultFormat: 'text', sourceHtml: '', sourceFormat: 'text', target: null, lastAcfTarget: null };

    function escapeHtml(value) {
        var div = document.createElement('div');
        div.textContent = value;
        return div.innerHTML;
    }

    function textToHtml(value) {
        return '<p>' + escapeHtml(value).replace(/\n\n+/g, '</p><p>').replace(/\n/g, '<br>') + '</p>';
    }

    function plainText(value) {
        var div = document.createElement('div');
        div.innerHTML = value || '';
        return (div.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function acfFieldLabel(element) {
        var field = element && element.closest ? element.closest('.acf-field') : null;
        var label = field ? field.querySelector(':scope > .acf-label label, :scope > .acf-label') : null;
        var layout = field && field.closest ? field.closest('.layout') : null;
        var layoutTitle = layout ? layout.querySelector(':scope > .acf-fc-layout-handle') : null;
        var parts = [];
        if (layoutTitle) parts.push(layoutTitle.textContent.replace(/\s+/g, ' ').trim());
        if (label) {
            var labelCopy = label.cloneNode(true);
            labelCopy.querySelectorAll('.tempel-ai-inline-button').forEach(function (button) { button.remove(); });
            parts.push(labelCopy.textContent.replace(/\*/g, '').replace(/\s+/g, ' ').trim());
        }
        return parts.filter(Boolean).join(' — ') || 'ACF-veld';
    }

    function rememberAcfInput(element) {
        if (!element || element.disabled || element.readOnly) return;
        var type = (element.getAttribute('type') || '').toLowerCase();
        if (element.tagName !== 'TEXTAREA' && type !== 'text' && type !== 'search' && type !== 'url' && type !== 'email') return;
        if (!element.closest('.acf-field')) return;
        state.lastAcfTarget = { type: 'acf-input', element: element, label: acfFieldLabel(element) };
    }

    function bindAcfTinyMce(editor) {
        if (!editor || editor.tempelAiBound) return;
        var target = editor.targetElm || document.getElementById(editor.id);
        if (!target || !target.closest) return;
        if (!target.closest('.acf-field')) {
            editor.tempelAiBound = true;
            editor.on('focus', function () { state.lastAcfTarget = null; });
            return;
        }
        editor.tempelAiBound = true;
        editor.on('focus click keyup', function () {
            state.lastAcfTarget = { type: 'acf-wysiwyg', editorId: editor.id, label: acfFieldLabel(target) };
        });
    }

    function bindAcfEditors() {
        document.addEventListener('focusin', function (event) { rememberAcfInput(event.target); });
        document.addEventListener('mousedown', function (event) {
            if (event.target.closest && (event.target.closest('.block-editor') || event.target.id === 'content')) state.lastAcfTarget = null;
            rememberAcfInput(event.target);
        });
        if (typeof tinymce !== 'undefined' && tinymce.editors) tinymce.editors.forEach(bindAcfTinyMce);
        if (typeof acf !== 'undefined' && acf.addAction) {
            acf.addAction('wysiwyg_tinymce_init', function (editor) { bindAcfTinyMce(editor); });
            acf.addAction('append', function () {
                window.setTimeout(function () {
                    if (typeof tinymce !== 'undefined' && tinymce.editors) tinymce.editors.forEach(bindAcfTinyMce);
                }, 100);
            });
        }
    }

    function selectionFromAcf(targetOverride) {
        var target = targetOverride || state.lastAcfTarget;
        if (!target) return null;
        if (target.type === 'acf-input' && document.body.contains(target.element)) {
            var element = target.element;
            var start = typeof element.selectionStart === 'number' ? element.selectionStart : 0;
            var end = typeof element.selectionEnd === 'number' ? element.selectionEnd : 0;
            var hasSelection = end > start;
            return { target: target, text: hasSelection ? element.value.slice(start, end) : element.value, range: hasSelection ? { start: start, end: end } : null, format: 'text', html: '' };
        }
        if (target.type === 'acf-wysiwyg' && typeof tinymce !== 'undefined') {
            var editor = tinymce.get(target.editorId);
            if (!editor) return null;
            var selected = editor.selection.getContent({ format: 'text' }).trim();
            var selectedHtml = editor.selection.getContent({ format: 'html' }).trim();
            return { target: target, text: selected || plainText(editor.getContent()), html: selectedHtml || editor.getContent(), format: 'html', bookmark: selected ? editor.selection.getBookmark(2, true) : null };
        }
        return null;
    }

    function selectionFromGutenberg() {
        if (!wp.data || !wp.data.select('core/block-editor')) return null;
        var editor = wp.data.select('core/block-editor');
        var id = editor.getSelectedBlockClientId();
        var block = id ? editor.getBlock(id) : null;
        if (!block) return null;
        var value = block.attributes && (block.attributes.content || block.attributes.value || block.attributes.caption);
        if (typeof value !== 'string') return null;
        return { target: { type: 'gutenberg', blockId: id, label: 'Geselecteerd WordPress-blok' }, text: plainText(value), html: value, format: 'html' };
    }

    function selectionFromClassic() {
        if (typeof tinymce === 'undefined' || !tinymce.activeEditor) return null;
        var editor = tinymce.activeEditor;
        var target = editor.targetElm || document.getElementById(editor.id);
        if (target && target.closest && target.closest('.acf-field')) return null;
        var selected = editor.selection.getContent({ format: 'text' }).trim();
        var selectedHtml = editor.selection.getContent({ format: 'html' }).trim();
        return { target: { type: 'classic', editorId: editor.id, label: 'Klassieke editor' }, text: selected || plainText(editor.getContent()), html: selectedHtml || editor.getContent(), format: 'html', bookmark: selected ? editor.selection.getBookmark(2, true) : null };
    }

    function fitTextarea(field) {
        field.style.height = 'auto';
        field.style.height = (field.scrollHeight + field.offsetHeight - field.clientHeight) + 'px';
    }

    function useSelection(selection) {
        state.target = selection.target;
        state.target.range = selection.range || null;
        state.target.bookmark = selection.bookmark || null;
        state.sourceFormat = selection.format || 'text';
        state.sourceHtml = selection.html || '';
        var source = document.getElementById('tempel-ai-source');
        source.value = selection.text || '';
        fitTextarea(source);
        document.getElementById('tempel-ai-action').value = selection.text ? 'rewrite' : 'generate';
        document.getElementById('tempel-ai-preview').hidden = true;
        document.getElementById('tempel-ai-result').innerHTML = '';
        document.getElementById('tempel-ai-apply').disabled = true;
        updateTargetLabel();
        setStatus('');
    }

    function readSelection() {
        var selection = selectionFromAcf() || selectionFromClassic() || selectionFromGutenberg();
        if (!selection) {
            state.target = null;
            updateTargetLabel();
            setStatus('Klik eerst in een tekstveld of selecteer een tekstblok.', 'error');
            return;
        }
        useSelection(selection);
    }

    function updateTargetLabel() {
        var element = document.getElementById('tempel-ai-target');
        if (!element) return;
        element.textContent = state.target ? state.target.label : 'Nog geen veld gekozen';
        element.classList.toggle('is-selected', !!state.target);
    }

    function setStatus(message, type) {
        var status = document.getElementById('tempel-ai-status');
        status.textContent = message || '';
        status.className = 'tempel-ai-status' + (type ? ' is-' + type : '');
    }

    function openPanel(selection) {
        document.getElementById('tempel-ai-panel').hidden = false;
        document.getElementById('tempel-ai-launcher').setAttribute('aria-expanded', 'true');
        if (selection) useSelection(selection);
        else readSelection();
        var instruction = document.getElementById('tempel-ai-instruction');
        fitTextarea(instruction);
        fitTextarea(document.getElementById('tempel-ai-source'));
        instruction.focus();
    }

    function targetFromAcfField(field) {
        if (!field) return null;
        if (field.classList.contains('acf-field-wysiwyg')) {
            var editorElement = field.querySelector(':scope > .acf-input textarea.wp-editor-area');
            if (!editorElement) return null;
            var editor = typeof tinymce !== 'undefined' && tinymce.get(editorElement.id);
            if (editor && !editor.isHidden()) return { type: 'acf-wysiwyg', editorId: editorElement.id, label: acfFieldLabel(editorElement) };
            return { type: 'acf-input', element: editorElement, label: acfFieldLabel(editorElement) };
        }
        var element = field.querySelector(':scope > .acf-input textarea, :scope > .acf-input input[type="text"], :scope > .acf-input input[type="search"], :scope > .acf-input input[type="url"], :scope > .acf-input input[type="email"]');
        return element ? { type: 'acf-input', element: element, label: acfFieldLabel(element) } : null;
    }

    function repeaterTextFields(row) {
        return Array.from(row.querySelectorAll('.acf-field-text, .acf-field-textarea, .acf-field-wysiwyg')).filter(function (field) {
            var parentField = field.parentElement.closest('.acf-field');
            return field.closest('.acf-row') === row && parentField && parentField.classList.contains('acf-field-repeater') && field.dataset.key;
        });
    }

    var repeaterRowSelector = ':scope > table > tbody > .acf-row:not(.acf-clone):not(.-removed)';

    function repeaterExamples(repeater, fields) {
        var examples = [];
        for (var row of repeater.querySelectorAll(repeaterRowSelector)) {
            if (row.hidden || row.classList.contains('acf-deleted')) continue;
            var values = new Map();
            repeaterTextFields(row).forEach(function (field) {
                var target = targetFromAcfField(field);
                if (!target) return;
                var value = target.type === 'acf-wysiwyg' ? tinymce.get(target.editorId).getContent() : target.element.value;
                if (field.classList.contains('acf-field-wysiwyg')) value = plainText(value);
                values.set(field.dataset.key, Array.from(value.trim()).slice(0, 180).join(''));
            });
            var example = fields.map(function (field) { return values.get(field.key) || ''; });
            if (!example.some(Boolean)) continue;
            var candidate = JSON.stringify(examples.concat([example]));
            if (Array.from(candidate).length > 1800) break;
            examples.push(example);
            if (examples.length === 8) break;
        }
        return examples.length ? JSON.stringify(examples) : '';
    }

    function openRepeaterDialog(repeater, addRow, fields) {
        var dialog = document.createElement('dialog');
        dialog.className = 'tempel-ai-panel tempel-ai-repeater-dialog';
        dialog.setAttribute('aria-labelledby', 'tempel-ai-repeater-title');
        dialog.innerHTML = '<header><h2 id="tempel-ai-repeater-title">Genereer rijen</h2><button type="button" aria-label="Sluiten">×</button></header>' +
            '<form><div class="tempel-ai-field"><label for="tempel-ai-repeater-instruction">Wat wil je toevoegen?</label><textarea id="tempel-ai-repeater-instruction" rows="2" required maxlength="2000"></textarea></div>' +
            '<div class="tempel-ai-field"><label for="tempel-ai-repeater-count">Aantal rijen</label><select id="tempel-ai-repeater-count"><option>1</option><option>2</option><option selected>3</option><option>4</option><option>5</option></select></div>' +
            '<button type="submit" class="button button-primary">Maak voorstel</button></form><p class="tempel-ai-status" role="status"></p>' +
            '<div class="tempel-ai-repeater-proposals"></div><button type="button" class="button button-primary tempel-ai-add-proposals" hidden>Rijen toevoegen</button>';
        var form = dialog.querySelector('form');
        var status = dialog.querySelector('[role="status"]');
        var proposals = dialog.querySelector('.tempel-ai-repeater-proposals');
        var apply = dialog.querySelector('.tempel-ai-add-proposals');
        dialog.querySelector('header button').addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('close', function () { dialog.remove(); });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var submit = form.querySelector('[type="submit"]');
            var instruction = form.querySelector('textarea').value.trim();
            if (!instruction) return;
            submit.disabled = true;
            apply.disabled = true;
            status.textContent = 'Voorstel wordt gemaakt…';
            wp.apiFetch({ path: tempelAI.path, method: 'POST', data: {
                post_id: tempelAI.postId,
                action: 'generate_repeater_rows',
                instruction: instruction,
                repeater_fields: fields.map(function (field) { return field.label; }),
                repeater_count: Number(form.querySelector('select').value),
                repeater_examples: repeaterExamples(repeater, fields)
            } }).then(function (response) {
                proposals.replaceChildren();
                response.rows.forEach(function (values, index) {
                    var proposal = document.createElement('fieldset');
                    var legend = document.createElement('legend');
                    legend.textContent = 'Rij ' + (index + 1);
                    proposal.appendChild(legend);
                    fields.forEach(function (field, column) {
                        var label = document.createElement('label');
                        label.className = 'tempel-ai-field';
                        label.append(field.label);
                        var input = document.createElement('textarea');
                        input.rows = 2;
                        input.value = values[column];
                        label.appendChild(input);
                        proposal.appendChild(label);
                    });
                    var remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'button';
                    remove.textContent = 'Verwijder rij';
                    remove.addEventListener('click', function () {
                        proposal.remove();
                        apply.hidden = !proposals.children.length;
                    });
                    proposal.appendChild(remove);
                    proposals.appendChild(proposal);
                });
                status.textContent = 'Voorstel klaar.';
                apply.hidden = !proposals.children.length;
            }).catch(function (error) {
                status.textContent = error && error.message ? error.message : 'De opdracht is mislukt.';
            }).finally(function () {
                submit.disabled = false;
                apply.disabled = false;
            });
        });
        apply.addEventListener('click', function () {
            if (!document.body.contains(addRow)) {
                status.textContent = 'Deze repeater is verwijderd.';
                return;
            }
            for (var proposal of Array.from(proposals.children)) {
                var oldRows = new Set(repeater.querySelectorAll(repeaterRowSelector));
                addRow.click();
                var row = Array.from(repeater.querySelectorAll(repeaterRowSelector)).find(function (item) { return !oldRows.has(item); });
                if (!row) {
                    status.textContent = 'De repeater kan geen extra rijen toevoegen. De resterende voorstellen staan hieronder.';
                    return;
                }
                var values = proposal.querySelectorAll('textarea');
                repeaterTextFields(row).forEach(function (field) {
                    var index = fields.findIndex(function (definition) { return definition.key === field.dataset.key; });
                    var target = targetFromAcfField(field);
                    if (index < 0 || !target) return;
                    var wysiwyg = field.classList.contains('acf-field-wysiwyg');
                    var editorId = target.editorId || (wysiwyg && target.element.id);
                    if (!editorId || !applyToTinyMce({ editorId: editorId }, values[index].value, 'text')) {
                        applyToAcfInput(target, wysiwyg && values[index].value ? textToHtml(values[index].value) : values[index].value);
                    }
                });
                proposal.remove();
            }
            dialog.close();
        });
        document.body.appendChild(dialog);
        dialog.showModal();
    }

    function enhanceAcfRepeaters(root) {
        var fields = Array.from(root.querySelectorAll('.acf-field-repeater'));
        var parent = root.closest && root.closest('.acf-field-repeater');
        if (parent) fields.push(parent);
        fields.forEach(function (field) {
            if (field.closest('.acf-clone')) return;
            var repeater = field.querySelector(':scope > .acf-input > .acf-repeater');
            if (!repeater || repeater.querySelector(':scope > .acf-actions > .tempel-ai-repeater-button')) return;
            var addRow = repeater.querySelector(':scope > .acf-actions > [data-event="add-row"]');
            var template = repeater.querySelector(':scope > table > tbody > .acf-clone');
            if (!addRow || !template) return;
            var schema = repeaterTextFields(template).slice(0, 16).map(function (subfield) {
                var label = subfield.querySelector(':scope > .acf-label > label') || repeater.querySelector(':scope > table > thead th[data-key="' + CSS.escape(subfield.dataset.key) + '"]');
                return { key: subfield.dataset.key, label: (label ? label.textContent.trim() : subfield.dataset.name || subfield.dataset.key).slice(0, 160) };
            });
            if (!schema.length) return;
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'tempel-ai-inline-button tempel-ai-repeater-button';
            button.setAttribute('aria-label', 'Genereer rijen met AI');
            button.innerHTML = '<span aria-hidden="true">✦</span> AI';
            button.addEventListener('click', function () { openRepeaterDialog(repeater, addRow, schema); });
            addRow.after(button);
        });
    }

    function enhanceAcfFields(root) {
        var scope = root && root.querySelectorAll ? root : document;
        enhanceAcfRepeaters(scope);
        var selector = '.acf-field-text, .acf-field-textarea, .acf-field-wysiwyg, .acf-field-url, .acf-field-email';
        var fields = [];
        if (scope.matches && scope.matches(selector)) fields.push(scope);
        fields = fields.concat(Array.prototype.slice.call(scope.querySelectorAll(selector)));
        var parentField = scope.closest && scope.closest(selector);
        if (parentField && !fields.includes(parentField)) fields.push(parentField);
        fields.forEach(function (field) {
            if (field.closest('.acf-clone') || !targetFromAcfField(field)) return;
            var wysiwyg = field.classList.contains('acf-field-wysiwyg');
            var hosts = wysiwyg ? [
                field.querySelector(':scope > .acf-input .mce-toolbar > .mce-container-body'),
                field.querySelector(':scope > .acf-input .quicktags-toolbar'),
                field.querySelector(':scope > .acf-input .wp-editor-tools')
            ] : [field.querySelector(':scope > .acf-label')];
            hosts.forEach(function (host) {
                if (!host || host.querySelector(':scope > .tempel-ai-inline-button')) return;
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'tempel-ai-inline-button' + (wysiwyg ? ' tempel-ai-toolbar-button' : '');
                button.setAttribute('aria-label', 'AI gebruiken voor ' + acfFieldLabel(field));
                button.innerHTML = '<span aria-hidden="true">✦</span> AI';
                button.addEventListener('mousedown', function (event) { event.preventDefault(); });
                button.addEventListener('click', function () {
                    var target = targetFromAcfField(field);
                    if (!target) return;
                    state.lastAcfTarget = target;
                    var selection = selectionFromAcf(target);
                    if (selection) openPanel(selection);
                });
                if (wysiwyg) host.appendChild(button);
                else host.insertBefore(button, host.firstChild);
            });
        });
        var launcher = document.getElementById('tempel-ai-launcher');
        if (launcher && document.querySelector('.tempel-ai-inline-button')) launcher.hidden = true;
    }

    function addClassicEditorButton() {
        var tools = document.getElementById('wp-content-media-buttons');
        if (!tools || document.getElementById('tempel-ai-classic-button')) return;
        var button = document.createElement('button');
        button.type = 'button';
        button.id = 'tempel-ai-classic-button';
        button.className = 'button tempel-ai-classic-button';
        button.innerHTML = '<span aria-hidden="true">✦</span> AI schrijven';
        button.addEventListener('mousedown', function (event) {
            event.preventDefault();
            state.lastAcfTarget = null;
            var selection = selectionFromClassic();
            if (selection) openPanel(selection);
        });
        tools.appendChild(button);
        var launcher = document.getElementById('tempel-ai-launcher');
        if (launcher) launcher.hidden = true;
    }

    function closePanel() {
        document.getElementById('tempel-ai-panel').hidden = true;
        document.getElementById('tempel-ai-launcher').setAttribute('aria-expanded', 'false');
        document.getElementById('tempel-ai-launcher').focus();
    }

    function generate() {
        var button = document.getElementById('tempel-ai-generate');
        var text = document.getElementById('tempel-ai-source').value.trim();
        var instruction = document.getElementById('tempel-ai-instruction').value.trim();
        var action = document.getElementById('tempel-ai-action').value;
        var requestedTarget = state.target;
        if (!text && !instruction) return setStatus('Voeg tekst of een opdracht toe.', 'error');
        if ((text + instruction).length > tempelAI.maxInputChars) return setStatus('De invoer is te lang.', 'error');
        button.disabled = true;
        setStatus('Tekst wordt gemaakt…', 'loading');
        wp.apiFetch({ path: tempelAI.path, method: 'POST', data: { post_id: tempelAI.postId, action: action, text: text, instruction: instruction, format: state.sourceFormat, html: state.sourceFormat === 'html' ? state.sourceHtml : '' } })
            .then(function (response) {
                if (requestedTarget !== state.target) return;
                state.result = response.text || '';
                state.resultFormat = response.format === 'html' ? 'html' : 'text';
                var preview = document.getElementById('tempel-ai-result');
                if (state.resultFormat === 'html') preview.innerHTML = state.result;
                else preview.textContent = state.result;
                document.getElementById('tempel-ai-apply').disabled = !state.result || !state.target;
                document.getElementById('tempel-ai-preview').hidden = !state.result;
                setStatus(state.result ? 'Voorstel klaar.' : 'Er is geen tekst ontvangen.', state.result ? 'success' : 'error');
            })
            .catch(function (error) {
                if (requestedTarget === state.target) setStatus(error && error.message ? error.message : 'De opdracht is mislukt.', 'error');
            })
            .finally(function () { button.disabled = false; });
    }

    function notifyAcfChange(element) {
        element.dispatchEvent(new Event('input', { bubbles: true }));
        element.dispatchEvent(new Event('change', { bubbles: true }));
        if (typeof jQuery !== 'undefined') jQuery(element).trigger('change');
    }

    function applyToAcfInput(target, value) {
        var element = target.element;
        if (!document.body.contains(element)) return false;
        if (target.range) element.value = element.value.slice(0, target.range.start) + value + element.value.slice(target.range.end);
        else element.value = value;
        notifyAcfChange(element);
        return true;
    }

    function applyToTinyMce(target, value, format) {
        if (typeof tinymce === 'undefined') return false;
        var editor = tinymce.get(target.editorId);
        if (!editor) return false;
        if (target.bookmark) {
            editor.selection.moveToBookmark(target.bookmark);
            editor.selection.setContent(format === 'html' ? value : escapeHtml(value).replace(/\n/g, '<br>'));
        } else editor.setContent(format === 'html' ? value : textToHtml(value));
        editor.save();
        if (editor.targetElm) notifyAcfChange(editor.targetElm);
        editor.fire('change');
        return true;
    }

    function applyResult() {
        var preview = document.getElementById('tempel-ai-result');
        var value = state.resultFormat === 'html' ? preview.innerHTML.trim() : preview.innerText.trim();
        var target = state.target;
        if (!value) return;
        if (target && target.type === 'acf-input' && applyToAcfInput(target, value)) return setStatus('Het ACF-veld is bijgewerkt.', 'success');
        if (target && target.type === 'acf-wysiwyg' && applyToTinyMce(target, value, state.resultFormat)) return setStatus('De ACF-editor is bijgewerkt.', 'success');
        if (target && target.type === 'gutenberg' && wp.data && wp.data.dispatch('core/block-editor')) {
            var editor = wp.data.select('core/block-editor');
            var block = editor.getBlock(target.blockId);
            var attribute = block && Object.prototype.hasOwnProperty.call(block.attributes, 'content') ? 'content' : block && Object.prototype.hasOwnProperty.call(block.attributes, 'value') ? 'value' : '';
            if (attribute) {
                var update = {};
                update[attribute] = state.resultFormat === 'html' ? value : escapeHtml(value).replace(/\n/g, '<br>');
                wp.data.dispatch('core/block-editor').updateBlockAttributes(target.blockId, update);
                return setStatus('Het geselecteerde blok is vervangen.', 'success');
            }
        }
        if (target && target.type === 'classic' && applyToTinyMce(target, value, state.resultFormat)) return setStatus('De klassieke editor is bijgewerkt.', 'success');
        setStatus('Het oorspronkelijke veld bestaat niet meer. Kies het veld opnieuw.', 'error');
    }

    function build() {
        var launcher = document.createElement('button');
        launcher.type = 'button';
        launcher.id = 'tempel-ai-launcher';
        launcher.className = 'tempel-ai-launcher';
        launcher.setAttribute('aria-expanded', 'false');
        launcher.setAttribute('aria-controls', 'tempel-ai-panel');
        launcher.textContent = 'AI schrijven';
        var panel = document.createElement('section');
        panel.id = 'tempel-ai-panel';
        panel.className = 'tempel-ai-panel';
        panel.hidden = true;
        panel.setAttribute('aria-label', 'Tempel Studio');
        panel.innerHTML = '<header><div><h2>Tempel Studio</h2><p id="tempel-ai-target" class="tempel-ai-target">Nog geen veld gekozen</p></div><button type="button" id="tempel-ai-close" aria-label="Sluiten">×</button></header>' +
            '<div class="tempel-ai-field"><label for="tempel-ai-action">Wat wil je doen?</label><select id="tempel-ai-action"></select></div>' +
            '<div class="tempel-ai-field"><label for="tempel-ai-instruction">Opdracht</label><textarea id="tempel-ai-instruction" rows="1" placeholder="Bijvoorbeeld: maak dit korter en concreter"></textarea></div>' +
            '<div class="tempel-ai-field"><div class="tempel-ai-label-row"><label for="tempel-ai-source">Origineel</label><button type="button" id="tempel-ai-selection">Veld opnieuw lezen</button></div><textarea id="tempel-ai-source" rows="1"></textarea></div>' +
            '<button type="button" class="button button-primary" id="tempel-ai-generate">Maak voorstel</button><p id="tempel-ai-status" class="tempel-ai-status" aria-live="polite"></p>' +
            '<div id="tempel-ai-preview" hidden><div class="tempel-ai-field"><label id="tempel-ai-preview-label">Voorstel</label><div id="tempel-ai-result" class="tempel-ai-result" contenteditable="true" role="textbox" aria-labelledby="tempel-ai-preview-label" aria-multiline="true"></div></div><button type="button" class="button" id="tempel-ai-apply" disabled>In veld plaatsen</button></div>';
        document.body.appendChild(launcher);
        var actionSelect = panel.querySelector('#tempel-ai-action');
        Object.keys(tempelAI.actions).forEach(function (key) {
            actionSelect.add(new Option(tempelAI.actions[key], key));
        });
        document.body.appendChild(panel);
        // WordPress localizes top-level booleans as "1" or an empty string.
        if (tempelAI.acfEditorEnabled === '1' || tempelAI.acfEditorEnabled === true) {
            bindAcfEditors();
            enhanceAcfFields(document);
            if (typeof acf !== 'undefined' && acf.addAction) {
                acf.addAction('append', function (element) { enhanceAcfFields(element && element[0] ? element[0] : element); });
            }
            new MutationObserver(function (mutations) {
                mutations.forEach(function (mutation) {
                    Array.prototype.forEach.call(mutation.addedNodes, function (node) {
                        if (node.nodeType === 1) enhanceAcfFields(node);
                    });
                });
            }).observe(document.body, { childList: true, subtree: true });
        }
        addClassicEditorButton();
        launcher.addEventListener('click', function () { panel.hidden ? openPanel() : closePanel(); });
        document.getElementById('tempel-ai-close').addEventListener('click', closePanel);
        document.getElementById('tempel-ai-selection').addEventListener('click', readSelection);
        panel.querySelectorAll('textarea').forEach(function (field) {
            field.addEventListener('input', function () { fitTextarea(field); });
        });
        window.addEventListener('resize', function () {
            if (!panel.hidden) panel.querySelectorAll('textarea').forEach(fitTextarea);
        });
        document.getElementById('tempel-ai-source').addEventListener('input', function () {
            state.sourceFormat = 'text';
            state.sourceHtml = '';
        });
        document.getElementById('tempel-ai-result').addEventListener('click', function (event) {
            if (event.target.closest && event.target.closest('a')) event.preventDefault();
        });
        document.getElementById('tempel-ai-generate').addEventListener('click', generate);
        document.getElementById('tempel-ai-apply').addEventListener('click', applyResult);
        document.addEventListener('keydown', function (event) { if (event.key === 'Escape' && !panel.hidden) closePanel(); });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', build);
    else build();
}());
