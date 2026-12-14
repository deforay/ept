<?php

declare(strict_types=1);

// A form field must print its saved value, not whether a value exists.
// `echo (isset($x['code']) && $x['code'] != "")` prints "1" or nothing, so a saved
// TB error code such as 5007 came back as 1 and was saved over on the next save.

$failures = 0;
$pattern = '/value="<\?(?:php echo|=)\s*\(\s*(?:isset|!empty)\([^)]*\)\s*(?:&&|\|\|)[^?;]*\)\s*;?\s*\?>"/';
$views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../application/views', FilesystemIterator::SKIP_DOTS));
foreach ($views as $file) {
    if ($file->getExtension() !== 'phtml') {
        continue;
    }
    foreach (file($file->getPathname()) as $number => $line) {
        if (preg_match($pattern, $line)) {
            fwrite(STDERR, sprintf("FAIL: %s:%d prints a true/false test as the field's value\n", $file->getPathname(), $number + 1));
            $failures++;
        }
    }
}

// The guard itself must catch the shape it exists for.
$sample = 'value="<?php echo (isset($sample[\'error_code\']) && $sample[\'error_code\'] != ""); ?>"';
if (!preg_match($pattern, $sample)) {
    fwrite(STDERR, "FAIL: the pattern misses the boolean echo it guards against\n");
    $failures++;
}
if (preg_match($pattern, 'value="<?php echo (isset($a[\'x\']) && $a[\'x\'] != "") ? $a[\'x\'] : \'\'; ?>"')) {
    fwrite(STDERR, "FAIL: the pattern flags a ternary that prints the value\n");
    $failures++;
}

if ($failures > 0) {
    exit(1);
}
echo "form-field-values: all checks passed\n";
