<?php

declare(strict_types=1);

// Reads a custom test export with Pt_Commons_CustomTestImport and renders the
// import details form from it, as CustomTestController::importDetailsAction()
// does. Run by tests/custom-test-import.php in its own PHP process, so the
// memory limit it is given applies to the read and the form together.
//
// Prints "refused: <error>" or "rendered <bytes>". Any warning or error ends
// the run with its message.
//
// Run: php tests/lib/render-import-details.php <export.json>

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../library/Pt/Commons/CustomTestImport.php';

set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $level, $file, $line);
});

/** Stands in for the Zend view: the helpers the form calls, and nothing else. */
final class ImportDetailsView
{
    public array $result = [];
    public object $translate;

    public function __construct()
    {
        $this->translate = new class () {
            public function _(string $text): string
            {
                return $text;
            }
        };
    }

    /** As Zend_View::escape(), which casts to string first. */
    public function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /** translate, jsTranslate, assetUrl, url and the rest: their text, or nothing. */
    public function __call(string $name, array $arguments): string
    {
        return is_string($arguments[0] ?? null) ? $arguments[0] : '';
    }

    public function render(string $template): string
    {
        ob_start();
        try {
            include $template;
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }
}

$payload = Pt_Commons_CustomTestImport::read((string) ($argv[1] ?? ''), $error);
if ($payload === null) {
    echo "refused: $error\n";
    exit(0);
}

$view = new ImportDetailsView();
$view->result = Pt_Commons_CustomTestImport::formData($payload);
$html = $view->render(__DIR__ . '/../../application/modules/admin/views/scripts/custom-test/import-details.phtml');
echo 'rendered ' . strlen($html) . "\n";
