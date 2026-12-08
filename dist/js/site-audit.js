(function () {
    'use strict';
    var timer = null;
    function byId(id) { return document.getElementById(id); }
    function setText(id, value) { var node = byId(id); if (node) node.textContent = value || ''; }
    function setProgress(job) {
        var box = byId('tempel-site-audit-progress'); if (!box) return;
        box.hidden = false;
        var value = Math.max(5, Math.min(100, Number(job.progress || 5)));
        box.querySelector('progress').value = value;
        setText('tempel-site-audit-phase', job.phase || 'Website controleren');
        setText('tempel-site-audit-percent', value + '%');
        if (window.tempelUpdateActivity) window.tempelUpdateActivity(box.id, job);
    }
    function proposalText(result, action) {
        if (action === 'meta_description') return (result.seo && result.seo.meta_description) || '';
        if (action === 'seo_title') return (result.seo && result.seo.title) || '';
        var rewrites = result.rewrite_sections || [];
        if (rewrites.length && rewrites[0].proposal) return rewrites[0].proposal;
        var recommendations = result.recommendations || [];
        if (recommendations.length && recommendations[0].proposal) return recommendations[0].proposal;
        return result.verdict || 'Er kon geen concreet tekstvoorstel worden gemaakt.';
    }
    function showProposal(article, result, action) {
        var old = article.querySelector('.tempel-site-audit-proposal'); if (old) old.remove();
        var box = document.createElement('div'); box.className = 'tempel-site-audit-proposal';
        var heading = document.createElement('strong'); heading.textContent = 'Voorstel';
        var proposal = proposalText(result, action);
        if (!proposal) throw new Error('Tempel Studio gaf voor dit verbeterpunt geen bruikbare oplossing terug.');
        var text = document.createElement('p'); text.textContent = proposal;
        var note = document.createElement('small'); note.textContent = 'Controleer het voorstel en neem het alleen over als het feitelijk klopt. Er is niets automatisch gewijzigd.';
        var copy = document.createElement('button'); copy.type = 'button'; copy.className = 'button button-secondary'; copy.textContent = 'Kopiëren';
        copy.addEventListener('click', function () { navigator.clipboard.writeText(text.textContent || '').then(function () { copy.textContent = 'Gekopieerd ✓'; }); });
        if ((action === 'seo_title' || action === 'meta_description') && (article.dataset.currentValue || '').trim()) {
            var comparison = document.createElement('div'); comparison.className = 'tempel-site-audit-proposal__comparison';
            var oldBlock = document.createElement('div'); var oldLabel = document.createElement('strong'); oldLabel.textContent = 'Huidig'; var oldText = document.createElement('p'); oldText.textContent = article.dataset.currentValue; oldBlock.appendChild(oldLabel); oldBlock.appendChild(oldText);
            var newBlock = document.createElement('div'); var newLabel = document.createElement('strong'); newLabel.textContent = 'Voorstel'; var newText = document.createElement('p'); newText.textContent = proposal; newBlock.appendChild(newLabel); newBlock.appendChild(newText);
            comparison.appendChild(oldBlock); comparison.appendChild(newBlock); box.appendChild(comparison);
        } else {
            box.appendChild(heading);
            box.appendChild(text);
        }
        box.appendChild(note);
        if (action === 'seo_title' || action === 'meta_description') {
            var apply = document.createElement('button');
            apply.type = 'button';
            apply.className = 'button button-primary';
            apply.textContent = 'Toepassen';
            function submitProposal(confirmReview) {
                return wp.apiFetch({
                    path: tempelSiteAudit.optimizationApplyPath,
                    method: 'POST',
                    headers: { 'X-WP-Nonce': tempelSiteAudit.nonce },
                    data: { post_id: Number(article.dataset.postId), action: action, value: proposal, confirm_review: confirmReview }
                });
            }
            apply.addEventListener('click', function () {
                if (!window.confirm('Heb je dit voorstel gecontroleerd? Klik op OK om het live SEO-veld bij te werken.\n\n' + proposal)) return;
                apply.disabled = true;
                apply.textContent = 'Opslaan…';
                submitProposal(false).then(function (response) {
                    return response.saved_for_review ? submitProposal(true) : response;
                }).then(function (response) {
                    if (!response.applied) throw new Error('Het voorstel is nog niet toegepast.');
                    apply.textContent = 'Toegepast ✓';
                    note.textContent = 'Opgeslagen in ' + (response.source || 'de SEO-plugin') + '.';
                    article.dataset.currentValue = proposal;
                    article.classList.add('is-applied');
                    if (article.dataset.state !== 'resolved') saveFindingState(article, 'resolved');
                }).catch(function (error) {
                    apply.disabled = false;
                    apply.textContent = 'Opnieuw toepassen';
                    note.textContent = error && error.message ? error.message : 'Het voorstel kon niet worden opgeslagen.';
                });
            });
            box.appendChild(apply);
        } else {
            box.appendChild(copy);
        }
        article.appendChild(box);
        box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
    function generateFindingProposal(article, button, status) {
        var action = article.dataset.generate;
        var postId = Number(article.dataset.postId);
        var title = article.querySelector('h3').textContent;
        var description = article.querySelector('.tempel-site-audit-finding__description').textContent;
        var focus = 'Werk uitsluitend dit ene verbeterpunt uit. Zet de concrete oplossing als eerste voorstel in het antwoord. ' +
            'Verbeterpunt: ' + title + '. Bevinding: ' + description + '. Richting: ' + article.dataset.suggestion;
        if (action === 'seo_title') focus += ' Geef de oplossing als seo.title.';
        if (action === 'meta_description') focus += ' Geef de oplossing als seo.meta_description.';
        button.disabled = true;
        status.textContent = 'Oplossing genereren…';

        function fail(error) {
            button.disabled = false;
            status.textContent = error && error.message ? error.message : 'De oplossing kon niet worden gemaakt.';
        }
        function pollProposal(jobId) {
            if (!article.isConnected) return;
            wp.apiFetch({
                path: tempelSiteAudit.optimizationStatusPath + encodeURIComponent(jobId),
                method: 'GET',
                headers: { 'X-WP-Nonce': tempelSiteAudit.nonce }
            }).then(function (job) {
                if (!article.isConnected) return;
                if (job.status === 'complete') {
                    showProposal(article, job.result || {}, action);
                    status.textContent = '';
                    button.textContent = 'Opnieuw genereren';
                    button.disabled = false;
                    return;
                }
                if (job.status === 'failed') throw new Error(job.error || 'De oplossing kon niet worden gemaakt.');
                status.textContent = (job.phase || 'Oplossing genereren') + '…';
                window.setTimeout(function () { pollProposal(jobId); }, 1800);
            }).catch(fail);
        }
        wp.apiFetch({
            path: tempelSiteAudit.optimizationStartPath,
            method: 'POST',
            headers: { 'X-WP-Nonce': tempelSiteAudit.nonce },
            data: { post_id: postId, focus: focus }
        }).then(function (response) {
            if (!response || !response.job_id) throw new Error('De oplossing kon niet worden gestart.');
            pollProposal(response.job_id);
        }).catch(fail);
    }
    function render(result) {
        var section = byId('tempel-site-audit-result');
        var list = byId('tempel-site-audit-findings');
        var findings = result.findings || [];
        var start = byId('tempel-site-audit-start');
        start.textContent = 'Opnieuw scannen';
        start.classList.replace('button-primary', 'button-secondary');
        byId('tempel-site-audit-intro').classList.add('is-compact');
        byId('tempel-workspace-page-actions').appendChild(start);
        renderRecentFindings(findings);
        section.hidden = false; list.innerHTML = '';
        setText('tempel-site-audit-score', String(result.score || 0));
        var overview = (result.scanned_posts || 0) + ' onderdelen en ' + (result.checked_links || 0) + ' interne links gecontroleerd';
        if (result.reviewed_posts) overview += ' · ' + result.reviewed_posts + ' redactioneel beoordeeld';
        if (result.content_review_message) overview += ' · ' + result.content_review_message;
        overview += ' · ' + Number(result.tokens_used || 0).toLocaleString('nl-NL') + ' AI-tokens';
        setText('tempel-site-audit-summary', overview);
        setText('tempel-site-audit-console-note', result.console_note || '');
        function createFinding(item) {
            var article = document.createElement('article');
            article.className = 'tempel-site-audit-finding is-' + String(item.priority || 'low');
            article.dataset.findingId = item.id || '';
            article.dataset.state = item.state || 'open';
            if (item.post_id) {
                article.dataset.generate = item.action || 'solution';
                article.dataset.postId = item.post_id;
                article.dataset.suggestion = item.suggestion || '';
            }
            if (typeof item.current_value === 'string') article.dataset.currentValue = item.current_value;
            var body = document.createElement('div');
            var title = document.createElement('h3');
            title.textContent = item.title || '';
            var description = document.createElement('p');
            description.className = 'tempel-site-audit-finding__description';
            description.textContent = item.description || '';
            body.append(title, description);
            article.appendChild(body);

            var actions = document.createElement('div');
            actions.className = 'tempel-site-audit-finding__actions';
            var status = document.createElement('p');
            status.className = 'tempel-site-audit-finding__status';
            status.setAttribute('role', 'status');
            if (tempelSiteAudit.studioEnabled && item.post_id) {
                var generate = document.createElement('button');
                generate.type = 'button';
                generate.className = 'button button-primary';
                generate.textContent = 'Genereer oplossing';
                generate.addEventListener('click', function () { generateFindingProposal(article, generate, status); });
                actions.appendChild(generate);
            }
            var links = document.createElement('div');
            links.className = 'tempel-site-audit-finding__links';
            var ignore = document.createElement('button');
            ignore.type = 'button';
            ignore.dataset.state = 'ignored';
            ignore.textContent = item.state === 'ignored' ? 'Negeren ✓' : 'Negeren';
            ignore.setAttribute('aria-pressed', String(item.state === 'ignored'));
            links.appendChild(ignore);
            var viewUrl = item.post_id ? item.view_url : item.url;
            if (viewUrl) {
                var view = document.createElement('a');
                view.href = viewUrl;
                view.textContent = 'Bekijken';
                links.appendChild(view);
            }
            actions.append(links, status);
            article.appendChild(actions);
            if (item.suggestion) {
                var info = document.createElement('details');
                info.className = 'tempel-site-audit-finding__info';
                var infoToggle = document.createElement('summary');
                infoToggle.textContent = 'Uitleg';
                var infoText = document.createElement('p');
                infoText.textContent = item.suggestion;
                info.append(infoToggle, infoText);
                var detail = document.createElement('div');
                detail.className = 'tempel-site-audit-finding__detail';
                description.replaceWith(detail);
                detail.append(description, info);
            }
            return article;
        }
        var groups = [];
        var groupIndex = {};
        findings.forEach(function (item) {
            var key = item.post_id ? 'post-' + String(item.post_id) : 'site-' + String(item.item || 'Websitebreed');
            if (!groupIndex[key]) {
                groupIndex[key] = { key: key, title: item.item || 'Websitebreed', type: item.item_type || (item.post_id ? 'Onderdeel' : 'Websitebreed'), items: [] };
                groups.push(groupIndex[key]);
            }
            groupIndex[key].items.push(item);
        });
        groups.forEach(function (group) {
            var wrapper = document.createElement('details'); wrapper.className = 'tempel-site-audit-group';
            var summary = document.createElement('summary');
            var heading = document.createElement('div'); heading.className = 'tempel-site-audit-group__heading';
            var type = document.createElement('span'); type.textContent = group.type;
            var name = document.createElement('h3'); name.textContent = group.title;
            heading.appendChild(type); heading.appendChild(name);
            var count = document.createElement('strong'); count.textContent = group.items.length + (group.items.length === 1 ? ' verbeterpunt' : ' verbeterpunten');
            summary.appendChild(heading); summary.appendChild(count); wrapper.appendChild(summary);
            var content = document.createElement('div'); content.className = 'tempel-site-audit-group__content';
            group.items.forEach(function (item) { content.appendChild(createFinding(item)); });
            wrapper.appendChild(content); list.appendChild(wrapper);
        });
        if (!findings.length) { var empty = document.createElement('p'); empty.textContent = 'Geen aanvullende aandachtspunten gevonden.'; list.appendChild(empty); }
        byId('tempel-site-audit-progress').hidden = true;
    }
    function saveFindingState(article, state) {
        var id = article.dataset.findingId; if (!id) return;
        if (article.dataset.state === state) state = 'open';
        article.classList.add('is-saving');
        wp.apiFetch({ path: tempelSiteAudit.findingPath, method: 'POST', headers: { 'X-WP-Nonce': tempelSiteAudit.nonce }, data: { finding_id: id, state: state } }).then(function () {
            article.dataset.state = state; article.classList.remove('is-saving');
            article.querySelectorAll('[data-state]').forEach(function (button) { var active = button.dataset.state === state; button.setAttribute('aria-pressed', String(active)); button.textContent = 'Negeren' + (active ? ' ✓' : ''); });
        }).catch(function (error) { article.classList.remove('is-saving'); setText('tempel-site-audit-message', error && error.message ? error.message : 'De status kon niet worden opgeslagen.'); });
    }
    function renderRecentFindings(findings) {
        var list = byId('tempel-recent-findings');
        if (!list) return;
        list.replaceChildren();
        var open = findings.filter(function (item) { return !item.state || item.state === 'open'; }).slice(0, 6);
        open.forEach(function (finding) {
            var item = document.createElement('li');
            var link = document.createElement('a');
            var url = new URL(list.parentElement.querySelector('a').href);
            url.searchParams.set('finding', finding.id);
            link.href = url.href;
            link.textContent = [finding.item, finding.title].filter(Boolean).join(' · ');
            item.append(link);
            var chatLink = document.querySelector('[data-workspace-panel="chats"] > a');
            if (chatLink) {
                var chat = document.createElement('a');
                var chatUrl = new URL(chatLink.href);
                chatUrl.searchParams.set('topic', [finding.item, finding.title].filter(Boolean).join(' · '));
                chat.href = chatUrl.href;
                chat.className = 'tempel-workspace-finding-chat';
                chat.textContent = 'Uitwerken in chat';
                item.append(chat);
            }
            list.append(item);
        });
        if (!open.length) {
            var message = document.createElement('li');
            message.textContent = 'Geen openstaande verbeterpunten.';
            list.append(message);
        }
    }
    function poll(jobId, button) {
        wp.apiFetch({ path: tempelSiteAudit.statusPath + encodeURIComponent(jobId), method: 'GET', headers: { 'X-WP-Nonce': tempelSiteAudit.nonce } }).then(function (job) {
            setProgress(job);
            if (job.status === 'complete') { button.disabled = false; render(job.result || {}); return; }
            if (job.status === 'failed') throw new Error(job.error || 'De SEO-scan is mislukt.');
            timer = window.setTimeout(function () { poll(jobId, button); }, 1500);
        }).catch(function (error) { button.disabled = false; byId('tempel-site-audit-progress').hidden = true; setText('tempel-site-audit-message', error && error.message ? error.message : 'De SEO-scan is mislukt.'); });
    }
    document.addEventListener('DOMContentLoaded', function () {
        var button = byId('tempel-site-audit-start');
        if (byId('tempel-recent-findings')) {
            wp.apiFetch({ path: tempelSiteAudit.latestPath, method: 'GET', headers: { 'X-WP-Nonce': tempelSiteAudit.nonce } }).then(function (stored) {
                if (button && stored && stored.result) {
                    render(stored.result);
                    if (stored.finished_at) setText('tempel-site-audit-message', 'Laatste scan: ' + new Date(stored.finished_at * 1000).toLocaleDateString('nl-NL'));
                    var selected = new URLSearchParams(location.search).get('finding');
                    var item = Array.from(document.querySelectorAll('[data-finding-id]')).find(function (element) { return element.dataset.findingId === selected; });
                    if (item) {
                        item.closest('details').open = true;
                        item.scrollIntoView({ block: 'center' });
                    }
                } else renderRecentFindings((stored && stored.result && stored.result.findings) || []);
            }).catch(function () {});
        }
        if (!button) return;
        var list = byId('tempel-site-audit-findings');
        list.addEventListener('click', function (event) { var action = event.target.closest('button[data-state]'); if (action) saveFindingState(action.closest('.tempel-site-audit-finding'), action.dataset.state); });
        list.addEventListener('toggle', function (event) {
            var group = event.target; if (!group.classList || !group.classList.contains('tempel-site-audit-group') || !group.open) return;
            list.querySelectorAll('.tempel-site-audit-group[open]').forEach(function (other) { if (other !== group) other.open = false; });
        }, true);
        button.addEventListener('click', function () {
            if (timer) window.clearTimeout(timer);
            button.disabled = true; byId('tempel-site-audit-result').hidden = true;
            setText('tempel-site-audit-message', 'De SEO- en inhoudsscan is gestart.');
            setProgress({ phase: 'SEO-scan voorbereiden', progress: 5 });
            wp.apiFetch({ path: tempelSiteAudit.startPath, method: 'POST', headers: { 'X-WP-Nonce': tempelSiteAudit.nonce } }).then(function (response) {
                if (!response || !response.job_id) throw new Error('De SEO-scan kon niet worden gestart.');
                poll(response.job_id, button);
            }).catch(function (error) { button.disabled = false; byId('tempel-site-audit-progress').hidden = true; setText('tempel-site-audit-message', error && error.message ? error.message : 'De SEO-scan kon niet worden gestart.'); });
        });
    });
}());
