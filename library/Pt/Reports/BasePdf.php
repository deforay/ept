<?php

/**
 * Base class for every ePT PDF that renders HTML.
 *
 * Report HTML carries text that participants typed, such as lab names and
 * comments, and TCPDF 6 receives no security fixes. cleanHtml() checks the
 * HTML string before writeHTML() and writeHTMLCell() hand it to the library,
 * so the same check works on TCPDF 6, on TCPDF 7 and on tc-lib-pdf, which all
 * take that string.
 *
 * Each tag is split out the way both libraries split it (<[^>]+>), checked,
 * and written back with double-quoted attribute values, so the library sees
 * only the attributes that passed:
 *  - an image must be raster data, or a raster file inside public/, uploads,
 *    temporary files or downloads/. An approved file becomes its real path, so
 *    the library loads exactly the file that was checked.
 *  - a link may only be #..., mailto: or http(s)://, since admin-written
 *    report text such as contact blocks carries mailto and web links
 *  - a form field may only be a checkbox or a radio button, since response
 *    copies show the ticked boxes
 *  - forms, text boxes, selects and <tcpdf> tags render as plain text
 *  - <link>, inline <svg> and comments are removed, and so are on* attributes
 *    and any other attribute that names a file or URL
 *  - CSS may not use url(), @import or an image list bullet (img|...)
 * Anything else is dropped and logged. This stops injected HTML from fetching
 * URLs, embedding server files, adding scripts or script links, or stopping a
 * report batch (TCPDF 6 throws on a <form> without an action).
 *
 * Image(), ImageSVG() and ImageEps() load only image data ('@...') or a local
 * file that exists. TCPDF 6 fetches a URL, or a "*" external stream, and
 * follows redirects while it does (GHSA-w76r-cf73-c2vx). This also covers the
 * images an SVG references, because TCPDF loads them through Image().
 *
 * vlsm's App\Helpers\BasePdf is the same check, so fixes belong in both.
 */
class Pt_Reports_BasePdf extends TCPDF
{
    private const INERT_TAGS = ['form', 'textarea', 'select', 'tcpdf'];
    private const REMOVED_TAGS = ['link', 'svg', 'script', 'style', 'meta', 'base', 'object', 'embed', 'iframe', 'image', 'use'];
    private const ALLOWED_INPUT_TYPES = ['checkbox', 'radio'];
    private const URL_ATTRIBUTES = ['src', 'href', 'background', 'action', 'formaction', 'data', 'srcset', 'poster', 'lowsrc', 'dynsrc'];
    private const TAG_PATTERN = '/<[^>]+>/';
    private const ATTRIBUTE_PATTERN = '/([a-zA-Z_:][a-zA-Z0-9_:\-\.]*)\s*(?:=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'`=<>]+)))?/';

    #[Override]
    public function Image($file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = [])
    {
        return self::isLocalImage($file, 'image') ? parent::Image(...func_get_args()) : false;
    }

    #[Override]
    public function ImageSVG($file, $x = null, $y = null, $w = 0, $h = 0, $link = '', $align = '', $palign = '', $border = 0, $fitonpage = false)
    {
        return self::isLocalImage($file, 'svg image') ? parent::ImageSVG(...func_get_args()) : false;
    }

    #[Override]
    public function ImageEps($file, $x = null, $y = null, $w = 0, $h = 0, $link = '', $useBoundingBox = true, $align = '', $palign = '', $border = 0, $fitonpage = false, $fixoutvals = false)
    {
        return self::isLocalImage($file, 'eps image') ? parent::ImageEps(...func_get_args()) : false;
    }

    /**
     * Reads a local file and nothing else. Every file TCPDF reads comes through
     * here: images, SVG and EPS files, HTML stylesheets and embedded files.
     * TCPDF's own reader treats a file it cannot read, or a file whose content
     * is "0", as missing and then retries the path as a URL on the SCRIPT_URI
     * host. A URL, a "//host" path or a "*" external stream is refused here.
     *
     * @param string $file
     * @return string|false false when the file cannot be read, as TCPDF's own reader returns
     */
    #[Override]
    protected function getCachedFileContents($file)
    {
        if (!is_string($file) || $file === '') {
            return false;
        }
        if (self::isRemotePath($file)) {
            self::logDropped('file read', $file);
            return false;
        }
        if (!isset($this->fileContentCache[$file])) {
            $contents = is_file($file) && is_readable($file) ? @file_get_contents($file) : false;
            $this->fileContentCache[$file] = $contents === false ? false : $contents;
        }
        return $this->fileContentCache[$file];
    }

    /**
     * Refuses an annotation whose attachment or icon is a remote path. TCPDF
     * checks those paths with curl before any reader runs, so the reader guard
     * above cannot stop that request.
     */
    #[Override]
    public function Annotation($x, $y, $w, $h, $text, $opt = ['Subtype' => 'Text'], $spaces = 0)
    {
        if (is_array($opt)) {
            if (self::isRemotePath($opt['FS'] ?? null)) {
                self::logDropped('attachment', $opt['FS']);
                return;
            }
            foreach (['i', 'ri', 'ix'] as $icon) {
                if (is_array($opt['mk'] ?? null) && self::isRemotePath($opt['mk'][$icon] ?? null)) {
                    self::logDropped('annotation icon', $opt['mk'][$icon]);
                    unset($opt['mk'][$icon]);
                }
            }
        }
        parent::Annotation($x, $y, $w, $h, $text, $opt, $spaces);
    }

    /**
     * Refuses a remote attachment, for the same reason as Annotation().
     */
    #[Override]
    public function EmbedFile($opt)
    {
        if (is_array($opt) && self::isRemotePath($opt['FS'] ?? null)) {
            self::logDropped('attachment', $opt['FS']);
            return;
        }
        parent::EmbedFile($opt);
    }

    /**
     * True for a URL, a "//host" path or a "*" external stream.
     */
    private static function isRemotePath(mixed $path): bool
    {
        return is_string($path) && $path !== ''
            && (str_contains($path, '://') || str_starts_with($path, '//') || $path[0] === '*');
    }

    /**
     * True for image data ('@...') or a local file that exists and is not
     * empty. A "scheme://" path is refused before is_file(), which would
     * connect for ftp://. is_file() is false for http://, for a "*" external
     * stream and for a path that names no file. TCPDF reads an empty file as
     * unreadable and then tries a URL on the SCRIPT_URI host.
     */
    private static function isLocalImage(mixed $file, string $kind): bool
    {
        if (!is_string($file) || $file === '' || $file[0] === '@') {
            // TCPDF returns false for an empty file name itself
            return true;
        }
        $local = !str_contains($file, '://') && is_file($file) && filesize($file) > 0;
        if (!$local) {
            self::logDropped($kind, $file);
        }
        return $local;
    }

    /** @var array<string, string|false> real path of an approved image file, or false when refused */
    private static array $imageSources = [];

    /**
     * TCPDF 6's writeHTMLCell() passes its cleaned HTML on to writeHTML(), which
     * then skips cleaning it again. A header or footer drawn at a page break
     * inside writeHTML() is different HTML, so it is still cleaned.
     */
    private ?string $cleanedHtml = null;

    /**
     * Draws an image as large as fits in a $maxW by $maxH box (in mm), keeping
     * its proportions, with the box's top-left corner at $x, $y. An image that
     * already fits at full width gets the same size as Image() with height 0.
     * If the file has no readable pixel size, the image is drawn at full width
     * as before. Returns the drawn height in mm.
     */
    public function fitImage(string $file, float $x, float $y, float $maxW, float $maxH): float
    {
        $size = is_file($file) ? getimagesize($file) : false;
        if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
            $this->Image($file, $x, $y, $maxW, 0, '', '', 'T', false, 300, '', false, false, 0, false, false, false);
            return $this->getImageRBY() - $y;
        }

        $w = $maxW;
        $h = $maxW * $size[1] / $size[0];
        if ($h > $maxH) {
            $h = $maxH;
            $w = $maxH * $size[0] / $size[1];
        }
        $this->Image($file, $x, $y, $w, $h, '', '', 'T', false, 300, '', false, false, 0, false, false, false);
        return $h;
    }

    /**
     * Parameters as loose as TCPDF's own, since layouts pass 0 and 1 for flags.
     *
     * @param mixed $html
     * @param mixed $ln
     * @param mixed $fill
     * @param mixed $reseth
     * @param mixed $cell
     * @param mixed $align
     */
    public function writeHTML($html, $ln = true, $fill = false, $reseth = false, $cell = false, $align = '')
    {
        return $this->writeCleanHtml((string) $html, fn (string $clean) => parent::writeHTML($clean, $ln, $fill, $reseth, $cell, $align));
    }

    /**
     * @param mixed $w
     * @param mixed $h
     * @param mixed $x
     * @param mixed $y
     * @param mixed $html
     * @param mixed $border
     * @param mixed $ln
     * @param mixed $fill
     * @param mixed $reseth
     * @param mixed $align
     * @param mixed $autopadding
     */
    public function writeHTMLCell($w, $h, $x, $y, $html = '', $border = 0, $ln = 0, $fill = false, $reseth = true, $align = '', $autopadding = true)
    {
        return $this->writeCleanHtml((string) $html, fn (string $clean) => parent::writeHTMLCell($w, $h, $x, $y, $clean, $border, $ln, $fill, $reseth, $align, $autopadding));
    }

    /**
     * An approved image src is already a real path. TCPDF 6 prefixes
     * DOCUMENT_ROOT to a path that does not contain it, and then tries other
     * locations and URLs for a file it cannot find, so the library sees no
     * DOCUMENT_ROOT while it renders.
     */
    private function writeCleanHtml(string $html, callable $write): mixed
    {
        if ($html !== $this->cleanedHtml) {
            $html = self::cleanHtml($html);
            $this->cleanedHtml = $html;
        }
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = '';
        try {
            return $write($html);
        } finally {
            $_SERVER['DOCUMENT_ROOT'] = $documentRoot;
        }
    }

    /** The HTML with every tag checked and rebuilt, as described on the class */
    public static function cleanHtml(string $html): string
    {
        // Whole elements whose content is code or vector markup, not text
        $html = (string) preg_replace_callback('~<(svg|script|style)\b[^>]*>.*?</\1\s*>~is', function (array $match): string {
            self::logDropped($match[1], $match[0]);
            return '';
        }, $html);
        // A < that cannot start a tag is text, as in "± 2.0 > z < ± 3.0"
        $html = (string) preg_replace('/<(?![a-zA-Z\/!?])/', '&lt;', $html);

        return (string) preg_replace_callback(self::TAG_PATTERN, fn (array $match): string => self::cleanTag($match[0]), $html);
    }

    private static function cleanTag(string $tag): string
    {
        $inner = substr($tag, 1, -1);
        $closing = str_starts_with($inner, '/');
        preg_match('/^\/?([a-zA-Z0-9]*)/', $inner, $nameMatch);
        $name = strtolower($nameMatch[1] ?? '');

        if ($name === '' || in_array($name, self::REMOVED_TAGS, true)) {
            self::logDropped($name === '' ? 'markup' : $name, $tag);
            return '';
        }
        if (in_array($name, self::INERT_TAGS, true)) {
            if (!$closing) {
                self::logDropped($name, '');
            }
            return $closing ? '</span>' : '<span>';
        }
        if ($closing) {
            return '</' . $name . '>';
        }

        $attributes = [];
        preg_match_all(self::ATTRIBUTE_PATTERN, substr($inner, strlen($nameMatch[0])), $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($found as $attribute) {
            // A valueless attribute such as "checked" stays valueless (null)
            $attributes[strtolower((string) $attribute[1])] = $attribute[2] ?? $attribute[3] ?? $attribute[4];
        }

        if ($name === 'input') {
            $type = strtolower((string) ($attributes['type'] ?? 'text'));
            if (!in_array($type, self::ALLOWED_INPUT_TYPES, true)) {
                self::logDropped('input', $type);
                return '';
            }
        }

        foreach ($attributes as $attribute => $value) {
            $keep = match (true) {
                str_starts_with($attribute, 'on') => false,
                $attribute === 'style' => true,
                $value !== null && str_starts_with(strtolower(trim($value)), 'img|') => false,
                $name === 'img' && $attribute === 'src' => true,
                $name === 'a' && $attribute === 'href' => (bool) preg_match('~^(#|mailto:|https?://)~i', trim((string) $value)),
                in_array($attribute, self::URL_ATTRIBUTES, true), str_contains($attribute, ':') => false,
                default => true,
            };
            if (!$keep) {
                self::logDropped($name . ' ' . $attribute, (string) $value);
                unset($attributes[$attribute]);
            }
        }

        if (isset($attributes['style'])) {
            $attributes['style'] = self::cleanCss(html_entity_decode((string) $attributes['style'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if ($name === 'img' && ($attributes['src'] ?? '') !== '') {
            $source = self::imageSource((string) $attributes['src']);
            if ($source === false) {
                self::logDropped('img', (string) $attributes['src']);
                return '';
            }
            $attributes['src'] = $source;
        }

        $out = '<' . $name;
        foreach ($attributes as $attribute => $value) {
            // A > in a value would end the tag early when the library splits it
            $out .= ' ' . $attribute . ($value === null ? '' : '="' . str_replace(['"', '<', '>'], ['&quot;', '&lt;', '&gt;'], $value) . '"');
        }
        return $out . (str_ends_with($inner, '/') ? ' />' : '>');
    }

    /** Removes the declarations that load a file: url(), @import, image list bullets and expression() */
    private static function cleanCss(string $css): string
    {
        return (string) preg_replace_callback('/[^;]*(url\s*\(|@import|img\||expression\s*\()[^;]*;?/i', function (array $match): string {
            self::logDropped('style', $match[0]);
            return '';
        }, $css);
    }

    /**
     * The src the library should load for an image, or false to drop it.
     *
     * A data image becomes data:image/<type>, with the type read from its
     * bytes, because TCPDF treats an '@' stream that contains "<svg" anywhere
     * as SVG, even a PNG with that text in its metadata. A file becomes its
     * real path, so the library stores an image used many times only once.
     */
    private static function imageSource(string $src): string|false
    {
        $data = null;
        if ($src[0] === '@') {
            $data = base64_decode(substr($src, 1), true);
        } elseif (preg_match('@^data:image/[^;]*;base64,(.*)@s', $src, $match)) {
            $data = base64_decode($match[1], true);
        }

        if ($data !== null) {
            // Raster only. SVG can make the library fetch the files it references.
            $size = $data === false ? false : @getimagesizefromstring($data);
            return $size === false ? false : 'data:' . $size['mime'] . ';base64,' . base64_encode($data);
        }

        // Data images are large and rarely repeat, so only files are cached
        if (!array_key_exists($src, self::$imageSources)) {
            $file = self::imageFileInAllowedFolder($src);
            // The library picks its parser for a file from the extension: .svg,
            // .ai and .eps go to the vector parsers whatever the file holds.
            $vector = $file !== null
                && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['svg', 'ai', 'eps'], true);
            self::$imageSources[$src] = $file !== null && !$vector && @getimagesize($file) !== false
                ? $file
                : false;
        }
        return self::$imageSources[$src];
    }

    /**
     * Report layouts pass absolute paths under public/ and downloads/. A
     * root-relative path such as /images/check.jpg also resolves under public/,
     * as TCPDF itself would resolve it on the web. Uploads and temporary files
     * are listed on their own, so they still match when a server keeps them
     * on another disk behind a symlink.
     */
    private static function imageFileInAllowedFolder(string $src): ?string
    {
        $webRoot = realpath(WEB_ROOT);
        $roots = array_filter([$webRoot, realpath(UPLOAD_PATH), realpath(TEMP_UPLOAD_PATH), realpath(DOWNLOADS_FOLDER)]);
        $candidates = [$src];
        if ($webRoot !== false && $src[0] === '/') {
            $candidates[] = $webRoot . urldecode($src);
        }
        foreach ($candidates as $candidate) {
            $path = realpath($candidate);
            if ($path === false || !is_file($path)) {
                continue;
            }
            foreach ($roots as $root) {
                if (str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                    return $path;
                }
            }
        }
        return null;
    }

    private static function logDropped(string $tag, string $value): void
    {
        Pt_Commons_LoggerUtility::logWarning('PDF HTML: dropped a disallowed <' . $tag . '> tag or attribute', [
            'value' => mb_substr($value, 0, 200),
        ]);
    }
}
