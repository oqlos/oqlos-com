<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

// Two configurations never share a file, and files with the earlier names stay in use.
require __DIR__ . '/../app/lib/OqlosConfigDsl.php';

use Oqlos\Site\OqlosConfigDsl;

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$what}\n");
        exit(1);
    }
}
$names = static fn(string $dir): array => array_map(static fn(array $i): string => $i['namespace'] . '/' . $i['key'], OqlosConfigDsl::listConfigs($dir));
$save = static fn(string $dir, string $ns, string $key, int $x): array => OqlosConfigDsl::saveConfig($dir, $ns, $key, null, ['x' => $x], 'test:a');
$read = static fn(string $dir, string $ns, string $key): int => OqlosConfigDsl::getConfig($dir, $ns, $key)['data']['x'];
$opens = static function (string $dir, string $ns, string $key): bool {
    try {
        OqlosConfigDsl::getConfig($dir, $ns, $key);
        return true;
    } catch (RuntimeException) {
        return false;
    }
};

$root = sys_get_temp_dir() . '/oqlos-names-' . bin2hex(random_bytes(6));
try {
    // Both orders of saving, and names that end or start next to the separator
    foreach ([[['a--b', 'c'], ['a', 'b--c']], [['a', 'b--c'], ['a--b', 'c']], [['a-', 'b'], ['a', 'b']], [['a--b--c', 'd'], ['a', 'b--c--d']]] as $n => [$one, $two]) {
        $dir = "{$root}/{$n}";
        $save($dir, ...[...$one, 1]);
        $save($dir, ...[...$two, 2]);
        $save($dir, ...[...$one, 3]);
        check($read($dir, ...$one) === 3 && $read($dir, ...$two) === 2, "Pair {$n}: each configuration keeps its value");
        check(count(OqlosConfigDsl::history($dir, ...$one)) === 2 && count(OqlosConfigDsl::history($dir, ...$two)) === 1, "Pair {$n}: each has its own history");
        check(count($names($dir)) === 2 && OqlosConfigDsl::countConfigs($dir) === 2, "Pair {$n}: both are listed once");
    }

    // A usual name keeps its file, so nothing has to be moved.
    $dir = "{$root}/usual";
    $save($dir, 'n', 'k', 1);
    check(is_file("{$dir}/n--k.json"), 'A usual name keeps namespace--key.json');

    // a--b--c.json saved before this change belongs to the pair named inside it.
    $dir = "{$root}/earlier";
    $save($dir, 'a--b', 'c', 1);
    rename((string)glob("{$dir}/*.json")[0], "{$dir}/a--b--c.json");
    check($read($dir, 'a--b', 'c') === 1 && $names($dir) === ['a--b/c'], 'The earlier file is read and listed');
    check($opens($dir, 'a--b', 'c') && !$opens($dir, 'a', 'b--c'), 'The earlier file does not answer for the other pair');
    check($save($dir, 'a--b', 'c', 2)['version'] === 2, 'The version number goes on');
    check($save($dir, 'a', 'b--c', 9)['version'] === 1, 'The other pair starts its own history');
    check(OqlosConfigDsl::rollbackConfig($dir, 'a--b', 'c', 1, 'test:a')['version'] === 3 && $read($dir, 'a--b', 'c') === 1, 'The rollback uses the earlier file');
    check(count(OqlosConfigDsl::history($dir, 'a--b', 'c')) === 3 && $read($dir, 'a', 'b--c') === 9, 'Both histories stay separate');
    check($names($dir) === ['a--b/c', 'a/b--c'], 'Both are listed once');

    // The earlier and the new file of one pair: one entry, the same one that a read opens.
    copy("{$dir}/a--b--c.json", "{$dir}/a--b~c.json");
    check($names($dir) === ['a--b/c', 'a/b--c'], 'Two files of one pair give one entry');

    // A damaged earlier file is never taken over or replaced.
    $dir = "{$root}/damaged";
    $save($dir, 'ok', 'k', 1);
    file_put_contents("{$dir}/a--b--c.json", '{broken');
    foreach ([['a--b', 'c'], ['a', 'b--c']] as $pair) {
        $code = 0;
        try { $save($dir, ...[...$pair, 1]); } catch (RuntimeException $e) { $code = $e->getCode(); }
        check($code === 500 && !$opens($dir, ...$pair), 'A damaged earlier file stops the save');
    }
    check(file_get_contents("{$dir}/a--b--c.json") === '{broken' && $names($dir) === ['ok/k'], 'The damaged file stays and the others are listed');
} finally {
    foreach (glob($root . '/*') ?: [] as $dir) {
        array_map('unlink', glob($dir . '/{*,.lock}', GLOB_BRACE) ?: []);
        @rmdir($dir);
    }
    @rmdir($root);
}
echo "config_file_names: ok\n";
