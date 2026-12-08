(function () {
    'use strict';

    var workflows = {
        'tempel-dna-progress': ['Website-inhoud', 'ACF-velden', 'Categorieën en tags', 'Doelgroep', 'Klantvragen', 'Kernwaarden', 'Positionering', 'Schrijfstijl'],
        'tempel-site-audit-progress': ['Gepubliceerde pagina’s', 'SEO-titels', 'Metabeschrijvingen', 'Afbeeldingen', 'Interne links', 'HTTP-status', 'Snelheidssignalen', 'WordPress-status'],
        'tempel-blog-progress': ['Onderwerp', 'Zoekintentie', 'Doelgroep', 'Bedrijfs-DNA', 'Schrijfstijl', 'Voorbeeldteksten', 'Paginaopbouw', 'SEO-gegevens']
    };

    var panels = {};

    document.addEventListener('DOMContentLoaded', function () {
        Object.keys(workflows).forEach(function (id) {
            var progress = document.getElementById(id);
            if (!progress) return;

            var bar = progress.querySelector('progress');
            var track = document.createElement('span');
            track.className = 'tempel-analysis-track';
            track.setAttribute('aria-hidden', 'true');
            if (bar) {
                bar.classList.add('screen-reader-text');
                bar.after(track);
            }

            var list = document.createElement('ol');
            list.className = 'tempel-dna-activity tempel-analysis-activity';
            if (id === 'tempel-blog-progress') list.setAttribute('aria-hidden', 'true');
            else list.setAttribute('aria-label', 'Analysestappen');
            progress.append(list);
            panels[id] = list;
        });
    });

    window.tempelUpdateActivity = function (id, job) {
        var list = panels[id];
        if (!list) return;
        var failed = job.status === 'failed';
        var complete = job.status === 'complete';
        var progress = list.parentElement;
        var bar = progress.querySelector('progress');
        if (bar) {
            if (complete) bar.value = 100;
            else bar.removeAttribute('value');
        }
        var percentage = progress.querySelector('[id$="-percent"], .tempel-ui-progress__percent');
        if (percentage) percentage.hidden = true;
        if (complete || failed) {
            window.clearInterval(list.rotation);
            list.rotation = null;
            list.replaceChildren();
            return;
        }
        if (list.rotation) return;

        var index = 0;
        var isChat = id === 'tempel-blog-progress';
        var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        function showTopic() {
            var topics = workflows[id];
            var item = document.createElement('li');
            item.className = 'tempel-analysis-reel';
            item.textContent = (isChat ? 'Tempel Studio Engine bezig · ' : 'In deze analyse · ') + topics[index];
            list.replaceChildren(item);
            index = (index + 1) % topics.length;
        }

        showTopic();
        list.rotation = window.setInterval(function () {
            if (progress.hidden || !progress.isConnected) {
                window.clearInterval(list.rotation);
                list.rotation = null;
                return;
            }
            showTopic();
        }, isChat && !reducedMotion ? 1000 : 2200);
    };
}());
