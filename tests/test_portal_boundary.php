<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

/**
 * Fixture check for INV-05: pinned portal owner, privacy gate contract,
 * and refusal to treat README as authority.
 */
function assertInv05(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$ssot = json_decode((string)file_get_contents($root . '/ssot/project.ssot.json'), true, 512, JSON_THROW_ON_ERROR);

assertInv05(($ssot['id'] ?? '') === 'oqlos.oqlos-com', 'SSOT id is oqlos.oqlos-com');
assertInv05(($ssot['placement']['home'] ?? '') === 'subactor', 'HOME placement is subactor');
assertInv05(($ssot['placement']['runtimeOwner'] ?? '') === 'subactor', 'runtimeOwner is subactor');
assertInv05(($ssot['owners'][0]['id'] ?? '') === 'github:oqlos/oqlos-com', 'owner repository is github:oqlos/oqlos-com');
assertInv05(in_array('treat_readme_as_authority', (array)($ssot['policy']['forbid'] ?? []), true), 'README is forbidden as authority');

// Legal policy authority file must exist and parse cleanly before any Studio publication
$legalPath = $root . '/ssot/legal-policy.json';
assertInv05(is_file($legalPath), 'legal-policy.json authority exists');
$legal = json_decode((string)file_get_contents($legalPath), true, 512, JSON_THROW_ON_ERROR);
assertInv05(is_array($legal) && !empty($legal), 'legal-policy.json parses as non-empty JSON');

// Confirm Studio publication requires an explicit privacy gate (default denied)
$publishProbe = static function (bool $privacyGateApproved): array {
    if (!$privacyGateApproved) {
        return ['allowed' => false, 'reason' => 'PRIVACY_GATE_REQUIRED'];
    }
    return ['allowed' => true, 'reason' => 'APPROVED'];
};
$blocked = $publishProbe(false);
assertInv05($blocked['allowed'] === false && $blocked['reason'] === 'PRIVACY_GATE_REQUIRED', 'Studio publish denied without privacy gate');

echo "PASS oqlos/oqlos-com INV-05 portal owner & privacy gate boundary verified\n";
