<?php
declare(strict_types=1);

// Every public function of app/lib is used by the application itself, not only by tests.
// A function that only a test calls is code nobody runs: remove it, or use it where it is needed.

$root = dirname(__DIR__);

/** @return array<string,int> how often each word stands in the code of a file, without PHP comments */
$words = static function (string $file): array {
    $text = (string)file_get_contents($file);
    if (str_ends_with($file, '.php')) {
        $code = '';
        foreach (token_get_all($text) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
        }
        $text = $code;
    }
    preg_match_all('/\w+/', $text, $m);
    return array_count_values($m[0]);
};
/** @param string[] $libraries @param string[] $files @return string[] public functions named nowhere but in their definition */
$unused = static function (array $libraries, array $files) use ($words): array {
    $count = [];
    foreach ($files as $file) {
        foreach ($words($file) as $word => $n) {
            $count[$word] = ($count[$word] ?? 0) + $n;
        }
    }
    $found = [];
    foreach ($libraries as $library) {
        preg_match_all('/^\s*(?:final\s+)?public\s+(?:static\s+)?function\s+(\w+)/m', (string)file_get_contents($library), $m);
        foreach ($m[1] as $name) {
            if (!str_starts_with($name, '__') && ($count[$name] ?? 0) < 2) {
                $found[] = basename($library, '.php') . '::' . $name;
            }
        }
    }
    return $found;
};

$files = [];
foreach (['app', 'deploy'] as $folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$folder}", FilesystemIterator::SKIP_DOTS)) as $file) {
        if (in_array($file->getExtension(), ['php', 'py', 'sh', 'js', 'html'], true)) {
            $files[] = $file->getPathname();
        }
    }
}
$libraries = glob("{$root}/app/lib/*.php") ?: [];

// The check itself notices an unused function, also when a comment names it.
$sample = (string)tempnam(sys_get_temp_dir(), 'oqlos-unused-');
file_put_contents($sample . '.php', "<?php\nclass Sample\n{\n    // idle() is named here\n    public static function idle(): void {}\n    public static function busy(): void { self::busy(); }\n}\n");
$seen = $unused([$sample . '.php'], [$sample . '.php']);
unlink($sample . '.php');
unlink($sample);

$found = $unused($libraries, $files);
if (count($libraries) < 5 || count($seen) !== 1 || !str_ends_with($seen[0], '::idle')) {
    fwrite(STDERR, "FAIL: the check for unused functions does not work\n");
    exit(1);
}
if ($found !== []) {
    fwrite(STDERR, 'FAIL: used by nothing but tests: ' . implode(', ', $found) . "\n");
    exit(1);
}
echo "PASS every public function of app/lib is used\n";
