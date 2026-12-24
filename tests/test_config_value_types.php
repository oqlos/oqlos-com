<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

// Every value keeps its type in DSL text, in the stored file and after a rollback.
require __DIR__ . '/../app/lib/OqlosConfigDsl.php';

use Oqlos\Site\OqlosConfigDsl;

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$what}\n");
        exit(1);
    }
}

$values = [
    'leading_zero' => '0123', 'version' => '1.10', 'negative_text' => '-5', 'exponent' => '1e3', 'float_text' => '1.0e+25',
    'true_text' => 'true', 'null_text' => 'null', 'empty' => '', 'word' => 'abc', 'quoted' => '"x"', 'comment' => 'a # b',
    'int' => 5, 'negative' => -5, 'zero' => 0, 'whole_float' => 2.0, 'float' => 1.5, 'negative_float' => -3.0, 'big_float' => 1e25, 'tiny_float' => 1.5e-9,
    'yes' => true, 'no' => false, 'nothing' => null, 'list' => [1, 2.0, '3', '0123', true, null],
];
$dir = sys_get_temp_dir() . '/oqlos-types-' . bin2hex(random_bytes(6));
try {
    foreach ($values as $name => $value) {
        foreach (['top' => ['v' => $value], 'section' => ['s' => ['v' => $value]]] as $place => $data) {
            $text = OqlosConfigDsl::formatDslText($data);
            check(OqlosConfigDsl::parseDslText($text) === $data, "{$name} ({$place}) must survive DSL text:\n{$text}");
            check(OqlosConfigDsl::formatDslText(OqlosConfigDsl::parseDslText($text)) === $text, "{$name} ({$place}) must have one DSL form");
        }
    }
    ksort($values);
    $data = ['s' => $values];
    OqlosConfigDsl::saveConfig($dir, 'n', 'k', null, $data, 'test:a');
    check(OqlosConfigDsl::getConfig($dir, 'n', 'k')['data'] === $data, 'The stored file keeps every type');
    OqlosConfigDsl::saveConfig($dir, 'n', 'k', null, ['other' => 1], 'test:a');
    $back = OqlosConfigDsl::rollbackConfig($dir, 'n', 'k', 1, 'test:a');
    check($back['version'] === 3 && $back['data'] === $data, 'The rollback returns every type');
    check(OqlosConfigDsl::getConfig($dir, 'n', 'k')['data'] === $data, 'The rolled back version is stored with every type');

    // The API shows the same types. It runs as its own process, without a network.
    mkdir($dir . '/private');
    rename($dir . '/n--k.json', $dir . '/private/n--k.json');
    rename($dir . '/private', $dir . '/configs');
    $code = '$_SERVER["REQUEST_METHOD"]="GET";$_SERVER["REQUEST_URI"]="/v1/configs/n/k";$_SERVER["HTTP_AUTHORIZATION"]="Bearer t";require $argv[1];';
    $env = ['OQLOS_API_TOKEN' => 't', 'OQLOS_PRIVATE_DIR' => $dir, 'OQLOS_AUTH_CONFIG' => '/nonexistent', 'PATH' => (string)getenv('PATH')];
    $p = proc_open([PHP_BINARY, '-r', $code, '--', __DIR__ . '/../app/api/index.php'], [1 => ['pipe', 'w']], $pipes, null, $env);
    $body = json_decode((string)stream_get_contents($pipes[1]), true);
    proc_close($p);
    check(($body['data'] ?? null) === $data, 'GET returns every type');
    rename($dir . '/configs/n--k.json', $dir . '/n--k.json');
    rmdir($dir . '/configs');

    // A version saved before this change has no quotes in dsl_text; its data field holds the real value.
    $file = $dir . '/n--k.json';
    $doc = json_decode((string)file_get_contents($file), true);
    $doc['versions'][0]['dsl_text'] = "# schema = dsllm.oqlos-config/1\npin = 0123\n";
    $doc['versions'][0]['data'] = ['pin' => '0123'];
    file_put_contents($file, json_encode($doc));
    check(OqlosConfigDsl::rollbackConfig($dir, 'n', 'k', 1, 'test:a')['data'] === ['pin' => '0123'], 'An earlier version returns as text');

    // Hand-written text without quotes keeps its earlier meaning.
    check(OqlosConfigDsl::parseDslText("a = 5\nb = 1.5\nc = 1e3\nd = abc") === ['a' => 5, 'b' => 1.5, 'c' => '1e3', 'd' => 'abc'], 'Unquoted text is read as before');
} finally {
    array_map('unlink', glob($dir . '/{*,.lock}', GLOB_BRACE) ?: []);
    @rmdir($dir);
}
echo "config_value_types: ok\n";
