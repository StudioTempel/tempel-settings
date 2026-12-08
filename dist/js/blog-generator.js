(function () {
    'use strict';
    var proposal = null;
    var listOverlay = Boolean(tempelBlogGenerator.overlay);
    var mediaOpen = false;
    var targets = Array.isArray(tempelBlogGenerator.targets) ? tempelBlogGenerator.targets : [];
    function node(id) { return document.getElementById(id); }
    function text(id, value) { var element = node(id); if (element) element.textContent = value || ''; }
    function targetById(id) { return targets.find(function (target) { return target.id === id; }) || null; }
    function layoutByName(target, name) { return target && Array.isArray(target.layouts) ? target.layouts.find(function (layout) { return layout.name === name; }) : null; }
    function setProgress(job) {
        var box = node('tempel-blog-progress');
        box.hidden = false;
        var phase = node('tempel-blog-phase');
        var label = job.phase || 'Contentvoorstel maken';
        if (phase.textContent !== label) phase.textContent = label;
        if (window.tempelUpdateActivity) window.tempelUpdateActivity(box.id, job);
    }
    function renderHtml(target, html) { target.replaceChildren(); var parsed = new DOMParser().parseFromString(String(html || ''), 'text/html'); Array.prototype.slice.call(parsed.body.childNodes).forEach(function (child) { target.appendChild(document.importNode(child, true)); }); }
    function button(label, className, handler) { var item = document.createElement('button'); item.type = 'button'; item.className = className; item.textContent = label; item.addEventListener('click', handler); return item; }
    function moveBlock(index, delta) { var next = index + delta; if (!proposal || next < 0 || next >= proposal.blocks.length) return; var moved = proposal.blocks.splice(index, 1)[0]; proposal.blocks.splice(next, 0, moved); renderCanvas(); }
    var attachmentPreviews = new Map();

    function renderImagePicker(holder, label, value, multiple, onChange) {
        if (!window.wp || !wp.media) return;
        var ids = (multiple ? (Array.isArray(value) ? value : []) : [value]).map(Number).filter(Boolean);
        var panel = document.createElement('div');
        panel.className = 'tempel-canvas-media';
        var title = document.createElement('strong');
        title.textContent = label;
        var previews = document.createElement('div');
        previews.className = 'tempel-canvas-media__previews';
        var choose = button(multiple ? 'Kies afbeeldingen' : 'Kies afbeelding', 'button button-secondary', function () {
            var dialog = node('tempel-blog-dialog');
            var frame = wp.media({
                title: label,
                library: { type: 'image' },
                button: { text: multiple ? 'Gebruik afbeeldingen' : 'Gebruik afbeelding' },
                multiple: multiple
            });
            frame.on('open', function () {
                var selection = frame.state().get('selection');
                selection.reset(ids.map(function (id) { return wp.media.attachment(id); }));
            });
            frame.on('select', function () {
                var selected = frame.state().get('selection').toJSON();
                selected.forEach(function (attachment) { attachmentPreviews.set(attachment.id, attachment); });
                ids = selected.map(function (attachment) { return attachment.id; });
                update();
            });
            var scroll = dialog.scrollTop;
            var generatorOverlay = node('tempel-post-generator');
            mediaOpen = true;
            dialog.close();
            if (generatorOverlay && generatorOverlay.open) generatorOverlay.close();
            frame.once('close', function () {
                frame.detach();
                if (generatorOverlay && !generatorOverlay.open) generatorOverlay.showModal();
                dialog.showModal();
                mediaOpen = false;
                dialog.scrollTop = scroll;
                choose.focus({ preventScroll: true });
            });
            frame.open();
        });
        var clear = button('Verwijderen', 'button button-secondary', function () {
            ids = [];
            update();
        });
        function refresh() {
            previews.replaceChildren();
            clear.hidden = !ids.length;
            ids.forEach(function (id) {
                var image = document.createElement('img');
                var attachment = attachmentPreviews.get(id);
                function setPreview(data) {
                    image.src = (data.sizes && data.sizes.thumbnail && data.sizes.thumbnail.url) || data.url;
                    image.alt = data.alt || data.title || '';
                }
                if (attachment) setPreview(attachment);
                else {
                    var model = wp.media.attachment(id);
                    model.fetch().done(function () { setPreview(model.toJSON()); });
                }
                previews.appendChild(image);
            });
        }
        function update() {
            onChange(multiple ? ids : (ids[0] || 0));
            refresh();
            saveChat();
        }
        panel.append(title, previews, choose, clear);
        holder.appendChild(panel);
        refresh();
    }

    var canvasEditors = [];
    var editorSequence = 0;

    function renderRichEditor(holder, label, html, onChange) {
        var textarea = document.createElement('textarea');
        textarea.id = 'tempel-canvas-editor-' + (++editorSequence);
        textarea.className = 'wp-editor-area';
        textarea.rows = 8;
        textarea.value = html || '';
        textarea.setAttribute('aria-label', label);
        textarea.addEventListener('input', function () { onChange(textarea.value); });

        var wrapper = document.createElement('div');
        wrapper.className = 'tempel-canvas-classic-editor';
        wrapper.appendChild(textarea);
        holder.appendChild(wrapper);
        canvasEditors.push({ textarea: textarea, onChange: onChange, initialized: false });
    }

    function initializeCanvasEditors() {
        if (!wp.editor || !wp.editor.initialize || !node('tempel-blog-dialog').open) return;
        canvasEditors.forEach(function (editor) {
            if (editor.initialized) return;
            wp.editor.initialize(editor.textarea.id, {
                tinymce: window.tinymce ? { height: 240, resize: true } : false,
                quicktags: true
            });
            editor.initialized = true;
        });
    }

    function syncCanvasEditors() {
        canvasEditors.forEach(function (editor) {
            var html = editor.initialized ? wp.editor.getContent(editor.textarea.id) : editor.textarea.value;
            editor.onChange(html);
        });
    }

    function removeCanvasEditors() {
        syncCanvasEditors();
        canvasEditors.forEach(function (editor) {
            if (editor.initialized) wp.editor.remove(editor.textarea.id);
        });
        canvasEditors = [];
    }

    function renderField(field, holder, values) {
        if (!values || typeof values !== 'object') values = {};
        if (field.type === 'repeater') {
            var repeater = document.createElement('section'); repeater.className = 'tempel-content-repeater';
            var heading = document.createElement('header'); var name = document.createElement('strong'); name.textContent = field.label; var add = button('Rij toevoegen', 'button button-secondary', function () { if (!Array.isArray(values[field.name])) values[field.name] = []; values[field.name].push({}); renderCanvas(); }); heading.append(name, add); repeater.appendChild(heading);
            var rows = Array.isArray(values[field.name]) ? values[field.name] : []; values[field.name] = rows;
            rows.forEach(function (row, rowIndex) { var rowNode = document.createElement('div'); rowNode.className = 'tempel-content-repeater__row'; var rowHeader = document.createElement('header'); var rowName = document.createElement('span'); rowName.textContent = 'Rij ' + (rowIndex + 1); rowHeader.append(rowName, button('Verwijderen', 'tempel-content-block__remove', function () { rows.splice(rowIndex, 1); renderCanvas(); })); rowNode.appendChild(rowHeader); var rowFields = document.createElement('div'); rowFields.className = 'tempel-content-block__fields'; (field.fields || []).forEach(function (sub) { renderField(sub, rowFields, row); }); rowNode.appendChild(rowFields); repeater.appendChild(rowNode); });
            holder.appendChild(repeater); return;
        }
        if (field.type === 'group') {
            if (!values[field.name] || typeof values[field.name] !== 'object') values[field.name] = {};
            var group = document.createElement('fieldset'); group.className = 'tempel-content-group'; var legend = document.createElement('legend'); legend.textContent = field.label; group.appendChild(legend); var groupFields = document.createElement('div'); groupFields.className = 'tempel-content-block__fields'; (field.fields || []).forEach(function (sub) { renderField(sub, groupFields, values[field.name]); }); group.appendChild(groupFields); holder.appendChild(group); return;
        }
        if ((field.type === 'image' || field.type === 'gallery') && window.wp && wp.media) {
            renderImagePicker(holder, field.label, values[field.name], field.type === 'gallery', function (value) {
                values[field.name] = value;
            });
            return;
        }
        var label = document.createElement('label'); var caption = document.createElement('span'); caption.textContent = field.label; label.appendChild(caption);
        if (field.type === 'wysiwyg') {
            var richField = document.createElement('div');
            richField.className = 'tempel-canvas-rich-field';
            richField.appendChild(caption);
            renderRichEditor(richField, field.label, values[field.name], function (html) { values[field.name] = html; });
            holder.appendChild(richField);
            return;
        }
        if (field.editable) { var input = document.createElement(['text', 'url', 'email', 'number'].indexOf(field.type) !== -1 ? 'input' : 'textarea'); if (input.tagName === 'TEXTAREA') input.rows = 3; input.value = values[field.name] || ''; input.addEventListener('input', function () { values[field.name] = input.value; }); label.appendChild(input); }
        else { var placeholder = document.createElement('div'); placeholder.className = 'tempel-content-block__placeholder'; placeholder.textContent = field.type === 'image' ? 'Afbeelding later kiezen' : field.label + ' later invullen'; label.appendChild(placeholder); }
        holder.appendChild(label);
    }
    function renderCanvas() {
        var canvas = node('tempel-blog-content'); var target = targetById(proposal && proposal.target);
        removeCanvasEditors();
        canvas.replaceChildren();
        if (!target || !target.layouts.length) {
            if (proposal) {
                var heading = document.createElement('h3');
                heading.textContent = 'Hoofdtekst';
                canvas.appendChild(heading);
                var currentProposal = proposal;
                renderRichEditor(canvas, heading.textContent, currentProposal.content_html, function (html) { currentProposal.content_html = html; });
                initializeCanvasEditors();
            }
            return;
        }
        function hasText(value) {
            if (typeof value === 'string') return value.trim() !== '';
            return Boolean(value && typeof value === 'object' && Object.values(value).some(hasText));
        }
        if ((proposal.blocks || []).length && !proposal.blocks.some(function (block) { return hasText(block.fields); })) {
            var preview = document.createElement('section');
            preview.className = 'tempel-content-block__preview';
            var heading = document.createElement('h3');
            heading.textContent = 'Beschikbare voorsteltekst';
            var body = document.createElement('div');
            if (proposal.content_html) renderHtml(body, proposal.content_html);
            else body.textContent = 'Dit voorstel bevat geen tekst in de blokvelden. Gebruik Aanpassen om bloktekst te laten maken.';
            preview.append(heading, body);
            canvas.appendChild(preview);
        }
        (proposal.blocks || []).forEach(function (block, index) {
            var schema = layoutByName(target, block.layout); if (!schema) return;
            var card = document.createElement('article'); card.className = 'tempel-content-block';
            var header = document.createElement('header'); var heading = document.createElement('div'); var count = document.createElement('span'); count.textContent = String(index + 1); var title = document.createElement('strong'); title.textContent = schema.label; heading.append(count, title);
            var actions = document.createElement('div'); actions.append(button('↑', 'tempel-content-block__move', function () { moveBlock(index, -1); }), button('↓', 'tempel-content-block__move', function () { moveBlock(index, 1); }), button('Verwijderen', 'tempel-content-block__remove', function () { proposal.blocks.splice(index, 1); renderCanvas(); })); header.append(heading, actions); card.appendChild(header);
            var fields = document.createElement('div'); fields.className = 'tempel-content-block__fields';
            if (!block.fields) block.fields = {};
            (schema.fields || []).forEach(function (field) { renderField(field, fields, block.fields); });
            if (!fields.hasChildNodes()) {
                var empty = document.createElement('p');
                empty.className = 'tempel-content-block__placeholder';
                empty.textContent = 'Dit blok heeft geen bewerkbare velden in Canvas.';
                fields.appendChild(empty);
            }
            card.appendChild(fields);
            canvas.appendChild(card);
        });
        if (!(proposal.blocks || []).length) { var empty = document.createElement('p'); empty.className = 'tempel-content-canvas__empty'; empty.textContent = 'Voeg een eerste onderdeel toe.'; canvas.appendChild(empty); }
        initializeCanvasEditors();
    }
    function configureCanvas(target) { var select = node('tempel-canvas-add-layout'); var add = node('tempel-canvas-add'); select.replaceChildren(); if (!target || !target.layouts.length) { select.hidden = true; add.hidden = true; return; } (target.layouts || []).forEach(function (layout) { var option = document.createElement('option'); option.value = layout.name; option.textContent = layout.label; select.appendChild(option); }); select.hidden = false; add.hidden = false; }
    var chatId = new URLSearchParams(location.search).get('chat') || String(Date.now());
    var saved = false;

    function recentChats() {
        try {
            var entries = JSON.parse(localStorage.getItem(chatStorageKey()) || '[]');
            return Array.isArray(entries) ? entries : [];
        }
        catch (error) { return []; }
    }

    function chatStorageKey() {
        return 'tempel-chats:' + document.querySelector('.tempel-workspace-sidebar').dataset.user;
    }

    function saveChat() {
        if (listOverlay) return;
        var topic = node('tempel-blog-topic').value.trim();
        if (!topic) return;
        var entry = { id: chatId, topic: topic, target: node('tempel-blog-target').value,
            search: node('tempel-blog-search-question').value, instruction: node('tempel-blog-instruction').value,
            conversation: conversation, legacy: legacyConversation, turns: turns, questions: pendingQuestions, proposal: proposal, saved: saved };
        try {
            var others = recentChats().filter(function (chat) { return chat.id !== chatId; });
            localStorage.setItem(chatStorageKey(), JSON.stringify([entry].concat(others).slice(0, 8)));
            var url = new URL(location.href);
            url.searchParams.set('chat', chatId);
            history.replaceState(null, '', url.href);
            renderChats();
        } catch (error) { text('tempel-blog-message', 'Deze browser kon de chat niet bewaren.'); }
    }

    function renderChats() {
        var list = node('tempel-recent-chats');
        var base = list.parentElement.querySelector('a').href;
        list.replaceChildren();
        recentChats().forEach(function (chat) {
            var url = new URL(base);
            url.searchParams.set('chat', chat.id);
            var item = document.createElement('li');
            var link = document.createElement('a');
            link.href = url.href;
            link.textContent = chat.topic;
            link.title = chat.topic;
            if (chat.id === chatId && node('tempel-blog-form')) link.setAttribute('aria-current', 'page');
            item.append(link);
            list.append(item);
        });
    }

    function appendTurn(message, isReply, animate) {
        var bubble = document.createElement('p');
        bubble.className = 'tempel-chat__bubble';
        if (isReply) bubble.classList.add('tempel-chat__bubble--reply');
        if (animate) bubble.classList.add('tempel-chat__bubble--enter');
        bubble.textContent = message;
        node('tempel-chat-history').appendChild(bubble);
    }

    function showQuestion() {
        var question = node('tempel-blog-questions');
        var active = pendingQuestions.length > 0;
        node('tempel-blog-chat').hidden = !active;
        node('tempel-blog-reply').hidden = !active;
        node('tempel-chat-skip').hidden = !active;
        text('tempel-blog-generate', active ? 'Stuur antwoord' : 'Verder');
        if (!active) return;
        node('tempel-blog-generate').hidden = false;
        var next = question.cloneNode(false);
        next.textContent = pendingQuestions[0];
        question.replaceWith(next);
        node('tempel-blog-reply').focus();
    }

    function answerQuestion(skip) {
        var reply = node('tempel-blog-reply');
        var answer = reply.value.trim();
        if (!skip && !answer) {
            text('tempel-blog-message', 'Vul je antwoord in.');
            reply.focus();
            return;
        }
        var question = pendingQuestions.shift();
        var response = skip ? 'Overgeslagen' : answer;
        conversation += 'Tempel Studio\n' + question + '\n\nJij\n' + response + '\n\n';
        turns.push({ question: question, answer: response });
        appendTurn(question, false, false);
        appendTurn(response, true, true);
        reply.value = '';
        text('tempel-blog-message', '');
        showQuestion();
        saveChat();
        if (!pendingQuestions.length) generate();
    }

    function showTopicReply(show) {
        if (show) node('tempel-chat-type-reply').disabled = true;
        var topic = node('tempel-blog-topic');
        var reply = node('tempel-chat-topic-reply');
        topic.hidden = show;
        reply.hidden = !show;
        reply.textContent = show ? topic.value.trim() : '';
    }

    function recordAnalysis() {
        var message = 'Analyse afgerond';
        turns.push({ question: message });
        appendTurn(message, false, true);
    }

    function requestRevision() {
        var input = node('tempel-chat-revision-text');
        var revision = input.value.trim();
        if (!revision) {
            input.focus();
            return;
        }
        if (!proposal || node('tempel-blog-generate').disabled || saved) return;

        var previous = JSON.stringify(proposal).slice(0, 2600);
        var question = 'Wat wil je aanpassen?';
        conversation += 'Eerder voorstel (fragment): ' + previous + '\n\n' +
            'Tempel Studio\n' + question + '\n\nJij\n' + revision + '\n\n';
        turns.push({ question: question, answer: revision });
        appendTurn(question, false, false);
        appendTurn(revision, true, true);
        input.value = '';
        node('tempel-chat-revision').hidden = true;
        node('tempel-chat-revision-send').hidden = true;
        node('tempel-blog-open').hidden = true;
        node('tempel-blog-generate').hidden = false;
        proposal = null;
        saveChat();
        generate();
    }

    function showResult(result) {
        showTopicReply(true);
        if (Array.isArray(result.questions) && result.questions.length) {
            proposal = null;
            pendingQuestions = result.questions
                .map(function (question) { return question.replace(/^\s*\d+[.)]\s*/, '').trim(); })
                .filter(Boolean);
            node('tempel-blog-progress').hidden = true;
            text('tempel-blog-message', '');
            showQuestion();
            saveChat();
            return;
        }
        pendingQuestions = [];
        showQuestion();
        proposal = result;
        node('tempel-blog-title').value = result.title || '';
        var featured = node('tempel-blog-featured');
        featured.replaceChildren();
        renderImagePicker(featured, 'Uitgelichte afbeelding', result.featured_image_id, false, function (value) {
            proposal.featured_image_id = value;
        });
         text('tempel-blog-excerpt', result.excerpt); text('tempel-blog-seo-title', result.seo_title); text('tempel-blog-meta-description', result.meta_description); configureCanvas(targetById(result.target)); renderCanvas(); node('tempel-blog-progress').hidden = true; node('tempel-blog-chat').hidden = true; node('tempel-blog-open').hidden = false; node('tempel-blog-result').hidden = false; node('tempel-blog-generate').hidden = true; text('tempel-blog-message', ''); saveChat();
    }
    function poll(jobId) { wp.apiFetch({ path: tempelBlogGenerator.statusPath + encodeURIComponent(jobId), method: 'GET', headers: { 'X-WP-Nonce': tempelBlogGenerator.nonce } }).then(function (job) { setProgress(job); if (job.status === 'complete') { recordAnalysis(); showResult(job.result || {}); node('tempel-blog-generate').disabled = false; return; } if (job.status === 'failed') throw new Error(job.error || 'Het contentvoorstel kon niet worden gemaakt.'); window.setTimeout(function () { poll(jobId); }, 1800); }).catch(function (error) { node('tempel-blog-generate').disabled = false; node('tempel-blog-generate').hidden = false; showTopicReply(Boolean(conversation)); node('tempel-blog-progress').hidden = true; text('tempel-blog-message', error && error.message ? error.message : 'Het contentvoorstel kon niet worden gemaakt.'); }); }
    var conversation = '';
    var legacyConversation = '';
    var pendingQuestions = [];
    var turns = [];
    var lastBrief = '';

    function generate() {
        var submit = node('tempel-blog-generate');
        if (saved || submit.disabled) return;
        var topic = node('tempel-blog-topic').value.trim();
        if (!topic) {
            text('tempel-blog-message', 'Vul eerst een onderwerp in.');
            node('tempel-blog-topic').focus();
            return;
        }
        var brief = JSON.stringify(['topic', 'search-question', 'instruction', 'target'].map(function (key) {
            return node('tempel-blog-' + key).value.trim();
        }));
        if (brief !== lastBrief) {
            conversation = '';
            legacyConversation = '';
            turns = [];
            pendingQuestions = [];
            proposal = null;
            node('tempel-blog-open').hidden = true;
            node('tempel-chat-history').replaceChildren();
            node('tempel-blog-reply').value = '';
            showQuestion();
            lastBrief = brief;
        }
        if (pendingQuestions.length) {
            answerQuestion(false);
            return;
        }
        submit.disabled = true;
        submit.hidden = true;
        showTopicReply(true);
        text('tempel-blog-message', '');
        setProgress({ progress: 5, phase: 'Voorbeelden, layouts en DNA verzamelen' });
        wp.apiFetch({
            path: tempelBlogGenerator.startPath,
            method: 'POST',
            headers: { 'X-WP-Nonce': tempelBlogGenerator.nonce },
            data: {
                conversation: conversation.slice(-6000),
                topic: topic,
                search_question: node('tempel-blog-search-question').value.trim(),
                instruction: node('tempel-blog-instruction').value.trim(),
                target: node('tempel-blog-target').value
            }
        }).then(function (response) {
            if (!response || !response.job_id) throw new Error('De generator kon niet worden gestart.');
            poll(response.job_id);
        }).catch(function (error) {
            submit.disabled = false;
            submit.hidden = false;
            showTopicReply(Boolean(conversation));
            node('tempel-blog-progress').hidden = true;
            text('tempel-blog-message', error && error.message ? error.message : 'De generator kon niet worden gestart.');
        });
    }
    function create(status) { if (!proposal || saved) return; syncCanvasEditors(); var draft = node('tempel-blog-draft'); var publish = node('tempel-blog-publish'); draft.disabled = true; publish.disabled = true; text('tempel-blog-save-message', status === 'publish' ? 'Publiceren…' : 'Concept opslaan…'); wp.apiFetch({ path: tempelBlogGenerator.createPath, method: 'POST', headers: { 'X-WP-Nonce': tempelBlogGenerator.nonce }, data: { status: status, proposal: proposal } }).then(function (response) { saved = true; saveChat(); var box = node('tempel-blog-save-message'); box.replaceChildren(document.createTextNode(status === 'publish' ? 'De content is gepubliceerd. ' : 'De content is als concept opgeslagen. ')); if (response.edit_url) { var link = document.createElement('a'); link.href = response.edit_url; link.textContent = 'Content bewerken'; box.appendChild(link); } draft.hidden = true; publish.hidden = true; node('tempel-blog-regenerate').hidden = true; }).catch(function (error) { draft.disabled = false; publish.disabled = false; text('tempel-blog-save-message', error && error.message ? error.message : 'De content kon niet worden opgeslagen.'); }); }
    document.addEventListener('DOMContentLoaded', function () {
        var sidebar = document.querySelector('.tempel-workspace-sidebar');
        if (sidebar) {
            renderChats();
            sidebar.addEventListener('click', function (event) {
                var tab = event.target.closest('[data-workspace-tab]');
                if (!tab) return;
                sidebar.querySelectorAll('[data-workspace-tab]').forEach(function (button) { button.setAttribute('aria-pressed', String(button === tab)); });
                sidebar.querySelectorAll('[data-workspace-panel]').forEach(function (panel) { panel.hidden = panel.dataset.workspacePanel !== tab.dataset.workspaceTab; });
            });
        }
        var open = node('tempel-blog-open'); var dialog = node('tempel-blog-dialog'); if (!open || !dialog) return; var targetSelect = node('tempel-blog-target');
        var choices = node('tempel-chat-types');
        var typeReply = node('tempel-chat-type-reply');
        var targetOptions = listOverlay ? [] : [{ id: 'blog', label: targetSelect.dataset.blogLabel }];
        var typeCounts = new Map();
        targets.forEach(function (target) {
            typeCounts.set(target.post_type_label, (typeCounts.get(target.post_type_label) || 0) + 1);
        });
        targets.forEach(function (target) {
            var label = target.post_type_label;
            if (typeCounts.get(label) > 1) label += ' · ' + target.field_label;
            targetOptions.push({ id: target.id, label: label });
        });
        function chooseType(option, focus) {
            targetSelect.value = option.id;
            typeReply.textContent = option.label;
            choices.hidden = true;
            typeReply.hidden = false;
            node('tempel-chat-description').hidden = false;
            if (focus) node('tempel-blog-topic').focus();
        }
        targetOptions.forEach(function (option) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'button button-secondary';
            button.textContent = option.label;
            button.addEventListener('click', function () { chooseType(option, true); });
            choices.appendChild(button);
        });
        if (listOverlay) {
            var overlay = node('tempel-post-generator');
            var heading = document.querySelector('#wpbody-content .wrap .wp-heading-inline');
            var addNew = heading && heading.parentElement.querySelector('.page-title-action');
            var anchor = addNew || heading;
            if (anchor) {
                var launch = button(tempelBlogGenerator.launchLabel, 'tempel-post-generator-launch', function () {
                    overlay.showModal();
                    if (targetSelect.value) node('tempel-blog-topic').focus();
                });
                var icon = document.createElement('span');
                icon.setAttribute('aria-hidden', 'true');
                icon.textContent = '✦';
                launch.prepend(icon);
                anchor.after(launch);
            }
            overlay.querySelector('[data-tempel-close-generator]').addEventListener('click', function () { overlay.close(); });
            overlay.addEventListener('close', function () { if (saved && !mediaOpen) location.reload(); });
            if (targetOptions.length === 1) {
                chooseType(targetOptions[0], false);
                node('tempel-chat-type-question').hidden = true;
                typeReply.hidden = true;
            }
        }
        typeReply.addEventListener('click', function () {
            if (node('tempel-blog-generate').disabled || saved) return;
            choices.hidden = false;
            typeReply.hidden = true;
            node('tempel-chat-description').hidden = true;
            choices.firstElementChild.focus();
        });
        open.addEventListener('click', function () { dialog.showModal(); initializeCanvasEditors(); }); node('tempel-blog-generate').addEventListener('click', generate); node('tempel-blog-regenerate').addEventListener('click', function () { dialog.close(); node('tempel-chat-revision').hidden = false; node('tempel-chat-revision-send').hidden = false; node('tempel-chat-revision-text').focus(); }); node('tempel-blog-draft').addEventListener('click', function () { create('draft'); }); node('tempel-blog-publish').addEventListener('click', function () { create('publish'); });
        node('tempel-chat-revision-send').addEventListener('click', requestRevision);
        document.querySelectorAll('.tempel-chat__composer textarea').forEach(function (input) {
            input.addEventListener('keydown', function (event) {
                if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return;
                event.preventDefault();
                if (input.id === 'tempel-chat-revision-text') requestRevision();
                else generate();
            });
        });
        node('tempel-chat-skip').addEventListener('click', function () {
            if (pendingQuestions.length) answerQuestion(true);
        });
        var recent = !listOverlay && recentChats().find(function (chat) { return chat.id === chatId; });
        if (recent) {
            chooseType(targetOptions.find(function (option) { return option.id === recent.target; }) || targetOptions[0], false);
            node('tempel-blog-topic').value = recent.topic;
            node('tempel-blog-search-question').value = recent.search || '';
            node('tempel-blog-instruction').value = recent.instruction || '';
            conversation = recent.conversation || '';
            saved = recent.saved;
            lastBrief = JSON.stringify(['topic', 'search-question', 'instruction', 'target'].map(function (key) { return node('tempel-blog-' + key).value.trim(); }));
            turns = Array.isArray(recent.turns) ? recent.turns : [];
            legacyConversation = recent.legacy || (recent.turns ? '' : conversation);
            if (legacyConversation) appendTurn(legacyConversation, false, false);
            turns.forEach(function (turn) {
                appendTurn(turn.question, false, false);
                if (turn.answer) appendTurn(turn.answer, true, false);
            });
            if (recent.proposal) showResult(recent.proposal);
            else if (recent.questions && recent.questions.length) showResult({ questions: recent.questions });
            else if (conversation) showTopicReply(true);
            if (saved) {
                node('tempel-blog-draft').hidden = true;
                node('tempel-blog-publish').hidden = true;
                text('tempel-blog-save-message', 'Dit voorstel is al opgeslagen.');
            }
        }
        node('tempel-blog-title').addEventListener('input', function (event) {
            if (!proposal) return;
            proposal.title = event.target.value.trim();
            proposal.slug = '';
        });
        dialog.addEventListener('close', function () { if (proposal) { syncCanvasEditors(); saveChat(); } });
        [['tempel-blog-excerpt', 'excerpt'], ['tempel-blog-seo-title', 'seo_title'], ['tempel-blog-meta-description', 'meta_description']].forEach(function (binding) { node(binding[0]).addEventListener('input', function () { if (proposal) proposal[binding[1]] = node(binding[0]).textContent.trim(); }); });
        node('tempel-canvas-add').addEventListener('click', function () { var target = targetById(proposal && proposal.target); var layout = layoutByName(target, node('tempel-canvas-add-layout').value); if (!layout) return; proposal.blocks.push({ layout: layout.name, label: layout.label, fields: {} }); renderCanvas(); });
    });
}());
