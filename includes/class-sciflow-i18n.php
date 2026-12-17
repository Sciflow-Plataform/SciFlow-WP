<?php
/**
 * Interface languages (Português, Español, English).
 *
 * When "multilingual" is on, visitors choose the language with a switcher
 * (`?lang=pt|es|en`). The choice is kept in a cookie and, for logged-in
 * users, in the `sciflow_locale` user meta (e-mails follow it). wp-admin keeps
 * the language of the WordPress profile. Without an explicit choice the
 * browser language is used.
 *
 * Strings are translated with regular gettext files in `languages/`
 * (sciflow-wp-es_ES, sciflow-wp-en_US). Portuguese is the source language.
 */

if (!defined('ABSPATH')) {
    exit;
}

class SciFlow_I18n
{
    const COOKIE = 'sciflow_lang';
    // Language picked on the site. Kept apart from WordPress' own `locale`
    // meta, so the switcher never changes the language of wp-admin.
    const META = 'sciflow_locale';
    const QUERY  = 'lang';

    /**
     * Short code => WordPress locale.
     */
    public static function codes()
    {
        return array(
            'pt' => 'pt_BR',
            'es' => 'es_ES',
            'en' => 'en_US',
        );
    }

    /**
     * Locale => native name (never translated).
     */
    public static function locales()
    {
        return array(
            'pt_BR' => 'Português',
            'es_ES' => 'Español',
            'en_US' => 'English',
        );
    }

    /**
     * Whether the multilingual interface is on.
     */
    public static function enabled()
    {
        return class_exists('SciFlow_Settings') && '1' === (string) SciFlow_Settings::get('multilingual', '0');
    }

    /**
     * Register hooks (called when the plugin file loads).
     */
    public static function init()
    {
        if (!self::enabled()) {
            return;
        }
        add_filter('determine_locale', array(__CLASS__, 'filter_determine_locale'), 20);
        add_action('init', array(__CLASS__, 'disable_page_cache'), 0);
        add_action('init', array(__CLASS__, 'handle_switch'), 1);
        add_action('template_redirect', array(__CLASS__, 'no_browser_cache'), 0);
        add_action('wp_login', array(__CLASS__, 'on_login'), 10, 2);
        add_action('change_locale', array(__CLASS__, 'reload_textdomain'));
        add_filter('pre_option_date_format', array(__CLASS__, 'filter_date_format'));
    }

    /**
     * Date format of the interface language ("28 de fevereiro de 2027" /
     * "February 28, 2027"). wp-admin keeps the site setting.
     *
     * @param mixed $pre
     * @return mixed
     */
    public static function filter_date_format($pre)
    {
        if ((is_admin() && !wp_doing_ajax()) || !function_exists('determine_locale')) {
            return $pre;
        }
        $formats = array(
            'pt_BR' => 'j \\d\\e F \\d\\e Y',
            'es_ES' => 'j \\d\\e F \\d\\e Y',
            'en_US' => 'F j, Y',
        );
        $locale = determine_locale();
        return isset($formats[$locale]) ? $formats[$locale] : $pre;
    }

    /**
     * Normalise a code or locale to a supported locale ('' when unknown).
     */
    public static function normalize($value)
    {
        $value = (string) $value;
        $codes = self::codes();
        if (isset($codes[strtolower($value)])) {
            return $codes[strtolower($value)];
        }
        if (isset(self::locales()[$value])) {
            return $value;
        }
        $prefix = strtolower(substr($value, 0, 2));
        return isset($codes[$prefix]) ? $codes[$prefix] : '';
    }

    /**
     * Language saved for a user: the one picked on the site, then the
     * WordPress profile language ('' when none).
     */
    public static function saved_locale($user_id)
    {
        $locale = self::normalize(get_user_meta((int) $user_id, self::META, true));
        if (!$locale) {
            $locale = self::normalize(get_user_meta((int) $user_id, 'locale', true));
        }
        return $locale;
    }

    /**
     * Default locale when the visitor made no choice and the browser gives no hint.
     */
    public static function default_locale()
    {
        $configured = self::normalize(SciFlow_Settings::get('default_language', ''));
        if ($configured) {
            return $configured;
        }
        $site = self::normalize(get_option('WPLANG', ''));
        return $site ? $site : 'en_US';
    }

    /**
     * Locale picked from the browser's Accept-Language header.
     */
    public static function browser_locale()
    {
        if (empty($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            return '';
        }
        $header = strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE'])));
        $candidates = array();
        foreach (explode(',', $header) as $i => $part) {
            $bits = explode(';q=', trim($part));
            $q = isset($bits[1]) ? (float) $bits[1] : 1.0;
            $candidates[] = array('lang' => substr(trim($bits[0]), 0, 2), 'q' => $q, 'i' => $i);
        }
        usort($candidates, function ($a, $b) {
            return $b['q'] === $a['q'] ? $a['i'] - $b['i'] : ($b['q'] > $a['q'] ? 1 : -1);
        });
        foreach ($candidates as $c) {
            $locale = self::normalize($c['lang']);
            if ($locale) {
                return $locale;
            }
        }
        return '';
    }

    /**
     * Locale chosen for the current request (front end and AJAX).
     */
    public static function requested_locale()
    {
        if (isset($_GET[self::QUERY])) {
            $locale = self::normalize(sanitize_key(wp_unslash($_GET[self::QUERY])));
            if ($locale) {
                return $locale;
            }
        }
        if (!empty($_COOKIE[self::COOKIE])) {
            $locale = self::normalize(sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])));
            if ($locale) {
                return $locale;
            }
        }
        if (did_action('plugins_loaded') && function_exists('wp_get_current_user') && function_exists('is_user_logged_in') && is_user_logged_in()) {
            $locale = self::saved_locale(get_current_user_id());
            if ($locale) {
                return $locale;
            }
        }
        $browser = self::browser_locale();
        return $browser ? $browser : self::default_locale();
    }

    /**
     * determine_locale filter. wp-admin keeps WordPress' own per-user logic.
     */
    public static function filter_determine_locale($locale)
    {
        if (is_admin() && !wp_doing_ajax()) {
            return $locale;
        }
        if (defined('WP_CLI') && WP_CLI) {
            return $locale;
        }
        // Respect switch_to_locale() (e-mails composed in the recipient's language).
        if (!empty($GLOBALS['wp_locale_switcher']) && $GLOBALS['wp_locale_switcher'] instanceof WP_Locale_Switcher && $GLOBALS['wp_locale_switcher']->is_switched()) {
            return $locale;
        }
        $requested = self::requested_locale();
        return $requested ? $requested : $locale;
    }

    /**
     * The same URL is served in three languages (cookie, profile or browser),
     * so a page cache would hand every visitor whichever language it stored
     * first, along with stale form nonces. Page caches (WP Super Cache,
     * W3 Total Cache, WP Rocket, LiteSpeed...) honour DONOTCACHEPAGE.
     */
    public static function disable_page_cache()
    {
        if (is_admin() || wp_doing_ajax() || (defined('WP_CLI') && WP_CLI)) {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
    }

    /**
     * Keep browsers from reusing a page rendered in another language.
     */
    public static function no_browser_cache()
    {
        if (!headers_sent()) {
            nocache_headers();
        }
    }

    /**
     * Persist a `?lang=` choice and redirect to the clean URL.
     */
    public static function handle_switch()
    {
        if (!isset($_GET[self::QUERY])) {
            return;
        }
        $locale = self::normalize(sanitize_key(wp_unslash($_GET[self::QUERY])));
        if (!$locale) {
            return;
        }
        self::remember($locale);

        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        if ('GET' === strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') && !headers_sent()) {
            // A cached redirect would skip the cookie on the next click.
            nocache_headers();
            wp_safe_redirect(remove_query_arg(self::QUERY));
            exit;
        }
    }

    /**
     * Save the choice in the cookie and in the user profile.
     */
    public static function remember($locale, $user_id = 0)
    {
        $locale = self::normalize($locale);
        if (!$locale) {
            return;
        }
        if (!headers_sent()) {
            setcookie(self::COOKIE, $locale, time() + YEAR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false);
        }
        $_COOKIE[self::COOKIE] = $locale;

        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        if ($user_id) {
            update_user_meta($user_id, self::META, $locale);
        }
    }

    /**
     * On login, keep the language picked while logged out.
     *
     * @param string  $login
     * @param WP_User $user
     */
    public static function on_login($login, $user)
    {
        if (!$user instanceof WP_User) {
            return;
        }
        // A language saved in the profile wins (shared computers keep each
        // person's choice); the browser cookie follows it.
        $saved = self::saved_locale($user->ID);
        if ($saved) {
            if (!headers_sent()) {
                setcookie(self::COOKIE, $saved, time() + YEAR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false);
            }
            $_COOKIE[self::COOKIE] = $saved;
            return;
        }
        // First login without a saved language: keep the one picked while logged out.
        if (!empty($_COOKIE[self::COOKIE])) {
            $locale = self::normalize(sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])));
            if ($locale) {
                update_user_meta($user->ID, self::META, $locale);
            }
        }
    }

    /**
     * Reload the plugin strings after switch_to_locale().
     */
    public static function reload_textdomain()
    {
        unload_textdomain('sciflow-wp', true);
        load_plugin_textdomain('sciflow-wp', false, dirname(SCIFLOW_BASENAME) . '/languages');
    }

    /**
     * Current interface language as an abstract-language code (pt/es/en).
     */
    public static function current_lang()
    {
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        $prefix = strtolower(substr((string) $locale, 0, 2));
        return in_array($prefix, array('pt', 'es', 'en'), true) ? $prefix : 'pt';
    }

    /**
     * Items for a language switcher.
     *
     * @return array<int, array{code:string, locale:string, label:string, url:string, active:bool}>
     */
    public static function switcher_items()
    {
        $current = function_exists('determine_locale') ? determine_locale() : get_locale();
        $names = self::locales();
        $items = array();
        foreach (self::codes() as $code => $locale) {
            $items[] = array(
                'code'   => $code,
                'locale' => $locale,
                'label'  => $names[$locale],
                'url'    => add_query_arg(self::QUERY, $code),
                'active' => $locale === $current,
            );
        }
        return $items;
    }

    // ─── E-mails ───

    /**
     * Preferred locale of a user (profile → default).
     */
    public static function user_locale($user_id)
    {
        $locale = self::saved_locale($user_id);
        return $locale ? $locale : self::default_locale();
    }

    /**
     * Preferred locale of an e-mail address (registered user → default).
     */
    public static function email_locale($email)
    {
        $user = get_user_by('email', $email);
        return $user ? self::user_locale($user->ID) : self::default_locale();
    }

    /**
     * Switch to a locale for composing an e-mail. Returns whether a restore is needed.
     */
    public static function switch_to($locale)
    {
        if (!self::enabled() || !$locale || !function_exists('switch_to_locale')) {
            return false;
        }
        return (bool) switch_to_locale($locale);
    }

    /**
     * Undo switch_to().
     */
    public static function restore($switched)
    {
        if ($switched && function_exists('restore_previous_locale')) {
            restore_previous_locale();
        }
    }

    /**
     * Group e-mail addresses by preferred locale.
     *
     * @param string|string[] $emails
     * @return array<string, string[]>
     */
    public static function group_by_locale($emails)
    {
        $emails = array_values(array_unique(array_filter((array) $emails)));
        if (!self::enabled()) {
            return $emails ? array('' => $emails) : array();
        }
        $groups = array();
        foreach ($emails as $email) {
            $groups[self::email_locale($email)][] = $email;
        }
        return $groups;
    }
}
