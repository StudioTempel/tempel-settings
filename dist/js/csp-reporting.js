(function () {
    'use strict';
    var endpoint = document.currentScript.dataset.endpoint;
    var nativeReportOnly = document.currentScript.dataset.nativeReportOnly === 'yes';
    var sent = 0;
    var directives = ['script-src', 'script-src-elem', 'script-src-attr', 'worker-src', 'child-src', 'default-src'];

    function stripPrivateParts(value) {
        try {
            var url = new URL(value);
            if (url.protocol === 'data:' || url.protocol === 'blob:') return url.protocol.slice(0, -1);
            if (url.protocol === 'https:' || url.protocol === 'http:') return url.origin + url.pathname;
        } catch (error) {
            if (['inline', 'eval', 'wasm-eval'].includes(value)) return value;
        }
        return '';
    }

    document.addEventListener('securitypolicyviolation', function (event) {
        if (nativeReportOnly && event.disposition === 'report') return;
        if (!event.isTrusted || sent >= 8 || !directives.includes(event.effectiveDirective)) return;
        var page = stripPrivateParts(event.documentURI);
        var blocked = stripPrivateParts(event.blockedURI);
        if (!page || !blocked) return;
        sent++;
        fetch(endpoint, {
            method: 'POST',
            credentials: 'omit',
            referrerPolicy: 'no-referrer',
            keepalive: true,
            body: JSON.stringify({
                documentURI: page,
                blockedURI: blocked,
                effectiveDirective: event.effectiveDirective,
                disposition: event.disposition
            })
        }).catch(function () {});
    });
}());
