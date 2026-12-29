/*
 * Compose Manager interface translation.
 *
 * The plugin has no translation hooks in its PHP/JavaScript sources, so this
 * layer translates the rendered interface in the browser. Each locale registers
 * a catalog keyed by the English source text, exactly like Unraid's own
 * languages/<locale>/*.txt files. Text that has no catalog entry stays English.
 *
 * The locale comes from (in order): the composeLocale URL parameter, the
 * composeManager.locale localStorage value, the page's Unraid locale (exposed as
 * window.ComposeI18nLocale by the pages), and finally the browser language.
 * An empty Unraid locale is English, so a Chinese browser still gets Chinese.
 *
 * Use window.ComposeI18n.setLocale('zh-CN'|'en') to change it; the page reloads
 * because already rendered text is only translated in the browser.
 */
(function (global) {
    'use strict';

    if (global.ComposeI18n && global.ComposeI18n.__composeManagerI18n) return;

    var STORAGE_KEY = 'composeManager.locale';
    var ATTRIBUTES = ['placeholder', 'title', 'aria-label', 'alt', 'data-tooltip'];
    var BUTTON_VALUE_TYPES = { button: true, submit: true, reset: true };
    var SKIP_SELECTOR = [
        '[translate="no"]', '.no-translate', '[data-i18n-skip]',
        'script', 'style', 'noscript', 'code', 'pre', 'kbd', 'samp', 'textarea',
        /* Unraid's own header/menu/title; those follow the language pack. */
        '#header', '#menu', '#title', '#statusbar', '#footer',
        'svg', 'math', 'iframe', 'canvas', '.ace_editor',
        /* Values owned by the user/docker, never interface text. */
        '.appname', '.compose-log-container', '#compose-log-container', '#terminal-output',
        '.ct-col-source', '.ct-col-tag', '.ct-col-net', '.ct-col-ip', '.ct-col-cport-cell',
        '.col-description .docker_readmore',
        '.compose-dash-name', '.compose-dash-ct-name', '.compose-dash-ct-image'
    ].join(', ');

    var locales = Object.create(null);
    var current = null;
    var observer = null;
    var active = false;

    function normalize(text) {
        return String(text == null ? '' : text).replace(/\s+/g, ' ').trim();
    }

    function canonical(code) {
        return normalize(code).replace(/_/g, '-').toLowerCase();
    }

    function readUrlLocale() {
        try {
            var params = new URLSearchParams(global.location ? global.location.search : '');
            return params.get('composeLocale') || '';
        } catch (error) {
            var match = /[?&]composeLocale=([^&]+)/.exec(global.location ? global.location.search : '');
            return match ? decodeURIComponent(match[1]) : '';
        }
    }

    function readStoredLocale() {
        try {
            return global.localStorage ? (global.localStorage.getItem(STORAGE_KEY) || '') : '';
        } catch (error) {
            return '';
        }
    }

    function resolveLocale(tag) {
        var wanted = canonical(tag);
        if (!wanted) return null;
        if (locales[wanted]) return wanted;
        if (wanted.charAt(0) !== 'z') return null;
        if (wanted.indexOf('zh') !== 0) return null;
        /* zh, zh-CN, zh-Hans, zh-SG all read Simplified; Traditional is left alone. */
        if (/^zh-(tw|hk|hant|mo)\b/.test(wanted)) return null;
        return locales['zh-cn'] ? 'zh-cn' : null;
    }

    function detectLocale() {
        var candidates = [readUrlLocale(), readStoredLocale()];
        var i;
        for (i = 0; i < candidates.length; i++) {
            if (candidates[i]) return resolveLocale(candidates[i]);
        }

        var serverLocale = normalize(global.ComposeI18nLocale);
        if (serverLocale) {
            /* Unraid stores English as an empty value; an explicit en_US is English. */
            if (/^en([-_]|$)/i.test(serverLocale)) return null;
            return resolveLocale(serverLocale);
        }

        var browser = (global.navigator && (global.navigator.languages || [])) || [];
        if (global.navigator && global.navigator.language) browser = browser.concat([global.navigator.language]);
        for (i = 0; i < browser.length; i++) {
            var resolved = resolveLocale(browser[i]);
            if (resolved) return resolved;
        }
        return null;
    }

    function translateText(text) {
        if (!current) return null;
        var key = normalize(text);
        if (!key) return null;
        if (Object.prototype.hasOwnProperty.call(current.strings, key)) {
            return current.strings[key];
        }
        var patterns = current.patterns;
        for (var i = 0; i < patterns.length; i++) {
            if (patterns[i][0].test(key)) {
                return key.replace(patterns[i][0], patterns[i][1]);
            }
        }
        /* Some labels keep their colon outside the translatable phrase, as in
         * _(Compose Project Directory)_: -- translate the phrase and keep the colon. */
        var label = /^([\s\S]*?)(\s*[:：]+)$/.exec(key);
        if (label && label[1]) {
            var core = translateText(label[1]);
            if (core !== null) return core + '：';
        }
        return null;
    }

    function isSkipped(element) {
        return !!(element && element.closest && element.closest(SKIP_SELECTOR));
    }

    function translateTextNode(node) {
        var value = node.nodeValue;
        if (!value || !/\S/.test(value)) return;
        var parent = node.parentElement || node.parentNode;
        if (parent && parent.nodeType === 1 && isSkipped(parent)) return;

        var translated = translateText(value);
        if (translated === null || translated === value) return;

        var match = /^(\s*)([\s\S]*?)(\s*)$/.exec(value);
        node.nodeValue = match[1] + translated + match[3];
    }

    function translateAttribute(element, name) {
        if (name === 'value') {
            if (element.tagName !== 'INPUT' || !BUTTON_VALUE_TYPES[String(element.type).toLowerCase()]) return;
        }
        if (isSkipped(element)) return;
        var value = element.getAttribute(name);
        if (!value || !/\S/.test(value)) return;
        var translated = translateText(value);
        if (translated === null || translated === value) return;
        element.setAttribute(name, translated);
    }

    function translateElement(element) {
        var i;
        for (i = 0; i < ATTRIBUTES.length; i++) translateAttribute(element, ATTRIBUTES[i]);
        translateAttribute(element, 'value');
    }

    function translateTree(root) {
        if (!root) return;
        var stack = [root];
        while (stack.length) {
            var node = stack.pop();
            if (node.nodeType === 3) {
                translateTextNode(node);
                continue;
            }
            if (node.nodeType !== 1 && node.nodeType !== 11) continue;
            if (node.nodeType === 1) {
                if (isSkipped(node)) continue;
                translateElement(node);
            }
            for (var child = node.lastChild; child; child = child.previousSibling) stack.push(child);
        }
    }

    function startObserver() {
        if (observer || typeof MutationObserver === 'undefined' || !document.documentElement) return;
        observer = new MutationObserver(function (mutations) {
            var roots = [];
            for (var i = 0; i < mutations.length; i++) {
                var mutation = mutations[i];
                if (mutation.type === 'childList') {
                    for (var j = 0; j < mutation.addedNodes.length; j++) roots.push(mutation.addedNodes[j]);
                } else if (mutation.type === 'characterData') {
                    roots.push(mutation.target);
                } else if (mutation.type === 'attributes') {
                    translateAttribute(mutation.target, mutation.attributeName);
                }
            }
            if (!roots.length) return;
            /* Our own writes would otherwise schedule another pass. */
            observer.disconnect();
            for (var k = 0; k < roots.length; k++) translateTree(roots[k]);
            observer.observe(document.documentElement, {
                childList: true,
                subtree: true,
                characterData: true,
                attributes: true,
                attributeFilter: ATTRIBUTES.concat(['value'])
            });
        });
        observer.observe(document.documentElement, {
            childList: true,
            subtree: true,
            characterData: true,
            attributes: true,
            attributeFilter: ATTRIBUTES.concat(['value'])
        });
    }

    function activate() {
        if (active) return;
        current = locales[detectLocale()];
        if (!current) return;
        active = true;
        translateTree(document.body || document.documentElement);
        startObserver();
    }

    function registerLocale(code, definition) {
        var key = canonical(code);
        if (!key || !definition) return;
        var strings = {};
        var source = definition.strings || {};
        for (var english in source) {
            if (Object.prototype.hasOwnProperty.call(source, english)) {
                strings[normalize(english)] = source[english];
            }
        }
        var patterns = [];
        var rawPatterns = definition.patterns || [];
        for (var i = 0; i < rawPatterns.length; i++) {
            if (rawPatterns[i] && rawPatterns[i][0]) {
                patterns.push([rawPatterns[i][0] instanceof RegExp ? rawPatterns[i][0] : new RegExp(rawPatterns[i][0]), rawPatterns[i][1]]);
            }
        }
        locales[key] = {
            code: key,
            name: definition.name || key,
            strings: strings,
            patterns: patterns
        };
        if (!active) activate();
    }

    function setLocale(code) {
        try {
            if (!code || /^en/i.test(code)) {
                if (global.localStorage) global.localStorage.removeItem(STORAGE_KEY);
            } else if (global.localStorage) {
                global.localStorage.setItem(STORAGE_KEY, canonical(code));
            }
        } catch (error) { /* storage can be disabled; the reload just keeps the current locale */ }
        if (global.location) global.location.reload();
    }

    function ready() {
        if (active) return;
        activate();
        if (!active) {
            /* The catalog may be loaded after this script; registerLocale retries. */
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function () { activate(); });
            }
        }
    }

    global.ComposeI18n = {
        __composeManagerI18n: true,
        registerLocale: registerLocale,
        setLocale: setLocale,
        getLocale: function () { return current ? current.code : null; },
        availableLocales: function () { return Object.keys(locales); },
        translate: function (text) { return translateText(text) || text; },
        apply: function (root) { translateTree(root || document.body || document.documentElement); },
        localeFromServer: detectLocale
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready);
    } else {
        ready();
    }
})(window);
