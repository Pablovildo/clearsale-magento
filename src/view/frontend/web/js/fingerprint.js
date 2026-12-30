(function (window, document) {
    'use strict';

    var config = document.currentScript && document.currentScript.dataset;
    if (!config || !config.appId) {
        return;
    }

    function readCookie(name) {
        var match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
        return match ? decodeURIComponent(match[1]) : '';
    }

    // Con el aviso de cookies de Magento activo, espera la aceptación del cliente.
    if (config.consent) {
        try {
            if (!JSON.parse(readCookie('user_allowed_save_cookie'))[config.consent]) {
                return;
            }
        } catch (e) {
            return;
        }
    }

    function newId() {
        if (window.crypto.randomUUID) {
            return window.crypto.randomUUID();
        }
        // randomUUID no existe en sitios sin HTTPS.
        var b = window.crypto.getRandomValues(new Uint8Array(16));
        b[6] = (b[6] & 0x0f) | 0x40;
        b[8] = (b[8] & 0x3f) | 0x80;
        return Array.prototype.map.call(b, function (n) {
            return ('0' + n.toString(16)).slice(-2);
        }).join('').replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
    }

    // Encola las órdenes hasta que el script de ClearSale termina de cargar.
    function load(objectKey, name, url) {
        window[objectKey] = name;
        window[name] = window[name] || function () {
            (window[name].q = window[name].q || []).push(arguments);
        };
        window[name].l = 1 * new Date();
        var script = document.createElement('script');
        script.async = true;
        script.src = url;
        document.head.appendChild(script);
    }

    // El servidor borra la cookie al terminar la compra: la próxima usa otro identificador.
    var sessionId = readCookie(config.cookie);
    if (!/^[a-f0-9-]{36}$/.test(sessionId)) {
        sessionId = newId();
    }
    document.cookie = config.cookie + '=' + sessionId + '; path=/; SameSite=Lax' +
        (window.location.protocol === 'https:' ? '; Secure' : '');

    load('CsdpObject', 'csdp', 'https://device.clearsale.com.br/p/fp.js');
    window.csdp('app', config.appId);
    window.csdp('sessionid', sessionId);

    load('CsdmObject', 'csdm', 'https://device.clearsale.com.br/m/cs.js');
    window.csdm('app', config.appId);
})(window, document);
