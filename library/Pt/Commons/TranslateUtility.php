<?php

/**
 * Translation utility for use in scheduled jobs and other non-view contexts.
 */
final class Pt_Commons_TranslateUtility
{
    /**
     * Translate a string using Zend_Translate from the registry.
     *
     * @param string|null $text The text to translate
     * @return string The translated text, or original text if translation fails
     */
    public static function safeTranslate(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        try {
            $translator = Zend_Registry::get('translate');
            return $translator->_($text);
        } catch (Throwable $e) {
            return $text;
        }
    }

    /**
     * Switches the translator to another locale for the rest of the request, as the
     * next request's bootstrap would. Sign-in uses it, so the alerts it sets are in
     * the user's language and not the one the request started with. As in the
     * bootstrap, an empty locale or en_US means "not set" and gives the instance
     * locale. A locale with no catalogue is ignored.
     */
    public static function useLocale(string $locale): void
    {
        $locale = trim($locale);
        if ($locale === '' || $locale === 'en_US') {
            try {
                $locale = trim((string) Application_Service_Common::getConfig('locale')) ?: 'en_US';
            } catch (Throwable $e) {
                $locale = 'en_US';
            }
        }
        if (!preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale)) {
            return;
        }
        $catalogue = APPLICATION_PATH . DIRECTORY_SEPARATOR . "languages/$locale/$locale.mo";
        if (!is_file($catalogue)) {
            return;
        }
        try {
            if ((string) Zend_Registry::get('Zend_Locale') === $locale) {
                return;
            }
        } catch (Throwable $e) {
        }
        $translate = new Zend_Translate(['adapter' => 'gettext', 'content' => $catalogue, 'locale' => $locale]);
        Zend_Registry::set('Zend_Locale', $locale);
        Zend_Registry::set('translate', $translate);
        $view = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view;
        if ($view !== null) {
            $view->translate = $translate;
        }
    }

    /**
     * Returns the text unchanged. Wrap an English literal in it when the code stores or
     * passes the English and translates it later, so the translation catalogue still
     * picks up the string. bin/refresh-translations.php lists it as a gettext keyword.
     */
    public static function markForTranslation(string $text): string
    {
        return $text;
    }

    /**
     * Translate a string and escape it for use in HTML content/attributes.
     *
     * @param string|null $text The text to translate
     * @return string The translated string safe for HTML
     */
    public static function htmlTranslate(?string $text): string
    {
        return htmlspecialchars(self::safeTranslate($text), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Translate a string and escape it for use in JavaScript.
     *
     * @param string|null $text The text to translate
     * @return string The translated string safe for JavaScript
     */
    public static function jsTranslate(?string $text): string
    {
        $translated = self::safeTranslate($text);
        $encoded = json_encode(
            $translated,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        );
        // Remove surrounding quotes added by json_encode
        return substr($encoded, 1, -1);
    }
}
