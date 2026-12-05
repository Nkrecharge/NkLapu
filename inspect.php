<?php
declare(strict_types=1);

/**
 * Inspect the current foreground Android app screen (package, input boxes, buttons, texts).
 * Usage: php inspect.php <adb-serial> [--adb=path/to/adb]
 */

define('LAPU_ROBOT_LIB', true);
require_once __DIR__ . DIRECTORY_SEPARATOR . 'robot.php';

function runInspect(array $argv): int
{
    $cfg = parseConfig($argv);
    if ($cfg->serial === '') {
        fwrite(STDERR, "Usage: php inspect.php <adb-serial>\n");
        return 1;
    }

    [$pkg, $act] = getForegroundApp($cfg);
    [, $nodes] = dumpUi($cfg);

    echo "=== FOREGROUND APP ===\n";
    echo 'Package: ' . ($pkg !== '' ? $pkg : '(unknown)') . "\n";
    echo 'Activity: ' . ($act !== '' ? $act : '(unknown)') . "\n\n";

    $edits = findNodes($nodes, ['class' => 'android.widget.EditText']);
    echo '=== INPUT BOXES (' . count($edits) . ") ===\n";
    foreach ($edits as $i => $n) {
        echo sprintf(
            "[%d] text=%s desc=%s id=%s bounds=%s center=(%s,%s) focused=%s\n",
            $i,
            json_encode($n['text'], JSON_UNESCAPED_UNICODE),
            json_encode($n['content_desc'], JSON_UNESCAPED_UNICODE),
            $n['resource_id'] ?: '-',
            $n['bounds'],
            $n['cx'] ?? '-',
            $n['cy'] ?? '-',
            $n['focused'] ? 'true' : 'false'
        );
    }

    $clicks = array_values(array_filter($nodes, static fn(array $n): bool => $n['clickable'] && $n['class'] !== 'android.widget.EditText'));
    echo "\n=== BUTTONS / CLICKABLES (" . count($clicks) . ") ===\n";
    foreach ($clicks as $i => $n) {
        echo sprintf(
            "[%d] class=%s text=%s desc=%s id=%s bounds=%s center=(%s,%s)\n",
            $i,
            $n['class'],
            json_encode($n['text'], JSON_UNESCAPED_UNICODE),
            json_encode($n['content_desc'], JSON_UNESCAPED_UNICODE),
            $n['resource_id'] ?: '-',
            $n['bounds'],
            $n['cx'] ?? '-',
            $n['cy'] ?? '-'
        );
    }

    $texts = array_values(array_filter($nodes, static fn(array $n): bool => trim($n['text']) !== '' || trim($n['content_desc']) !== ''));
    echo "\n=== ALL TEXTS (" . count($texts) . ") ===\n";
    foreach ($texts as $n) {
        $label = trim($n['text']) !== '' ? $n['text'] : '[desc] ' . $n['content_desc'];
        echo sprintf(
            "- %s (id=%s) %s\n",
            json_encode($label, JSON_UNESCAPED_UNICODE),
            $n['resource_id'] ?: '-',
            $n['bounds']
        );
    }

    return 0;
}

exit(runInspect($argv));
