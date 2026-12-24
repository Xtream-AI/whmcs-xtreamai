<?php

declare(strict_types=1);

require __DIR__ . '/../modules/addons/xtreamai/lib/PanelApi.php';

$failed = 0;
$check = static function (string $name, $want, $got) use (&$failed): void {
    $ok = $want === $got;
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' got ' . json_encode($got)) . "\n";
};

$item = ['content_name' => 'Demo News', 'client_ip' => '203.0.113.10', 'client_country' => 'US', 'elapsed_sec' => 90];
$row = ['content' => 'Demo News', 'ip' => '203.0.113.10', 'country' => 'US', 'elapsed_sec' => 90];

$read = static function (array $body): array {
    return \WhmcsXtreamAI\PanelApi::connectionsFromBody($body);
};

$check('a panel without live_state is complete', ['items' => [$row], 'complete' => true], $read(['items' => [$item]]));
$check('an empty complete answer stays empty', ['items' => [], 'complete' => true], $read(['items' => []]));
$check('a recovering answer is incomplete', ['items' => [], 'complete' => false], $read(['items' => [], 'live_state' => 'recovering']));
$check('a partial answer keeps its rows', ['items' => [$row], 'complete' => false], $read(['items' => [$item], 'live_state' => 'partial']));
$check('an unknown live_state is incomplete', ['items' => [], 'complete' => false], $read(['items' => [], 'live_state' => 'other']));
$check('a ready live_state is complete', ['items' => [], 'complete' => true], $read(['items' => [], 'live_state' => 'ready']));

$missing = false;
try {
    $read([]);
} catch (\RuntimeException $e) {
    $missing = true;
}
$check('an answer without items is not read as zero', true, $missing);

echo "\nSUMMARY: failed=" . $failed . "\n";
exit($failed === 0 ? 0 : 1);
