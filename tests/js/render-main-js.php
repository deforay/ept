<?php

// Prints public/js/main.js.php as plain JavaScript for browser tests.
// The file normally runs inside a Zend view with a session. Here jsTranslate
// returns its text unchanged and the session namespaces are empty.

if (!class_exists('Zend_Session_Namespace')) {
    class Zend_Session_Namespace
    {
        public function __construct(public string $name = '') {}

        public function __get(string $key): mixed
        {
            return null;
        }

        public function __isset(string $key): bool
        {
            return false;
        }
    }
}

final class MainJsTestView
{
    public function jsTranslate(string $text): string
    {
        return addslashes($text);
    }

    public function render(string $file): string
    {
        ob_start();
        include $file;
        return (string) ob_get_clean();
    }
}

$out = (new MainJsTestView())->render(dirname(__DIR__, 2) . '/public/js/main.js.php');
echo preg_replace('#</?script[^>]*>#i', '', $out);
