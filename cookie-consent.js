(function () {
    'use strict';

    var COOKIE_NAME = 'cookie_consent';
    var COOKIE_DAYS = 365;

    function getCookie(name) {
        var match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]+)'));
        return match ? decodeURIComponent(match[1]) : null;
    }

    function setCookie(name, value, days) {
        var expires = new Date(Date.now() + days * 864e5).toUTCString();
        document.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + expires + '; path=/; SameSite=Lax';
    }

    function gtagUpdate(analytics, marketing) {
        if (typeof window.gtag !== 'function') return;
        window.gtag('consent', 'update', {
            'analytics_storage': analytics ? 'granted' : 'denied',
            'ad_storage': marketing ? 'granted' : 'denied',
            'ad_user_data': marketing ? 'granted' : 'denied',
            'ad_personalization': marketing ? 'granted' : 'denied'
        });
    }

    var BANNER_HTML = '' +
        '<div class="cookie-banner" id="cookieBanner">' +
            '<div class="cookie-content">' +
                '<div class="cookie-text">' +
                    '<h4>🍪 Cookie Preferences</h4>' +
                    '<p>We use cookies to enhance your browsing experience, analyse traffic, and show personalised content. You can choose to accept all cookies or manage your preferences.</p>' +
                '</div>' +
                '<div class="cookie-actions">' +
                    '<button type="button" class="btn btn-secondary cookie-btn-settings" id="cookieSettings">Cookie Settings</button>' +
                    '<button type="button" class="btn btn-primary cookie-btn-accept" id="cookieAcceptAll">Accept All</button>' +
                '</div>' +
            '</div>' +
        '</div>';

    var MODAL_HTML = '' +
        '<div class="cookie-modal" id="cookieModal" role="dialog" aria-modal="true" aria-labelledby="cookieModalTitle">' +
            '<div class="cookie-modal-content">' +
                '<div class="cookie-modal-header">' +
                    '<h3 id="cookieModalTitle">Cookie Preferences</h3>' +
                    '<button type="button" class="cookie-modal-close" id="cookieModalClose" aria-label="Close">&times;</button>' +
                '</div>' +
                '<div class="cookie-modal-body">' +
                    '<div class="cookie-category">' +
                        '<div class="cookie-category-header">' +
                            '<div class="cookie-category-info">' +
                                '<h4>Essential Cookies</h4>' +
                                '<p>Required for the website to function properly. Cannot be disabled.</p>' +
                            '</div>' +
                            '<label class="cookie-toggle disabled"><input type="checkbox" checked disabled><span class="cookie-toggle-slider"></span></label>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cookie-category">' +
                        '<div class="cookie-category-header">' +
                            '<div class="cookie-category-info">' +
                                '<h4>Analytics Cookies</h4>' +
                                '<p>Help us understand how visitors interact with our website.</p>' +
                            '</div>' +
                            '<label class="cookie-toggle"><input type="checkbox" id="analyticsConsent"><span class="cookie-toggle-slider"></span></label>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cookie-category">' +
                        '<div class="cookie-category-header">' +
                            '<div class="cookie-category-info">' +
                                '<h4>Marketing Cookies</h4>' +
                                '<p>Used to deliver relevant advertisements and track campaign performance.</p>' +
                            '</div>' +
                            '<label class="cookie-toggle"><input type="checkbox" id="marketingConsent"><span class="cookie-toggle-slider"></span></label>' +
                        '</div>' +
                    '</div>' +
                '</div>' +
                '<div class="cookie-modal-footer">' +
                    '<button type="button" class="btn btn-secondary" id="cookieRejectAll">Reject All</button>' +
                    '<button type="button" class="btn btn-primary" id="cookieSavePreferences">Save Preferences</button>' +
                '</div>' +
            '</div>' +
        '</div>';

    function init() {
        if (document.getElementById('cookieBanner')) return;

        var wrap = document.createElement('div');
        wrap.innerHTML = BANNER_HTML + MODAL_HTML;
        while (wrap.firstChild) document.body.appendChild(wrap.firstChild);

        var banner = document.getElementById('cookieBanner');
        var modal = document.getElementById('cookieModal');
        var settingsBtn = document.getElementById('cookieSettings');
        var acceptAllBtn = document.getElementById('cookieAcceptAll');
        var rejectAllBtn = document.getElementById('cookieRejectAll');
        var saveBtn = document.getElementById('cookieSavePreferences');
        var closeBtn = document.getElementById('cookieModalClose');
        var analyticsInput = document.getElementById('analyticsConsent');
        var marketingInput = document.getElementById('marketingConsent');

        function hide() {
            banner.classList.remove('show');
            modal.classList.remove('show');
        }

        function openModal() {
            var stored = getCookie(COOKIE_NAME);
            if (stored) {
                try {
                    var c = JSON.parse(stored);
                    analyticsInput.checked = !!c.analytics;
                    marketingInput.checked = !!c.marketing;
                } catch (e) {}
            }
            banner.classList.remove('show');
            modal.classList.add('show');
        }

        function save(analytics, marketing) {
            setCookie(COOKIE_NAME, JSON.stringify({ analytics: analytics, marketing: marketing }), COOKIE_DAYS);
            gtagUpdate(analytics, marketing);
            hide();
        }

     var existingConsent = getCookie(COOKIE_NAME);
        if (!existingConsent) {
            setTimeout(function () { banner.classList.add('show'); }, 1000);
        } else {
            try {
                var saved = JSON.parse(existingConsent);
                gtagUpdate(!!saved.analytics, !!saved.marketing);
            } catch (e) {
                // Uszkodzony cookie — pokaż banner ponownie
                setTimeout(function () { banner.classList.add('show'); }, 1000);
            }
        }

        settingsBtn.addEventListener('click', openModal);
        closeBtn.addEventListener('click', function () { modal.classList.remove('show'); });
        modal.addEventListener('click', function (e) { if (e.target === modal) modal.classList.remove('show'); });
        acceptAllBtn.addEventListener('click', function () { save(true, true); });
        rejectAllBtn.addEventListener('click', function () { save(false, false); });
        saveBtn.addEventListener('click', function () { save(analyticsInput.checked, marketingInput.checked); });

        window.openCookieSettings = openModal;

        document.querySelectorAll('[data-cookie-settings]').forEach(function (el) {
            el.addEventListener('click', function (e) {
                e.preventDefault();
                openModal();
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
