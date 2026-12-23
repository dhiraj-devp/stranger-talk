(function () {
    var node = document.currentScript;
    window.dataLayer = window.dataLayer || [];
    window.kokoTrack = function (eventName, params) {
        if (!eventName) return;
        if (typeof window.gtag === 'function') {
            window.gtag('event', eventName, params || {});
        } else {
            window.dataLayer.push(Object.assign({ event: eventName }, params || {}));
        }
    };
    if (!node) return;
    var gtm = node.getAttribute('data-gtm');
    var ga = node.getAttribute('data-ga');
    if (gtm) {
        window.dataLayer.push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' });
    } else if (ga) {
        function gtag() { window.dataLayer.push(arguments); }
        window.gtag = gtag;
        gtag('js', new Date());
        gtag('config', ga);
    }
})();
