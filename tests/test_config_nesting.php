<?php
// SPDX-License-Identifier: Apache-2.0
// Saving and reading a configuration again gives the same data; no key name may carry a secret.
declare(strict_types=1);
require dirname(__DIR__) . '/app/lib/OqlosConfigDsl.php';
use Oqlos\Site\OqlosConfigDsl;

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$what}\n");
        exit(1);
    }
}
$again = static fn (array $data): array => OqlosConfigDsl::parseDslText(OqlosConfigDsl::formatDslText($data));

$nested = OqlosConfigDsl::parseDslText("[a.b]\nk = 1\n[a]\nx = 2\n[a.b]\nm = 3\n");
check($nested === ['a' => ['b' => ['k' => 1, 'm' => 3], 'x' => 2]], 'a section with a dot is a nested section');
check($again($nested) == $nested, 'a section with a dot can be saved and read again');

$secretKey = 'gh' . 'p_' . str_repeat('a1B2', 9);
foreach (['key' => [$secretKey => 1], 'nested key' => ['s' => ['t' => [$secretKey => 1]]], 'key in a list' => ['l' => [[$secretKey => 1]]], 'key deep in a list' => ['l' => [[['x' => [$secretKey => 1]]]]]] as $where => $data) {
    foreach (['JSON' => static fn () => OqlosConfigDsl::parseDslText((string)json_encode($data)), 'data' => static fn () => OqlosConfigDsl::formatDslText($data)] as $how => $run) {
        try {
            $run();
            check(false, "a secret as a {$where} is refused ({$how})");
        } catch (RuntimeException $e) {
            check($e->getCode() === 422 && !str_contains($e->getMessage(), $secretKey), "the refusal of a secret as a {$where} does not repeat it ({$how})");
        }
    }
}

// Random configurations, the same ones in every run.
mt_srand(5);
$keys = ['a', 'b', 'c-d', 'e_f', 'x1'];
$values = [1, 0, -2.5, true, false, null, '', 'tak', 'true', '12', '1e3', 'a = b', '# x', ' x ', '"q"', '[s]', '{z', '[1', "l1\nl2", 'ż\\n', [1, 2], [], [['k' => 1]]];
$make = static function (int $depth) use (&$make, $keys, $values): array {
    $out = [];
    foreach ($keys as $key) {
        if (mt_rand(0, 1) === 1) {
            $out[$key] = $depth > 0 && mt_rand(0, 1) === 1 ? $make($depth - 1) : $values[mt_rand(0, count($values) - 1)];
        }
    }
    return $out;
};
$sorted = static function (mixed $x) use (&$sorted): mixed {
    if (is_array($x) && !array_is_list($x)) {
        ksort($x);
    }
    return is_array($x) ? array_map($sorted, $x) : $x;
};
for ($i = 0; $i < 2000; $i++) {
    $data = $make(3);
    check($data === [] || $sorted($again($data)) === $sorted($data), 'the same data after saving and reading: ' . json_encode($data));
}
echo "PASS: test_config_nesting.php\n";
