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
        section.hidden = false; list.innerHTML = '';
        setText('tempel-site-audit-score', String(result.score || 0));
        setText('tempel-site-audit-summary', (result.scanned_posts || 0) + ' onderdelen en ' + (result.checked_links || 0) + ' links gecontroleerd · 0 AI-tokens');
        setText('tempel-site-audit-console-note', result.console_note || '');
        (result.findings || []).forEach(function (item) {
            var article = document.createElement('article');
            article.className = 'tempel-site-audit-finding is-' + String(item.priority || 'low');
            var body = document.createElement('div');
            var meta = document.createElement('span'); meta.textContent = String(item.area || '') + ' · ' + String(item.item || '');
            var title = document.createElement('h3'); title.textContent = item.title || '';
            var description = document.createElement('p'); description.textContent = item.description || '';
            body.appendChild(meta); body.appendChild(title); body.appendChild(description);
            if (item.suggestion) { var suggestion = document.createElement('p'); suggestion.className = 'tempel-site-audit-finding__suggestion'; var label = document.createElement('strong'); label.textContent = 'Suggestie: '; suggestion.appendChild(label); suggestion.appendChild(document.createTextNode(item.suggestion)); body.appendChild(suggestion); }
            article.appendChild(body);
            if (item.url) { var link = document.createElement('a'); link.href = item.url; link.textContent = 'Bekijken →'; article.appendChild(link); }
            list.appendChild(article);
        });
        if (!(result.findings || []).length) { var empty = document.createElement('p'); empty.textContent = 'Geen directe aandachtspunten gevonden.'; list.appendChild(empty); }
        byId('tempel-site-audit-progress').hidden = true;
        section.scrollIntoView({ behavior: 'smooth', block: 'start' });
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
