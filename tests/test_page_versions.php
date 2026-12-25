<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

// Versions of the page: no lost saves, private files and a limited history. Uses the functions the admin panel calls.
require __DIR__ . '/../app/lib/OqlosPageDsl.php';

use Oqlos\Site\OqlosPageDsl;

if (($argv[1] ?? '') === 'worker') {
    for ($saved = 0; $saved < 25;) {
        try {
            OqlosPageDsl::saveVersion($argv[2], OqlosPageDsl::defaultProfile(), 'test:worker', 'parallel');
            $saved++;
        } catch (RuntimeException $e) {
            fwrite(STDERR, $e->getMessage());
            exit(1);
        }
    }
    exit(0);
}
function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new LogicException("FAIL: {$what}");
    }
}
$code = static function (callable $work): int {
    try {
        $work();
        return 0;
    } catch (RuntimeException | InvalidArgumentException $e) {
        return (int)$e->getCode();
    }
};
$rows = static fn(string $file): array => json_decode((string)file_get_contents($file), true)['versions'];
$mode = static function (string $file): int { clearstatcache(); return fileperms($file) & 0777; };
$draft = OqlosPageDsl::defaultProfile();
$dir = sys_get_temp_dir() . '/oqlos-versions-' . bin2hex(random_bytes(6));
$oldUmask = umask(0);
$failed = false;
try {
    // Three processes with 25 saves each
    $file = "{$dir}/parallel/versions.json";
    $all = [];
    for ($i = 0; $i < 3; $i++) {
        $all[] = proc_open([PHP_BINARY, __FILE__, 'worker', $file], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], STDERR], $pipes);
    }
    foreach ($all as $p) {
        check(proc_close($p) === 0, 'a parallel worker saved everything');
    }
    check(array_column($rows($file), 'revision') === range(1, 76), 'the default version and 75 saves, without gaps');

    // An outdated number, a damaged file, and the lock after an error
    check($code(static fn() => OqlosPageDsl::saveVersion($file, $draft, 't', 'n', 5)) === 409 && count($rows($file)) === 76, 'an outdated save: 409 and no new version');
    check(OqlosPageDsl::rollback($file, 3, 't')['revision'] === 77, 'the rollback adds a version and does not lock itself out');
    $good = (string)file_get_contents($file);
    file_put_contents($file, '{broken');
    check($code(static fn() => OqlosPageDsl::saveVersion($file, $draft, 't', 'n')) === 500 && $code(static fn() => OqlosPageDsl::rollback($file, 1, 't')) === 500, 'a damaged file stops both');
    check(file_get_contents($file) === '{broken', 'the damaged file is unchanged');
    file_put_contents($file, $good);
    check(OqlosPageDsl::saveVersion($file, $draft, 't', 'n')['revision'] === 78, 'the lock is free after an error');

    // Private files, with umask 000
    $file = "{$dir}/private/versions.json";
    OqlosPageDsl::saveVersion($file, $draft, 't', 'n');
    check($mode($file) === 0600 && $mode("{$file}.lock") === 0600 && $mode(dirname($file)) === 0700, 'first save: 0600, lock 0600, folder 0700');
    chmod($file, 0644);
    chmod("{$file}.lock", 0644);
    OqlosPageDsl::saveVersion($file, $draft, 't', 'n');
    check($mode($file) === 0600 && $mode("{$file}.lock") === 0600, 'an open file becomes private at the next save');
    OqlosPageDsl::rollback($file, 1, 't');
    check($mode($file) === 0600, 'rollback: 0600');
    check(array_diff(scandir(dirname($file)), ['.', '..', 'versions.json', 'versions.json.lock']) === [], 'no temporary file is left');
    check(umask() === 0, 'the umask is given back');

    // 200 versions are kept; numbers go on
    $file = "{$dir}/long/versions.json";
    $dark = ['theme' => 'dark'] + $draft;
    $light = ['theme' => 'light'] + $draft;
    for ($i = 2; $i <= 205; $i++) {
        OqlosPageDsl::saveVersion($file, $i === 6 ? $light : $dark, 't', 'n');
    }
    check(array_column($rows($file), 'revision') === range(6, 205), 'versions 6 to 205 are kept');
    check(OqlosPageDsl::current($file)['revision'] === 205 && OqlosPageDsl::current($file, 205)['revision'] === 205, 'the current version');
    $oldest = OqlosPageDsl::current($file, 6);
    check($oldest['revision'] === 6 && $oldest['theme'] === 'light', 'the oldest kept version has its own content');
    foreach ([1, 5, 206] as $gone) {
        check($code(static fn() => OqlosPageDsl::current($file, $gone)) === 404, "version {$gone}: 404");
    }
    check($code(static fn() => OqlosPageDsl::rollback($file, 5, 't')) === 404, 'rollback to a dropped version: 404');
    $back = OqlosPageDsl::rollback($file, 6, 't');
    check($back['revision'] === 206 && $back['theme'] === 'light', 'rollback to a kept version is version 206');

    // A longer file from before the limit
    $entry = $rows($file)[0];
    $old = [];
    foreach (range(1, 250) as $n) {
        $profile = ['revision' => $n] + $entry['profile'];
        $old[] = ['revision' => $n, 'sha' => hash('sha256', json_encode($profile, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 'profile' => $profile] + $entry;
    }
    file_put_contents($file, json_encode(['versions' => $old], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    check(OqlosPageDsl::current($file, 1)['revision'] === 1 && count($rows($file)) === 250, 'reading does not shorten an older file');
    check(OqlosPageDsl::saveVersion($file, $dark, 't', 'n')['revision'] === 251 && array_column($rows($file), 'revision') === range(52, 251), 'the next save shortens it');
    echo "ALL_PAGE_VERSION_TESTS_PASSED\n";
} catch (LogicException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $failed = true;
} finally {
    umask($oldUmask);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}
exit($failed ? 1 : 0);
