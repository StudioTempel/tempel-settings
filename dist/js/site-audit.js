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
    }
    function render(result) {
        var section = byId('tempel-site-audit-result');
        var list = byId('tempel-site-audit-findings');
        var findings = result.findings || [];
        section.hidden = false; list.innerHTML = '';
        var count = byId('tempel-insight-count');
        if (count) count.textContent = String(Number(count.dataset.staticCount || 0) + findings.filter(function (item) { return (item.state || 'open') === 'open'; }).length);
        setText('tempel-site-audit-score', String(result.score || 0));
        setText('tempel-site-audit-summary', (result.scanned_posts || 0) + ' onderdelen en ' + (result.checked_links || 0) + ' links gecontroleerd · 0 AI-tokens');
        setText('tempel-site-audit-console-note', result.console_note || '');
        findings.forEach(function (item) {
            var article = document.createElement('article');
            article.className = 'tempel-site-audit-finding is-' + String(item.priority || 'low');
            article.dataset.findingId = item.id || '';
            article.dataset.state = item.state || 'open';
            var body = document.createElement('div');
            var meta = document.createElement('span'); meta.textContent = String(item.area || '') + ' · ' + String(item.item || '');
            var title = document.createElement('h3'); title.textContent = item.title || '';
            var description = document.createElement('p'); description.textContent = item.description || '';
            body.appendChild(meta); body.appendChild(title); body.appendChild(description);
            if (item.suggestion) { var suggestion = document.createElement('p'); suggestion.className = 'tempel-site-audit-finding__suggestion'; var label = document.createElement('strong'); label.textContent = 'Suggestie: '; suggestion.appendChild(label); suggestion.appendChild(document.createTextNode(item.suggestion)); body.appendChild(suggestion); }
            article.appendChild(body);
            var actions = document.createElement('div'); actions.className = 'tempel-site-audit-finding__actions';
            if (item.url) { var link = document.createElement('a'); link.href = item.url; link.className = 'button button-secondary'; link.textContent = 'Openen'; actions.appendChild(link); }
            ['resolved', 'ignored'].forEach(function (state) { var action = document.createElement('button'); action.type = 'button'; action.className = 'button button-secondary'; action.dataset.state = state; var active = (item.state || 'open') === state; action.textContent = (state === 'resolved' ? 'Opgelost' : 'Negeren') + (active ? ' ✓' : ''); action.classList.toggle('is-active', active); actions.appendChild(action); });
            article.appendChild(actions);
            list.appendChild(article);
        });
        if (!findings.length) { var empty = document.createElement('p'); empty.textContent = 'Geen aanvullende aandachtspunten gevonden.'; list.appendChild(empty); }
        byId('tempel-site-audit-progress').hidden = true;
        section.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    function saveFindingState(article, state) {
        var id = article.dataset.findingId; if (!id) return;
        if (article.dataset.state === state) state = 'open';
        article.classList.add('is-saving');
        wp.apiFetch({ path: tempelSiteAudit.findingPath, method: 'POST', headers: { 'X-WP-Nonce': tempelSiteAudit.nonce }, data: { finding_id: id, state: state } }).then(function () {
            article.dataset.state = state; article.classList.remove('is-saving');
            article.querySelectorAll('[data-state]').forEach(function (button) { var active = button.dataset.state === state; button.classList.toggle('is-active', active); button.textContent = (button.dataset.state === 'resolved' ? 'Opgelost' : 'Negeren') + (active ? ' ✓' : ''); });
            var count = byId('tempel-insight-count');
            if (count) count.textContent = String(Number(count.dataset.staticCount || 0) + Array.prototype.filter.call(byId('tempel-site-audit-findings').querySelectorAll('.tempel-site-audit-finding'), function (finding) { return (finding.dataset.state || 'open') === 'open'; }).length);
        }).catch(function (error) { article.classList.remove('is-saving'); setText('tempel-site-audit-message', error && error.message ? error.message : 'De status kon niet worden opgeslagen.'); });
    }
    function poll(jobId, button) {
        wp.apiFetch({ path: tempelSiteAudit.statusPath + encodeURIComponent(jobId), method: 'GET', headers: { 'X-WP-Nonce': tempelSiteAudit.nonce } }).then(function (job) {
            setProgress(job);
            if (job.status === 'complete') { button.disabled = false; render(job.result || {}); return; }
            if (job.status === 'failed') throw new Error(job.error || 'De sitescan is mislukt.');
            timer = window.setTimeout(function () { poll(jobId, button); }, 1500);
        }).catch(function (error) { button.disabled = false; byId('tempel-site-audit-progress').hidden = true; setText('tempel-site-audit-message', error && error.message ? error.message : 'De sitescan is mislukt.'); });
    }
    document.addEventListener('DOMContentLoaded', function () {
        var button = byId('tempel-site-audit-start'); if (!button) return;
        var list = byId('tempel-site-audit-findings');
        list.addEventListener('click', function (event) { var action = event.target.closest('button[data-state]'); if (action) saveFindingState(action.closest('.tempel-site-audit-finding'), action.dataset.state); });
        wp.apiFetch({ path: tempelSiteAudit.latestPath, method: 'GET', headers: { 'X-WP-Nonce': tempelSiteAudit.nonce } }).then(function (stored) { if (stored && stored.result) render(stored.result); });
        button.addEventListener('click', function () {
            if (timer) window.clearTimeout(timer);
            button.disabled = true; byId('tempel-site-audit-result').hidden = true;
            setText('tempel-site-audit-message', 'De begrensde scan is gestart. Er worden geen AI-tokens gebruikt.');
            setProgress({ phase: 'Scan voorbereiden', progress: 5 });
            wp.apiFetch({ path: tempelSiteAudit.startPath, method: 'POST', headers: { 'X-WP-Nonce': tempelSiteAudit.nonce } }).then(function (response) {
                if (!response || !response.job_id) throw new Error('De sitescan kon niet worden gestart.');
                poll(response.job_id, button);
            }).catch(function (error) { button.disabled = false; byId('tempel-site-audit-progress').hidden = true; setText('tempel-site-audit-message', error && error.message ? error.message : 'De sitescan kon niet worden gestart.'); });
        });
    });
}());
