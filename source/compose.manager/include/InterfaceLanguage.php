<?php
/**
 * Interface translation assets.
 *
 * The plugin ships its own catalogs (javascript/i18n/<locale>.js), keyed by the
 * English source text. This keeps the interface translated even before a
 * language pack contains the strings; an installed language pack still wins
 * for strings the plugin marks with Unraid's _() / _( )_ helpers.
 *
 * The selected Unraid locale is handed to the browser so the script does not
 * have to guess when the browser language differs from the Unraid language.
 */
if (!function_exists('compose_manager_i18n_scripts')) {
    function compose_manager_i18n_scripts(): string
    {
        $locale = '';
        if (isset($GLOBALS['locale']) && is_string($GLOBALS['locale'])) {
            $locale = $GLOBALS['locale'];
        } elseif (isset($_SESSION['locale']) && is_string($_SESSION['locale'])) {
            $locale = $_SESSION['locale'];
        }

        $base = '/plugins/compose.manager/javascript/';
        $core = $base . 'i18n.js';
        $catalog = $base . 'i18n/zh-CN.js';
        if (function_exists('autov')) {
            $core = autov($core);
            $catalog = autov($catalog);
        }

        return '<script>window.ComposeI18nLocale = '
            . json_encode($locale, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)
            . ';</script>' . "\n"
            . '<script src="' . $core . '"></script>' . "\n"
            . '<script src="' . $catalog . '"></script>' . "\n";
    }
}
