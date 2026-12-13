<?php
declare(strict_types=1);

/**
 * Pure PHP 8 CLI robot for Lapu Robotic Exchange (no Python required).
 *
 * Usage:
 *   php robot.php <adb-serial> [device-code] [agent-key]
 *   php robot.php <adb-serial> --dry <operator> [kind]
 *   php robot.php --serial=emulator-5554 --code=3425AT123456 --key=SECRET
 *   php robot.php --test
 */

if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_cp_set')) {
    @sapi_windows_cp_set(65001);
}

final class RobotConfig
{
    public string $api = 'http://127.0.0.1/lapu/backend/api.php';
    public string $serial = '';
    public string $code = '';
    public string $key = '';
    public array $operators = [];
    public string $adb = 'adb';
    public string $flowsPath = __DIR__ . DIRECTORY_SEPARATOR . 'flows.json';
    public bool $once = false;
    public bool $testOnly = false;
    public bool $dryRun = false;
    public string $dryOperator = '';
    public string $dryKind = 'login';
}

function logFilePath(string $serial): string
{
    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $serial ?: 'default');
    return $dir . DIRECTORY_SEPARATOR . 'robot-' . $safe . '.log';
}

function logMsg(string $serial, string $message): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    echo $line;
    @file_put_contents(logFilePath($serial), $line, FILE_APPEND | LOCK_EX);
}

function parseConfig(array $argv): RobotConfig
{
    $cfg = new RobotConfig();
    $cfg->api = getenv('LAPU_API') ?: $cfg->api;
    $cfg->serial = getenv('LAPU_ADB_SERIAL') ?: '';
    $cfg->code = getenv('LAPU_DEVICE_CODE') ?: '';
    $cfg->key = getenv('LAPU_AGENT_KEY') ?: '';
    $opsEnv = getenv('LAPU_OPERATORS') ?: '';
    if ($opsEnv !== '') {
        $cfg->operators = array_values(array_filter(array_map('trim', explode(',', $opsEnv))));
    }
    $cfg->adb = getenv('LAPU_ADB_BIN') ?: $cfg->adb;

    $configPath = __DIR__ . DIRECTORY_SEPARATOR . 'robot.json';
    $positional = [];
    $flags = [];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--once') {
            $cfg->once = true;
        } elseif ($arg === '--test') {
            $cfg->testOnly = true;
        } elseif ($arg === '--dry') {
            $cfg->dryRun = true;
        } elseif (str_starts_with($arg, '--') && str_contains($arg, '=')) {
            [$k, $v] = explode('=', substr($arg, 2), 2);
            $flags[$k] = $v;
        } else {
            $positional[] = $arg;
        }
    }

    if (isset($flags['config'])) {
        $configPath = $flags['config'];
    }
    if (isset($flags['flows'])) {
        $cfg->flowsPath = $flags['flows'];
    }

    if (is_file($configPath)) {
        $raw = file_get_contents($configPath);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($json)) {
            throw new RuntimeException("Invalid JSON in config file: {$configPath}");
        }
        if (!empty($json['api'])) {
            $cfg->api = (string)$json['api'];
        }
        if (!empty($json['adb'])) {
            $cfg->adb = (string)$json['adb'];
        }
        if (!empty($json['operators']) && is_array($json['operators'])) {
            $cfg->operators = array_values(array_filter(array_map('strval', $json['operators'])));
        }
        $serialHint = $flags['serial'] ?? ($positional[0] ?? ($json['serial'] ?? ''));
        if (!empty($json['devices']) && is_array($json['devices']) && $serialHint !== '' && isset($json['devices'][$serialHint])) {
            $devCfg = $json['devices'][$serialHint];
            $cfg->serial = $serialHint;
            $cfg->code = (string)($devCfg['code'] ?? $cfg->code);
            $cfg->key = (string)($devCfg['key'] ?? $cfg->key);
        } else {
            $cfg->serial = (string)($json['serial'] ?? $cfg->serial);
            $cfg->code = (string)($json['code'] ?? $cfg->code);
            $cfg->key = (string)($json['key'] ?? $cfg->key);
        }
    }

    if ($cfg->dryRun) {
        if (isset($positional[0]) && $positional[0] !== '') {
            $cfg->serial = $positional[0];
        }
        if (isset($positional[1]) && $positional[1] !== '') {
            $cfg->dryOperator = $positional[1];
        }
        if (isset($positional[2]) && $positional[2] !== '') {
            $cfg->dryKind = strtolower($positional[2]);
        }
    } else {
        if (isset($positional[0]) && $positional[0] !== '') {
            $cfg->serial = $positional[0];
        }
        if (isset($positional[1]) && $positional[1] !== '') {
            $cfg->code = $positional[1];
        }
        if (isset($positional[2]) && $positional[2] !== '') {
            $cfg->key = $positional[2];
        }
    }

    if (isset($flags['serial'])) {
        $cfg->serial = $flags['serial'];
    }
    if (isset($flags['code'])) {
        $cfg->code = $flags['code'];
    }
    if (isset($flags['key'])) {
        $cfg->key = $flags['key'];
    }
    if (isset($flags['api'])) {
        $cfg->api = $flags['api'];
    }
    if (isset($flags['adb'])) {
        $cfg->adb = $flags['adb'];
    }
    if (isset($flags['operators'])) {
        $cfg->operators = array_values(array_filter(array_map('trim', explode(',', $flags['operators']))));
    }

    return $cfg;
}

function escapeAdbInputText(string $text): string
{
    // Escape Android sh metacharacters and encode spaces as %s for `adb shell input text`.
    $out = '';
    $len = strlen($text);
    for ($i = 0; $i < $len; $i++) {
        $ch = $text[$i];
        if ($ch === ' ') {
            $out .= '%s';
        } elseif (str_contains("\\\"'`$&|;()<>?*~#!", $ch)) {
            $out .= '\\' . $ch;
        } else {
            $out .= $ch;
        }
    }
    return $out;
}

/**
 * Quote a single argument for Windows cmd.exe without mangling `%s` (unlike escapeshellarg()).
 */
function quoteWinArg(string $arg): string
{
    if ($arg === '') {
        return '""';
    }
    if (!preg_match('/[\s"&|<>^()]/', $arg)) {
        return $arg;
    }
    return '"' . str_replace('"', '\"', $arg) . '"';
}

function runCommand(array $args, bool $binaryStdout = false): array
{
    // Bypass cmd.exe on Windows when possible via proc_open array; preserve exact UTF-8/binary output.
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', $binaryStdout ? 'wb' : 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($args, $descriptors, $pipes);
    if (!is_resource($proc)) {
        // Fallback to exec() if proc_open fails in a restricted environment.
        $cmd = PHP_OS_FAMILY === 'Windows'
            ? implode(' ', array_map('quoteWinArg', $args))
            : implode(' ', array_map('escapeshellarg', $args));
        $lines = [];
        $code = 0;
        exec($cmd . ' 2>&1', $lines, $code);
        return [$code, implode("\n", $lines), ''];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, $stdout === false ? '' : $stdout, $stderr === false ? '' : $stderr];
}

function adbExec(RobotConfig $cfg, array $adbArgs, bool $binaryStdout = false): string
{
    $cmd = [$cfg->adb];
    if ($cfg->serial !== '') {
        $cmd[] = '-s';
        $cmd[] = $cfg->serial;
    }
    foreach ($adbArgs as $a) {
        $cmd[] = (string)$a;
    }
    [$code, $stdout, $stderr] = runCommand($cmd, $binaryStdout);
    if ($code !== 0) {
        $detail = trim($stderr !== '' ? $stderr : $stdout);
        throw new RuntimeException('ADB command failed (' . implode(' ', $adbArgs) . '): ' . $detail);
    }
    return $stdout;
}

function parseBounds(string $bounds): ?array
{
    if (!preg_match('/^\[(\d+),(\d+)\]\[(\d+),(\d+)\]$/', trim($bounds), $m)) {
        return null;
    }
    $x1 = (int)$m[1];
    $y1 = (int)$m[2];
    $x2 = (int)$m[3];
    $y2 = (int)$m[4];
    return [
        'x1' => $x1, 'y1' => $y1, 'x2' => $x2, 'y2' => $y2,
        'cx' => (int)round(($x1 + $x2) / 2),
        'cy' => (int)round(($y1 + $y2) / 2),
    ];
}

function parseUiNodes(string $xml): array
{
    if (trim($xml) === '') {
        throw new RuntimeException('Empty uiautomator XML dump');
    }
    $prev = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $loaded = $dom->loadXML($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$loaded) {
        throw new RuntimeException('Invalid uiautomator XML dump');
    }

    $xpath = new DOMXPath($dom);
    $nodes = [];
    foreach ($xpath->query('//node') as $el) {
        if (!$el instanceof DOMElement) {
            continue;
        }
        $boundsStr = $el->getAttribute('bounds');
        $bounds = parseBounds($boundsStr);
        $nodes[] = [
            'text' => $el->getAttribute('text'),
            'content_desc' => $el->getAttribute('content-desc'),
            'resource_id' => $el->getAttribute('resource-id'),
            'class' => $el->getAttribute('class'),
            'clickable' => $el->getAttribute('clickable') === 'true',
            'enabled' => $el->getAttribute('enabled') === 'true',
            'focused' => $el->getAttribute('focused') === 'true',
            'bounds' => $boundsStr,
            'cx' => $bounds['cx'] ?? null,
            'cy' => $bounds['cy'] ?? null,
        ];
    }
    return $nodes;
}

function dumpUi(RobotConfig $cfg): array
{
    adbExec($cfg, ['shell', 'uiautomator', 'dump', '/sdcard/window_dump.xml']);
    $xml = adbExec($cfg, ['exec-out', 'cat', '/sdcard/window_dump.xml']);
    if (trim($xml) === '') {
        $xml = adbExec($cfg, ['shell', 'cat', '/sdcard/window_dump.xml']);
    }
    return [$xml, parseUiNodes($xml)];
}

function allTexts(array $nodes): string
{
    $parts = [];
    foreach ($nodes as $n) {
        $t = trim($n['text'] !== '' ? $n['text'] : $n['content_desc']);
        if ($t !== '') {
            $parts[] = $t;
        }
    }
    return implode(' | ', $parts);
}

function findNodes(array $nodes, array $match): array
{
    $res = [];
    foreach ($nodes as $n) {
        $label = $n['text'] . ' ' . $n['content_desc'];
        if (isset($match['text']) && $n['text'] !== $match['text']) {
            continue;
        }
        if (isset($match['text_contains']) && stripos($label, $match['text_contains']) === false) {
            continue;
        }
        if (isset($match['any_text_contains']) && is_array($match['any_text_contains'])) {
            $hit = false;
            foreach ($match['any_text_contains'] as $needle) {
                if ($needle !== '' && stripos($label, (string)$needle) !== false) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                continue;
            }
        }
        if (isset($match['text_regex']) && !preg_match($match['text_regex'], $n['text'])) {
            continue;
        }
        if (isset($match['class']) && $n['class'] !== $match['class']) {
            continue;
        }
        if (isset($match['resource_id']) && $n['resource_id'] !== $match['resource_id']) {
            continue;
        }
        $res[] = $n;
    }
    return $res;
}

function screenMatches(array $nodes, array $match): bool
{
    if (isset($match['min_edits'])) {
        $edits = findNodes($nodes, ['class' => 'android.widget.EditText']);
        if (count($edits) < (int)$match['min_edits']) {
            return false;
        }
    }
    $screenText = allTexts($nodes);
    if (isset($match['all_text_contains']) && is_array($match['all_text_contains'])) {
        foreach ($match['all_text_contains'] as $needle) {
            if ($needle !== '' && stripos($screenText, (string)$needle) === false) {
                return false;
            }
        }
    }
    if (isset($match['any_text_contains']) && is_array($match['any_text_contains'])) {
        $hit = false;
        foreach ($match['any_text_contains'] as $needle) {
            if ($needle !== '' && stripos($screenText, (string)$needle) !== false) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return false;
        }
    }
    $nodeFilters = array_intersect_key($match, array_flip(['text', 'text_contains', 'text_regex', 'class', 'resource_id']));
    if ($nodeFilters) {
        return !empty(findNodes($nodes, $nodeFilters));
    }
    return isset($match['min_edits']) || isset($match['all_text_contains']) || isset($match['any_text_contains']);
}

function selectNode(array $nodes, array $match, string $stepName, string $serial): array
{
    $found = findNodes($nodes, $match);
    $idx = isset($match['index']) ? (int)$match['index'] : 0;
    if ($idx < 0) {
        $idx += count($found); // negative index counts from the end
    }
    if (!isset($found[$idx])) {
        $desc = json_encode($match, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        throw new RuntimeException(
            "Selector not found at [{$stepName}] ({$desc}). Run: php inspect.php {$serial}"
        );
    }
    return $found[$idx];
}

function parseForegroundApp(string $dumpsys): array
{
    $patterns = [
        '/mCurrentFocus=Window\{[^\s]+\s+u\d+\s+([a-zA-Z0-9._]+)\/([^\s\}]+)/',
        '/mFocusedApp=.*?\s([a-zA-Z0-9._]+)\/([^\s\}]+)/',
        '/ResumedActivity:.*?\s([a-zA-Z0-9._]+)\/([^\s\}]+)/',
    ];
    foreach ($patterns as $pat) {
        if (preg_match($pat, $dumpsys, $m)) {
            return [$m[1], $m[2]];
        }
    }
    return ['', ''];
}

function getForegroundApp(RobotConfig $cfg): array
{
    $out = adbExec($cfg, ['shell', 'dumpsys', 'window']);
    $app = parseForegroundApp($out);
    if ($app[0] === '') {
        $out2 = adbExec($cfg, ['shell', 'dumpsys', 'activity', 'activities']);
        $app = parseForegroundApp($out2);
    }
    return $app;
}

function tapNode(RobotConfig $cfg, array $node): void
{
    if ($node['cx'] === null || $node['cy'] === null) {
        throw new RuntimeException('Element has invalid bounds: ' . ($node['bounds'] ?? ''));
    }
    adbExec($cfg, ['shell', 'input', 'tap', (string)$node['cx'], (string)$node['cy']]);
}

function hideKeyboard(RobotConfig $cfg): void
{
    // KEYCODE_BACK = 4 dismisses soft keyboard without breaking focus.
    adbExec($cfg, ['shell', 'input', 'keyevent', '4']);
}

function clearAndType(RobotConfig $cfg, array $node, string $value): void
{
    tapNode($cfg, $node);
    usleep(250000);
    // Move cursor to end (123) and send backspace (67) enough times to clear existing text.
    $count = max(20, mb_strlen($node['text'] ?? '', 'UTF-8') + 4);
    adbExec($cfg, ['shell', 'input', 'keyevent', '123']);
    $delArgs = array_merge(['shell', 'input', 'keyevent'], array_fill(0, $count, '67'));
    adbExec($cfg, $delArgs);
    if ($value !== '') {
        adbExec($cfg, ['shell', 'input', 'text', escapeAdbInputText($value)]);
    }
    usleep(200000);
    hideKeyboard($cfg);
}

function httpJson(RobotConfig $cfg, string $method, string $path, array $query = [], ?array $body = null, int $timeout = 15): array
{
    $url = $cfg->api . '?path=' . rawurlencode($path);
    foreach ($query as $k => $v) {
        $url .= '&' . rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
    }
    $headers = ["Content-Type: application/json"];
    $opts = [
        'http' => [
            'method' => strtoupper($method),
            'header' => implode("\r\n", $headers),
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
    ];
    if ($body !== null) {
        $opts['http']['content'] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $ctx = stream_context_create($opts);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        throw new RuntimeException("HTTP request failed for {$path}");
    }
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('#HTTP/\S+\s+(\d+)#', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    $data = json_decode($raw, true);
    if ($status >= 400 || !is_array($data)) {
        $detail = is_array($data) && isset($data['detail']) ? $data['detail'] : "HTTP {$status}: {$raw}";
        throw new RuntimeException("API error ({$path}): {$detail}");
    }
    return $data;
}

function agentQuery(RobotConfig $cfg, array $extra = []): array
{
    $q = ['code' => $cfg->code, 'key' => $cfg->key];
    if ($cfg->code === '*' && $cfg->operators) {
        $q['operators'] = implode(',', $cfg->operators);
    }
    return $q + $extra;
}

function sendHeartbeat(RobotConfig $cfg): void
{
    httpJson($cfg, 'POST', '/agent/heartbeat', agentQuery($cfg), []);
}

function reportResult(RobotConfig $cfg, int $taskId, string $status, ?string $note = null, ?float $balance = null): void
{
    $payload = ['recharge_id' => $taskId, 'status' => $status];
    if ($note !== null && $note !== '') {
        $clipped = mb_substr($note, 0, 240, 'UTF-8');
        $payload['operator_ref'] = $clipped;
        $payload['note'] = $clipped;
    }
    if ($balance !== null) {
        $payload['balance'] = $balance;
    }
    httpJson($cfg, 'POST', '/agent/result', agentQuery($cfg), $payload);
}

function captureFailureArtifacts(RobotConfig $cfg, int $taskId, string $step, string $error, ?string $lastXml): string
{
    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $stamp = date('Ymd_His');
    $pngPath = $dir . DIRECTORY_SEPARATOR . "fail-{$taskId}-{$stamp}.png";
    $xmlPath = $dir . DIRECTORY_SEPARATOR . "fail-{$taskId}-{$stamp}.xml";

    try {
        $png = adbExec($cfg, ['exec-out', 'screencap', '-p'], true);
        if (str_starts_with($png, "\x89PNG")) {
            file_put_contents($pngPath, $png);
            logMsg($cfg->serial, "Saved failure screenshot: {$pngPath}");
        } else {
            adbExec($cfg, ['shell', 'screencap', '-p', '/sdcard/lapu_fail.png']);
            adbExec($cfg, ['pull', '/sdcard/lapu_fail.png', $pngPath]);
            logMsg($cfg->serial, "Saved failure screenshot via pull: {$pngPath}");
        }
    } catch (Throwable $e) {
        logMsg($cfg->serial, 'Could not capture screenshot: ' . $e->getMessage());
    }

    try {
        $xml = $lastXml;
        if ($xml === null || trim($xml) === '') {
            [$xml] = dumpUi($cfg);
        }
        file_put_contents($xmlPath, $xml);
        logMsg($cfg->serial, "Saved failure UI dump: {$xmlPath}");
    } catch (Throwable $e) {
        logMsg($cfg->serial, 'Could not capture UI dump: ' . $e->getMessage());
    }

    return "Step [{$step}]: {$error}";
}

function waitForOtp(RobotConfig $cfg, int $taskId, int $timeoutSec = 180): string
{
    logMsg($cfg->serial, "Task #{$taskId}: waiting for live OTP from panel (timeout {$timeoutSec}s)");
    reportResult($cfg, $taskId, 'otp_needed', 'Waiting for OTP');
    $deadline = time() + $timeoutSec;
    while (time() < $deadline) {
        $res = httpJson($cfg, 'GET', '/agent/otp', agentQuery($cfg, ['recharge_id' => $taskId]));
        if (!empty($res['otp'])) {
            logMsg($cfg->serial, "Task #{$taskId}: received OTP from panel");
            return (string)$res['otp'];
        }
        sleep(2);
    }
    throw new RuntimeException('OTP timeout after ' . $timeoutSec . 's');
}

function loadOperatorFlow(string $flowsPath, string $operator, string $kind): array
{
    if (!is_file($flowsPath)) {
        throw new RuntimeException("Flows file not found: {$flowsPath}");
    }
    $data = json_decode((string)file_get_contents($flowsPath), true);
    if (!is_array($data)) {
        throw new RuntimeException("Invalid JSON in flows file: {$flowsPath}");
    }

    $targetKey = strtoupper(trim($operator));
    $entry = null;
    $resolvedOp = $targetKey;
    foreach ($data as $k => $v) {
        if (strtoupper($k) === $targetKey || str_replace(' ', '', strtoupper($k)) === str_replace(' ', '', $targetKey)) {
            $entry = $v;
            $resolvedOp = strtoupper($k);
            break;
        }
    }
    if (!is_array($entry)) {
        throw new RuntimeException("Operator flow not configured in flows.json: {$operator}");
    }
    if (!empty($entry['alias'])) {
        $resolvedOp = strtoupper((string)$entry['alias']);
        $entry = $data[$resolvedOp] ?? null;
        if (!is_array($entry)) {
            throw new RuntimeException("Aliased operator not found in flows.json: {$resolvedOp}");
        }
    }

    $package = (string)($entry['package'] ?? '');
    $flows = $entry['flows'] ?? [];
    if (!is_array($flows) || !isset($flows[$kind]) || !is_array($flows[$kind])) {
        throw new RuntimeException("Flow '{$kind}' not configured for {$resolvedOp} in flows.json");
    }

    $steps = expandFlowIncludes($flows, $flows[$kind], []);
    return [$resolvedOp, $package, $steps];
}

function expandFlowIncludes(array $flows, array $steps, array $seen): array
{
    $out = [];
    foreach ($steps as $s) {
        if (($s['action'] ?? '') === 'include') {
            $sub = (string)($s['flow'] ?? '');
            if ($sub === '' || isset($seen[$sub]) || !isset($flows[$sub])) {
                throw new RuntimeException("Invalid flow include: {$sub}");
            }
            $seen[$sub] = true;
            foreach (expandFlowIncludes($flows, $flows[$sub], $seen) as $subStep) {
                if (($subStep['action'] ?? '') !== 'result') {
                    $out[] = $subStep;
                }
            }
            continue;
        }
        $out[] = $s;
    }
    return $out;
}

function expandTemplate(string $tpl, array $vars, bool $maskSecrets = false): string
{
    return (string)preg_replace_callback('/\{\{(\w+)\}\}/', static function (array $m) use ($vars, $maskSecrets): string {
        $k = $m[1];
        if ($maskSecrets && in_array($k, ['app_password', 'pin', 'otp'], true)) {
            return '****';
        }
        return (string)($vars[$k] ?? '');
    }, $tpl);
}

function isPlaceholderPackage(string $pkg): bool
{
    return $pkg === '' || stripos($pkg, 'REPLACE_WITH_') === 0 || stripos($pkg, 'TODO') === 0;
}

function dismissDialogsIfPresent(RobotConfig $cfg, array $nodes, array $dismissList): bool
{
    foreach ($dismissList as $dRule) {
        if (!empty($dRule['match']) && screenMatches($nodes, $dRule['match'])) {
            logMsg($cfg->serial, 'Dismissing popup dialog on screen');
            $btn = selectNode($nodes, $dRule['click'], 'dismiss_dialog', $cfg->serial);
            tapNode($cfg, $btn);
            sleep(1);
            return true;
        }
    }
    return false;
}

function runSteps(
    RobotConfig $cfg,
    string $operator,
    string $package,
    array $steps,
    array &$vars,
    string &$step,
    ?string &$lastXml,
    array &$nodes,
    bool $dryRun
): ?array {
    $taskId = (int)($vars['id'] ?? 0);

    foreach ($steps as $s) {
        $action = (string)($s['action'] ?? '');
        $step = (string)($s['name'] ?? $action);

        if (!empty($s['when_var']) && empty($vars[$s['when_var']])) {
            if ($dryRun) {
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] skipped (var '{$s['when_var']}' empty)");
            }
            continue;
        }
        if (!empty($s['require_var']) && empty($vars[$s['require_var']]) && !$dryRun) {
            throw new RuntimeException("Required credential '{$s['require_var']}' is empty");
        }

        if ($action === 'start_app') {
            if (isPlaceholderPackage($package)) {
                if (!$dryRun) {
                    throw new RuntimeException(
                        "Package name for {$operator} is not set in flows.json ({$package}). Open the app and run: php inspect.php {$cfg->serial}"
                    );
                }
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] package placeholder '{$package}' -> inspecting currently open screen");
            } elseif ($dryRun) {
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] would launch {$package} and wait " . (int)($s['wait'] ?? 3) . 's');
            } else {
                logMsg($cfg->serial, "Task #{$taskId} [{$step}]: starting {$package}");
                adbExec($cfg, ['shell', 'am', 'force-stop', $package]);
                $act = '';
                try {
                    $resolved = preg_split('/\r?\n/', trim(adbExec($cfg, ['shell', 'cmd', 'package', 'resolve-activity', '--brief', $package]))) ?: [];
                    $last = trim((string)end($resolved));
                    if (str_contains($last, '/')) {
                        $act = $last;
                    }
                } catch (RuntimeException $e) {
                    $act = '';
                }
                if ($act !== '') {
                    adbExec($cfg, ['shell', 'am', 'start', '-n', $act]);
                } else {
                    adbExec($cfg, ['shell', 'monkey', '-p', $package, '-c', 'android.intent.category.LAUNCHER', '1']);
                }
                sleep((int)($s['wait'] ?? 4));
            }
            if (!$nodes) {
                [$lastXml, $nodes] = dumpUi($cfg);
                if ($dryRun) {
                    logMsg($cfg->serial, '[DRY-RUN] Screen texts: ' . (allTexts($nodes) ?: '(none)'));
                }
            }
        } elseif ($action === 'wait') {
            $sec = (int)($s['seconds'] ?? 1);
            if ($dryRun) {
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] would wait {$sec}s");
            } else {
                sleep($sec);
                [$lastXml, $nodes] = dumpUi($cfg);
            }
        } elseif ($action === 'if_exists') {
            $match = $s['match'] ?? [];
            if (!$dryRun) {
                $deadline = time() + (int)($s['timeout'] ?? 2);
                $matched = false;
                do {
                    [$lastXml, $nodes] = dumpUi($cfg);
                    if (screenMatches($nodes, $match)) {
                        $matched = true;
                        break;
                    }
                    if (time() < $deadline) {
                        sleep(1);
                    }
                } while (time() < $deadline);

                if ($matched) {
                    logMsg($cfg->serial, "Task #{$taskId} [{$step}]: matched -> running branch");
                    $res = runSteps($cfg, $operator, $package, $s['then'] ?? [], $vars, $step, $lastXml, $nodes, false);
                    if ($res !== null) {
                        return $res;
                    }
                }
            } else {
                $matched = screenMatches($nodes, $match);
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] if_exists -> " . ($matched ? 'MATCHED on current screen' : 'not on current screen (would skip)'));
                runSteps($cfg, $operator, $package, $s['then'] ?? [], $vars, $step, $lastXml, $nodes, true);
            }
        } elseif ($action === 'wait_for' || $action === 'expect') {
            $match = $s['match'] ?? [];
            if ($dryRun) {
                $matched = screenMatches($nodes, $match);
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] {$action} " . json_encode($match, JSON_UNESCAPED_UNICODE) . ' -> ' . ($matched ? 'MATCHED now' : 'not matched yet (would wait up to ' . (int)($s['timeout'] ?? 10) . 's)'));
                continue;
            }
            $timeout = (int)($s['timeout'] ?? 15);
            $deadline = time() + $timeout;
            $matched = false;
            while (true) {
                [$lastXml, $nodes] = dumpUi($cfg);
                if (!empty($s['dismiss_if']) && dismissDialogsIfPresent($cfg, $nodes, $s['dismiss_if'])) {
                    continue;
                }
                if (screenMatches($nodes, $match)) {
                    $matched = true;
                    break;
                }
                if (time() >= $deadline) {
                    break;
                }
                sleep(2);
            }
            if (!$matched) {
                throw new RuntimeException(
                    "Unknown screen at [{$step}] (expected " . json_encode($match, JSON_UNESCAPED_UNICODE) . "). Run: php inspect.php {$cfg->serial} | Texts: " . mb_substr(allTexts($nodes), 0, 120, 'UTF-8')
                );
            }
            logMsg($cfg->serial, "Task #{$taskId} [{$step}]: screen confirmed");
        } elseif ($action === 'otp') {
            $timeout = (int)($s['timeout'] ?? 180);
            if ($dryRun) {
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] would set task status=otp_needed and wait up to {$timeout}s for panel OTP");
                $vars['otp'] = '123456';
            } else {
                $vars['otp'] = waitForOtp($cfg, $taskId, $timeout);
            }
        } elseif ($action === 'set') {
            $val = expandTemplate((string)($s['value'] ?? ''), $vars, $dryRun);
            if ($dryRun) {
                $found = findNodes($nodes, $s['match'] ?? []);
                $idx = (int)($s['match']['index'] ?? 0);
                $status = isset($found[$idx]) ? 'FOUND ' . $found[$idx]['bounds'] : 'NOT FOUND on current screen';
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] would clear & type '{$val}' into " . json_encode($s['match'], JSON_UNESCAPED_UNICODE) . " ({$status})");
            } else {
                [$lastXml, $nodes] = dumpUi($cfg);
                $el = selectNode($nodes, $s['match'] ?? [], $step, $cfg->serial);
                logMsg($cfg->serial, "Task #{$taskId} [{$step}]: typing field");
                clearAndType($cfg, $el, $val);
            }
        } elseif ($action === 'click') {
            if ($dryRun) {
                $found = findNodes($nodes, $s['match'] ?? []);
                $idx = (int)($s['match']['index'] ?? 0);
                $status = isset($found[$idx]) ? 'FOUND ' . $found[$idx]['bounds'] : 'NOT FOUND on current screen';
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] would tap " . json_encode($s['match'], JSON_UNESCAPED_UNICODE) . " ({$status})");
            } else {
                [$lastXml, $nodes] = dumpUi($cfg);
                $el = selectNode($nodes, $s['match'] ?? [], $step, $cfg->serial);
                logMsg($cfg->serial, "Task #{$taskId} [{$step}]: tapping ({$el['cx']},{$el['cy']})");
                tapNode($cfg, $el);
            }
        } elseif ($action === 'read_balance') {
            $regex = (string)($s['regex'] ?? '/₹\s*([\d.]+)/u');
            if ($dryRun) {
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] would read balance with {$regex}");
            } else {
                [$lastXml, $nodes] = dumpUi($cfg);
                if (preg_match($regex, allTexts($nodes), $m)) {
                    $vars['balance'] = (float)str_replace(',', '', $m[1]);
                }
            }
        } elseif ($action === 'poll_result') {
            if ($dryRun) {
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] would poll result up to " . (int)($s['timeout'] ?? 40) . 's');
                return ['dry_run', null];
            }
            $deadline = time() + (int)($s['timeout'] ?? 40);
            while (time() < $deadline) {
                sleep(2);
                [$lastXml, $nodes] = dumpUi($cfg);
                $txt = strtolower(allTexts($nodes));
                foreach ($s['success_any'] ?? ['success'] as $okWord) {
                    if (str_contains($txt, strtolower((string)$okWord))) {
                        return ['success', $vars['balance'] ?? null];
                    }
                }
                foreach ($s['fail_any'] ?? ['fail'] as $badWord) {
                    if (str_contains($txt, strtolower((string)$badWord))) {
                        return ['failed', $vars['balance'] ?? null];
                    }
                }
            }
            return ['pending', $vars['balance'] ?? null];
        } elseif ($action === 'result') {
            if ($dryRun) {
                logMsg($cfg->serial, "[DRY-RUN] [{$step}] would finish with status=" . (string)($s['status'] ?? 'success'));
                continue;
            }
            return [(string)($s['status'] ?? 'success'), $vars['balance'] ?? null];
        } else {
            throw new RuntimeException("Unknown flow action '{$action}' at step [{$step}]");
        }
    }

    return null;
}

function executeJob(RobotConfig $cfg, array $job, string &$step, ?string &$lastXml, bool $dryRun = false, ?string $dryXmlOverride = null): array
{
    $op = strtoupper((string)($job['operator'] ?? ''));
    if ($op === 'SUN DIRECT' && !$dryRun && $dryXmlOverride === null) {
        return runSunDirectAppiumJob($cfg, $job, $step);
    }
    $kind = strtolower((string)($job['kind'] ?? 'login'));
    [$resolvedOp, $package, $steps] = loadOperatorFlow($cfg->flowsPath, $op, $kind);

    $amt = (float)($job['amount'] ?? 0);
    $vars = [
        'id' => (int)($job['id'] ?? 0),
        'operator' => $resolvedOp,
        'kind' => $kind,
        'lapu_number' => (string)($job['lapu_number'] ?? '9876543210'),
        'app_password' => (string)($job['app_password'] ?? '1234'),
        'pin' => (string)($job['pin'] ?? '1234'),
        'mobile' => (string)($job['mobile'] ?? '9876543210'),
        'amount' => floor($amt) == $amt ? (string)(int)$amt : (string)$amt,
        'balance' => null,
    ];

    $nodes = [];
    if ($dryXmlOverride !== null) {
        $lastXml = $dryXmlOverride;
        $nodes = parseUiNodes($dryXmlOverride);
        logMsg($cfg->serial, '[DRY-RUN] Screen texts: ' . (allTexts($nodes) ?: '(none)'));
    }

    $res = runSteps($cfg, $resolvedOp, $package, $steps, $vars, $step, $lastXml, $nodes, $dryRun);
    return $res ?? [$dryRun ? 'dry_run' : 'success', $vars['balance']];
}

function runSelfTest(): void
{
    $sampleXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
    <hierarchy rotation="0">
      <node index="0" text="Balance ₹ 450.50" resource-id="com.app:id/bal" class="android.widget.TextView" content-desc="" clickable="false" enabled="true" focused="false" bounds="[20,40][320,100]">
        <node index="1" text="SUBMIT" resource-id="com.app:id/btn" class="android.widget.Button" content-desc="" clickable="true" enabled="true" focused="false" bounds="[100,500][300,600]" />
      </node>
    </hierarchy>';

    $nodes = parseUiNodes($sampleXml);
    assert(count($nodes) === 2, 'Expected 2 parsed UI nodes');
    assert($nodes[0]['text'] === 'Balance ₹ 450.50', 'UTF-8 rupee sign must parse cleanly');
    assert($nodes[1]['cx'] === 200 && $nodes[1]['cy'] === 550, 'Bounds center mismatch');
    assert(escapeAdbInputText('ab cd&12') === 'ab%scd\\&12', 'ADB input text escaping mismatch');
    assert(quoteWinArg('hello%sworld') === 'hello%sworld', 'Windows arg quoting must preserve %s');
    assert(quoteWinArg('a b') === '"a b"', 'Windows arg quoting must quote spaces');

    [$pkg, $act] = parseForegroundApp("  mCurrentFocus=Window{1234 u0 com.airtel.mitra/.LoginActivity}\n");
    assert($pkg === 'com.airtel.mitra' && $act === '.LoginActivity', 'Foreground app parser mismatch');

    $flowsPath = __DIR__ . DIRECTORY_SEPARATOR . 'flows.json';
    [$opA, $pkgA, $stepsA] = loadOperatorFlow($flowsPath, 'airtel', 'login');
    assert($opA === 'AIRTEL' && $pkgA === 'com.airtel.agilelabs.retailerapp' && count($stepsA) >= 8, 'AIRTEL login flow check failed');
    [$opABal, , $stepsABal] = loadOperatorFlow($flowsPath, 'airtel', 'balance');
    assert($opABal === 'AIRTEL' && count($stepsABal) >= 5, 'AIRTEL balance flow check failed');
    [$opDth] = loadOperatorFlow($flowsPath, 'airtel dth', 'login');
    assert($opDth === 'AIRTEL', 'AIRTEL DTH alias check failed');
    [$opS, $pkgS, $stepsS] = loadOperatorFlow($flowsPath, 'sun direct', 'balance');
    assert($opS === 'SUN DIRECT' && $pkgS === 'com.sundirect.rbuzz.retailerapp' && count($stepsS) >= 3, 'SUN DIRECT balance flow check failed');

    $mitraOtpXml = '<?xml version="1.0" encoding="UTF-8"?>
    <hierarchy rotation="0">
      <node text="OTP (6 digits)" class="android.widget.EditText" content-desc="" resource-id="" clickable="true" enabled="true" focused="true" bounds="[40,200][500,280]" />
      <node text="password (only 4 numeric digit)" class="android.widget.EditText" content-desc="" resource-id="" clickable="true" enabled="true" focused="false" bounds="[40,300][500,380]" />
      <node text="SUBMIT" class="android.widget.Button" content-desc="" resource-id="" clickable="true" enabled="true" focused="false" bounds="[40,420][500,500]" />
    </hierarchy>';
    $otpNodes = parseUiNodes($mitraOtpXml);
    assert(screenMatches($otpNodes, ['min_edits' => 2, 'all_text_contains' => ['OTP', 'password']]), 'OTP screen field matcher failed');

    $cfg = new RobotConfig();
    $cfg->serial = 'test-serial';
    $cfg->flowsPath = $flowsPath;
    $step = 'init';
    $lastXml = null;
    [$dryStatus] = executeJob($cfg, ['id' => 0, 'operator' => 'airtel', 'kind' => 'login'], $step, $lastXml, true, $mitraOtpXml);
    assert($dryStatus === 'dry_run' || $dryStatus === 'success', 'Dry-run execution failed');

    $sdOk = sdParseResult('Status: TOPUP_SUCCESS Amount: 5 Balance: 2641.40 Txnid: 627672765', 5);
    assert($sdOk !== null && $sdOk['result'] === 'SUCCESS' && $sdOk['txn_id'] === '627672765' && $sdOk['balance'] === '2641.40', 'Sun Direct success parser failed');
    $sdMismatch = sdParseResult('Status: TOPUP_SUCCESS Amount: 10 Balance: 2636.40 Txnid: 999', 5);
    assert($sdMismatch !== null && $sdMismatch['result'] === 'PENDING', 'Sun Direct amount mismatch must stay PENDING');
    assert(sdExtractBalance('Welcome Balance ₹ 2,646.4') === 2646.4, 'Sun Direct balance parser failed');
    assert(sdIsLoggedOut(simplexml_load_string('<h><EditText resource-id="com.sundirect.rbuzz.retailerapp:id/login_tpin"/></h>')), 'Quick-login screen must be detected as logged out');
    assert(!sdIsLoggedOut(simplexml_load_string('<h><TextView text="RECHARGE"/></h>')), 'Home screen must not be detected as logged out');
    $noPopupXml = simplexml_load_string('<h><TextView text="RECHARGE"/></h>');
    assert(sdDismissResultPopup('http://127.0.0.1:4723', 'test', $noPopupXml) === $noPopupXml, 'Popup helper must be a no-op without Status:');
    $infoXml = simplexml_load_string('<h><TextView text="Name" bounds="[40,100][200,140]"/><TextView text="VIJAYAN" bounds="[40,145][200,185]"/><TextView text="SMC No./CR-ID" bounds="[250,100][450,140]"/><TextView text="70495436381" bounds="[250,145][450,185]"/><TextView text="Pack amount" bounds="[40,200][200,240]"/><TextView text="₹ 279" bounds="[40,245][200,285]"/></h>');
    $parsedInfo = sdParseCustomerInfo($infoXml);
    assert($parsedInfo['name'] === 'VIJAYAN' && $parsedInfo['smc'] === '70495436381' && $parsedInfo['pack_amount'] === '₹ 279', 'Sun Direct customer info parser failed');

    $wcCfg = new RobotConfig();
    $wcCfg->code = '*';
    $wcCfg->key = 'k';
    $wcCfg->operators = ['SUN DIRECT'];
    assert(agentQuery($wcCfg) === ['code' => '*', 'key' => 'k', 'operators' => 'SUN DIRECT'], 'Wildcard agentQuery failed');

    echo "robot.php self-test PASS\n";
}

function main(array $argv): int
{
    $cfg = parseConfig($argv);
    if ($cfg->testOnly) {
        runSelfTest();
        return 0;
    }
    if ($cfg->dryRun) {
        if ($cfg->serial === '' || $cfg->dryOperator === '') {
            fwrite(STDERR, "Usage: php robot.php <adb-serial> --dry <operator> [login|balance|recharge]\n");
            return 1;
        }
        $step = 'init';
        $lastXml = null;
        logMsg($cfg->serial, "Starting DRY-RUN for {$cfg->dryOperator} ({$cfg->dryKind}) on ADB {$cfg->serial}");
        executeJob($cfg, ['id' => 0, 'operator' => $cfg->dryOperator, 'kind' => $cfg->dryKind, 'amount' => 10], $step, $lastXml, true);
        logMsg($cfg->serial, 'Dry-run finished (no taps, text input, or API calls were made).');
        return 0;
    }
    if ($cfg->serial === '' || $cfg->code === '' || $cfg->key === '' || ($cfg->code === '*' && !$cfg->operators)) {
        fwrite(STDERR, "Usage: php robot.php <adb-serial> <device-code> <agent-key>\n");
        fwrite(STDERR, "   or: php robot.php <adb-serial> --dry <operator> [kind]\n");
        fwrite(STDERR, "   or configure robot.json (see robot.example.json; code '*' requires operators list)\n");
        return 1;
    }

    logMsg($cfg->serial, "Starting PHP robot for device {$cfg->code} (ADB {$cfg->serial}) -> {$cfg->api}");
    try {
        sendHeartbeat($cfg);
        logMsg($cfg->serial, 'Heartbeat OK (panel sees device online)');
    } catch (Throwable $e) {
        logMsg($cfg->serial, 'Initial heartbeat warning: ' . $e->getMessage());
    }

    while (true) {
        try {
            $resp = httpJson($cfg, 'GET', '/agent/next', agentQuery($cfg));
            $job = $resp['job'] ?? null;
            if (!$job) {
                if ($cfg->once) {
                    logMsg($cfg->serial, 'No pending jobs (--once). Exiting.');
                    return 0;
                }
                sleep(1);
                continue;
            }

            $taskId = (int)$job['id'];
            $step = 'init';
            $lastXml = null;
            logMsg($cfg->serial, "Claimed task #{$taskId} ({$job['operator']} {$job['kind']})");

            try {
                $res = executeJob($cfg, $job, $step, $lastXml);
                [$status, $bal, $note] = [$res[0], $res[1] ?? null, $res[2] ?? null];
                reportResult($cfg, $taskId, $status, $note, $bal);
                logMsg($cfg->serial, "Task #{$taskId} finished: status={$status}" . ($bal !== null ? " balance={$bal}" : '') . ($note ? " ({$note})" : ''));
            } catch (Throwable $e) {
                $note = strtoupper((string)($job['operator'] ?? '')) === 'SUN DIRECT'
                    ? "Step [{$step}]: {$e->getMessage()}"
                    : captureFailureArtifacts($cfg, $taskId, $step, $e->getMessage(), $lastXml);
                logMsg($cfg->serial, "Task #{$taskId} FAILED -> {$note}");
                try {
                    reportResult($cfg, $taskId, 'failed', $note, null);
                } catch (Throwable $reportErr) {
                    logMsg($cfg->serial, 'Failed to report failure to API: ' . $reportErr->getMessage());
                }
            }

            if ($cfg->once) {
                return 0;
            }
        } catch (Throwable $e) {
            logMsg($cfg->serial, 'Poll error: ' . $e->getMessage());
            if ($cfg->once) {
                return 1;
            }
            sleep(5);
        }
    }
}

function sdApi(string $base, string $method, string $path, ?array $body = null)
{
    static $ch = null;
    if ($ch === null) {
        $ch = curl_init();
    }
    curl_reset($ch);
    curl_setopt_array($ch, [
        CURLOPT_URL => $base . $path,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body ?: new stdClass()));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException('Appium not reachable: ' . curl_error($ch));
    }
    $json = json_decode($raw, true);
    if (curl_getinfo($ch, CURLINFO_HTTP_CODE) >= 400) {
        throw new RuntimeException(strtok($json['value']['message'] ?? 'Appium HTTP error', "\n"));
    }
    return $json['value'] ?? null;
}

function sdScreenXml(string $base, string $sid): SimpleXMLElement
{
    $xml = simplexml_load_string((string)sdApi($base, 'GET', "/session/{$sid}/source"));
    if ($xml === false) {
        throw new RuntimeException('Invalid Appium screen XML');
    }
    return $xml;
}

function sdAllText(SimpleXMLElement $xml): string
{
    $parts = [];
    foreach ($xml->xpath('//*') as $n) {
        $t = trim((string)($n['text'] ?: $n['content-desc']));
        if ($t !== '') {
            $parts[] = $t;
        }
    }
    return implode(' ', $parts);
}

function sdExtractBalance(string $allText): ?float
{
    if (!preg_match('/₹\s*([\d,]+(?:\.\d+)?)/u', $allText, $m)) {
        return null;
    }
    return (float)str_replace(',', '', $m[1]);
}

function sdParseResult(string $all, int $amount): ?array
{
    if (!preg_match('/Status:\s*([A-Z_]+)/', $all, $s)) {
        return null;
    }
    preg_match('/Amount:\s*([\d.]+)/', $all, $a);
    preg_match('/Balance:\s*([\d.]+)/', $all, $b);
    preg_match('/Txnid:\s*(\w+)/i', $all, $t);
    $ok = $s[1] === 'TOPUP_SUCCESS' && isset($a[1], $t[1]) && (float)$a[1] === (float)$amount;
    return [
        'result' => $ok ? 'SUCCESS' : 'PENDING',
        'app_status' => $s[1],
        'amount' => $a[1] ?? null,
        'balance' => isset($b[1]) ? rtrim($b[1], '.') : null,
        'txn_id' => $t[1] ?? null,
    ];
}

function sdFind(string $base, string $sid, string $xpath, int $seconds = 15): string
{
    $end = time() + $seconds;
    do {
        try {
            return sdApi($base, 'POST', "/session/{$sid}/element", ['using' => 'xpath', 'value' => $xpath])['element-6066-11e4-a52e-4f735466cecf'];
        } catch (RuntimeException $e) {
            usleep(300000);
        }
    } while (time() < $end);
    throw new RuntimeException("Not found on screen: {$xpath}");
}

function sdEnter(RobotConfig $cfg, string $base, string $sid, string $xpath, string $value): void
{
    $id = sdFind($base, $sid, $xpath);
    sdApi($base, 'POST', "/session/{$sid}/element/{$id}/click", []);
    sdApi($base, 'POST', "/session/{$sid}/element/{$id}/clear", []);
    sdApi($base, 'POST', "/session/{$sid}/element/{$id}/value", ['text' => $value]);
}

function sdHideKeyboard(string $base, string $sid): void
{
    try {
        sdApi($base, 'POST', "/session/{$sid}/appium/device/hide_keyboard", []);
    } catch (RuntimeException $e) {
        // Keyboard was not open.
    }
}

function sdLaunchApp(RobotConfig $cfg, string $base, string $sid, string $pkg): SimpleXMLElement
{
    try {
        sdApi($base, 'POST', "/session/{$sid}/execute/sync", ['script' => 'mobile: activateApp', 'args' => [['appId' => $pkg]]]);
    } catch (RuntimeException $e) {
        adbExec($cfg, ['shell', 'am', 'start', '-n', "{$pkg}/.LoadingPage"]);
    }
    sdFind($base, $sid, '//*[@package="' . $pkg . '"]', 12);
    sleep(2);
    return sdScreenXml($base, $sid);
}

function sdEnsureApp(RobotConfig $cfg, string $base, string $sid, ?SimpleXMLElement $xml = null): SimpleXMLElement
{
    $pkg = 'com.sundirect.rbuzz.retailerapp';
    $xml ??= sdScreenXml($base, $sid);
    if ($xml->xpath('//*[@package="' . $pkg . '"]')) {
        return $xml;
    }
    return sdLaunchApp($cfg, $base, $sid, $pkg);
}

function sdDismissResultPopup(string $base, string $sid, SimpleXMLElement $xml): SimpleXMLElement
{
    $all = sdAllText($xml);
    if (str_contains($all, 'Customer Information')) {
        sdApi($base, 'POST', "/session/{$sid}/back", []);
        sleep(1);
        $xml = sdScreenXml($base, $sid);
        $all = sdAllText($xml);
    }
    if (!str_contains($all, 'Status:')) {
        return $xml;
    }
    $xpClose = '//*[@resource-id="com.sundirect.rbuzz.retailerapp:id/close"]';
    $xpMini = '//*[@resource-id="com.sundirect.rbuzz.retailerapp:id/close_mini"]';
    $xp = $xml->xpath($xpClose) ? $xpClose : ($xml->xpath($xpMini) ? $xpMini : '');
    if ($xp === '') {
        return $xml;
    }
    $btn = sdFind($base, $sid, $xp, 3);
    sdApi($base, 'POST', "/session/{$sid}/element/{$btn}/click", []);
    sleep(1);
    return sdScreenXml($base, $sid);
}

/**
 * Navigate to the Sun Direct SMC/CDSN Recharge tab, recovering from sub-screens or stale popups.
 */
function sdOpenRechargeScreen(RobotConfig $cfg, string $base, string $sid, SimpleXMLElement $xml): SimpleXMLElement
{
    $smcXp = '//*[@text="SMC / CDSN No." or @content-desc="SMC / CDSN No."]';
    $rechXp = '//*[@text="RECHARGE" or @content-desc="RECHARGE"]';
    for ($i = 0; $i < 3 && !$xml->xpath($smcXp) && !$xml->xpath($rechXp) && !sdIsLoggedOut($xml); $i++) {
        sdApi($base, 'POST', "/session/{$sid}/back", []);
        sleep(1);
        $xml = sdDismissResultPopup($base, $sid, sdScreenXml($base, $sid));
    }
    if (!$xml->xpath($smcXp) && !$xml->xpath($rechXp) && !sdIsLoggedOut($xml)) {
        $pkg = 'com.sundirect.rbuzz.retailerapp';
        adbExec($cfg, ['shell', 'am', 'force-stop', $pkg]);
        $xml = sdDismissResultPopup($base, $sid, sdLaunchApp($cfg, $base, $sid, $pkg));
    }
    if ($xml->xpath('//android.widget.EditText[starts-with(@hint,"Smart Card")]')) {
        return $xml;
    }
    if (!$xml->xpath($smcXp)) {
        $rechBtn = sdFind($base, $sid, $rechXp, 5);
        sdApi($base, 'POST', "/session/{$sid}/element/{$rechBtn}/click", []);
        usleep(400000);
    }
    $tab = sdFind($base, $sid, $smcXp);
    sdApi($base, 'POST', "/session/{$sid}/element/{$tab}/click", []);
    usleep(250000);
    return sdScreenXml($base, $sid);
}

function sdIsLoggedOut(SimpleXMLElement $xml): bool
{
    return (bool)$xml->xpath(
        '//android.widget.EditText[@hint="T-pin number"]'
        . ' | //*[@resource-id="com.sundirect.rbuzz.retailerapp:id/login_tpin"]'
        . ' | //*[@resource-id="com.sundirect.rbuzz.retailerapp:id/login_id"]'
    );
}

function sdWaitLoggedIn(string $base, string $sid, int $seconds = 15): array
{
    $deadline = time() + $seconds;
    $xml = sdScreenXml($base, $sid);
    while (time() < $deadline) {
        sleep(1);
        $xml = sdScreenXml($base, $sid);
        if (!sdIsLoggedOut($xml)) {
            return ['success', sdExtractBalance(sdAllText($xml)), 'Logged in'];
        }
    }
    $msgs = [];
    foreach ($xml->xpath('//*') as $n) {
        $t = trim((string)($n['text'] ?: $n['content-desc']));
        if ($t !== '' && !str_ends_with($n->getName(), 'EditText') && $t !== 'LOGIN' && $t !== 'Change User') {
            $msgs[] = $t;
        }
    }
    throw new RuntimeException('Login stayed on login screen' . ($msgs ? ': ' . implode(' | ', array_slice($msgs, 0, 4)) : ''));
}

function sdParseCustomerInfo(SimpleXMLElement $xml): array
{
    $items = [];
    foreach ($xml->xpath('//*') as $n) {
        $t = trim((string)($n['text'] ?: $n['content-desc']));
        $b = $t !== '' ? parseBounds((string)$n['bounds']) : null;
        if ($t !== '' && $b !== null) {
            $items[] = ['text' => $t, 'x' => $b['cx'], 'top' => $b['y1'], 'bottom' => $b['y2']];
        }
    }
    $labels = [
        'name' => 'Name', 'smc' => 'SMC No./CR-ID', 'status' => 'Account Status',
        'box_type' => 'Box Type', 'balance' => 'Current Balance', 'base_pack' => 'Base Pack',
        'pack_amount' => 'Pack amount', 'expiry' => 'Pack Expiry Date', 'lr_amount' => 'LR Amount',
    ];
    return array_map(static function (string $label) use ($items): ?string {
        foreach ($items as $l) {
            if (strcasecmp($l['text'], $label) !== 0) {
                continue;
            }
            $best = null;
            foreach ($items as $v) {
                if ($v['top'] >= $l['bottom'] - 5 && abs($v['x'] - $l['x']) < 120
                    && ($best === null || $v['top'] < $best['top'])) {
                    $best = $v;
                }
            }
            if ($best !== null) {
                return $best['text'];
            }
        }
        return null;
    }, $labels);
}

function sdFetchCustomerInfo(RobotConfig $cfg, string $base, string $sid, SimpleXMLElement $xml, array $job, string &$step): array
{
    $step = 'sd_info';
    $smc = trim((string)($job['mobile'] ?? ''));
    if (!preg_match('/^\d{6,20}$/', $smc)) {
        throw new RuntimeException('Invalid smart card number');
    }
    if (sdIsLoggedOut($xml)) {
        sdPerformLogin($cfg, $base, $sid, $job, $step);
        $xml = sdScreenXml($base, $sid);
    }
    $xml = sdOpenRechargeScreen($cfg, $base, $sid, $xml);

    $inputXp = '//android.widget.EditText[starts-with(@hint,"Smart Card")]';
    $inputs = $xml->xpath($inputXp);
    $inBox = $inputs ? parseBounds((string)$inputs[0]['bounds']) : null;
    if ($inBox === null) {
        throw new RuntimeException('Smart card input box not found');
    }
    $icon = null;
    foreach ($xml->xpath('//android.widget.ImageView') as $img) {
        $ib = parseBounds((string)$img['bounds']);
        if ($ib === null) {
            continue;
        }
        if ($ib['x1'] >= $inBox['x2'] && $ib['cy'] > $inBox['y1'] && $ib['cy'] < $inBox['y2']) {
            $icon = ['x' => $ib['cx'], 'y' => $ib['cy']];
        }
    }
    if ($icon === null) {
        throw new RuntimeException('Info (i) icon not found');
    }

    sdEnter($cfg, $base, $sid, $inputXp, $smc);
    sdHideKeyboard($base, $sid);
    sdApi($base, 'POST', "/session/{$sid}/execute/sync", ['script' => 'mobile: clickGesture', 'args' => [$icon]]);
    sdFind($base, $sid, '//*[@text="Customer Information" or @content-desc="Customer Information"]', 12);

    $info = sdParseCustomerInfo(sdScreenXml($base, $sid));
    if (($info['smc'] ?? null) !== $smc) {
        throw new RuntimeException('Popup smart card number does not match request');
    }
    sdApi($base, 'POST', "/session/{$sid}/back", []);

    // Keep JSON <= 240 bytes so reportResult() never truncates it.
    if (isset($info['base_pack']) && mb_strlen($info['base_pack'], 'UTF-8') > 60) {
        $info['base_pack'] = mb_substr($info['base_pack'], 0, 57, 'UTF-8') . '...';
    }
    if (isset($info['name']) && mb_strlen($info['name'], 'UTF-8') > 35) {
        $info['name'] = mb_substr($info['name'], 0, 32, 'UTF-8') . '...';
    }
    $json = json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return ['success', null, $json ?: '{}'];
}

function sdPerformLogin(RobotConfig $cfg, string $base, string $sid, array $job, string &$step): array
{
    $step = 'sd_login';
    $xml = sdScreenXml($base, $sid);
    $all = sdAllText($xml);
    if (!sdIsLoggedOut($xml) && (str_contains($all, 'RECHARGE') || str_contains($all, 'SMC / CDSN No.'))) {
        return ['success', sdExtractBalance($all), 'Already logged in'];
    }
    $tpin = (string)($job['app_password'] !== '' ? $job['app_password'] : ($job['pin'] ?? ''));
    if (empty($job['lapu_number']) || $tpin === '') {
        throw new RuntimeException('Missing Sun Direct mobile or T-pin');
    }

    // Handle quick T-PIN unlock screen ("Login as: <mobile>") before falling back to full login.
    $quickPin = $xml->xpath('//*[@resource-id="com.sundirect.rbuzz.retailerapp:id/login_tpin"]');
    if ($quickPin) {
        $idNodes = $xml->xpath('//*[@resource-id="com.sundirect.rbuzz.retailerapp:id/login_id"]');
        $loginAs = $idNodes ? (string)($idNodes[0]['text'] ?: $idNodes[0]['content-desc']) : '';
        if (str_contains($loginAs, (string)$job['lapu_number'])) {
            sdEnter($cfg, $base, $sid, '//*[@resource-id="com.sundirect.rbuzz.retailerapp:id/login_tpin"]', $tpin);
            sdHideKeyboard($base, $sid);
            return sdWaitLoggedIn($base, $sid);
        }
        $chg = sdFind($base, $sid, '//*[@resource-id="com.sundirect.rbuzz.retailerapp:id/change_user"]', 5);
        sdApi($base, 'POST', "/session/{$sid}/element/{$chg}/click", []);
        sleep(1);
    }

    sdEnter($cfg, $base, $sid, '//android.widget.EditText[@hint="Mobile Number"]', (string)$job['lapu_number']);
    sdEnter($cfg, $base, $sid, '//android.widget.EditText[@hint="T-pin number"]', $tpin);
    sdHideKeyboard($base, $sid);
    $login = sdFind($base, $sid, '//*[@text="LOGIN" or @content-desc="LOGIN"]');
    sdApi($base, 'POST', "/session/{$sid}/element/{$login}/click", []); // once, no retry
    return sdWaitLoggedIn($base, $sid);
}

function sdAcquireSession(RobotConfig $cfg, string $base, bool $reset = false): array
{
    static $cachedSid = null;
    if ($reset && $cachedSid !== null) {
        try {
            sdApi($base, 'DELETE', "/session/{$cachedSid}");
        } catch (RuntimeException $e) {
            // Already closed.
        }
        $cachedSid = null;
    }
    if ($cachedSid !== null) {
        try {
            $xml = sdScreenXml($base, $cachedSid);
            return [$cachedSid, $xml];
        } catch (RuntimeException $e) {
            $cachedSid = null;
        }
    }
    $cachedSid = sdApi($base, 'POST', '/session', ['capabilities' => ['alwaysMatch' => [
        'platformName' => 'Android',
        'appium:automationName' => 'UiAutomator2',
        'appium:udid' => $cfg->serial,
        'appium:noReset' => true,
        'appium:settings[waitForIdleTimeout]' => 0,
    ]]])['sessionId'];
    return [$cachedSid, null];
}

function runSunDirectAppiumJob(RobotConfig $cfg, array $job, string &$step): array
{
    $base = rtrim(getenv('LAPU_APPIUM_URL') ?: 'http://127.0.0.1:4723', '/');
    $kind = strtolower((string)($job['kind'] ?? 'login'));
    $sid = null;
    $journal = null;
    $submitted = false;

    try {
        $step = 'sd_session';
        [$sid, $cachedXml] = sdAcquireSession($cfg, $base);

        $xml = sdDismissResultPopup($base, $sid, sdEnsureApp($cfg, $base, $sid, $cachedXml));
        if ($kind === 'login') {
            return sdPerformLogin($cfg, $base, $sid, $job, $step);
        }
        if ($kind === 'balance') {
            $step = 'sd_balance';
            if (sdIsLoggedOut($xml)) {
                sdPerformLogin($cfg, $base, $sid, $job, $step);
                $xml = sdScreenXml($base, $sid);
            }
            $bal = sdExtractBalance(sdAllText($xml));
            if ($bal === null) {
                throw new RuntimeException('Balance not visible on screen');
            }
            return ['success', $bal, "Balance: {$bal}"];
        }
        if ($kind === 'info') {
            return sdFetchCustomerInfo($cfg, $base, $sid, $xml, $job, $step);
        }
        if ($kind !== 'recharge') {
            throw new RuntimeException("Unsupported Sun Direct task kind: {$kind}");
        }

        $step = 'sd_validate';
        $smc = trim((string)($job['mobile'] ?? ''));
        $amt = (float)($job['amount'] ?? 0);
        $maxAmt = (int)(getenv('LAPU_SD_MAX_AMOUNT') ?: 500); // shortcut: capped at 500 by default like sd_recharge.php
        if (!preg_match('/^\d{11}$/', $smc) || floor($amt) != $amt || $amt < 1 || $amt > $maxAmt) {
            throw new RuntimeException("Invalid smart card or amount (1..{$maxAmt})");
        }
        $amount = (int)$amt;

        $logDir = __DIR__ . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        $journal = fopen($logDir . DIRECTORY_SEPARATOR . 'sd_recharge.log', 'c+');
        if ($journal === false || !flock($journal, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Cannot lock logs/sd_recharge.log');
        }
        $key = hash('sha256', "{$smc}|{$amount}");
        while (($line = fgets($journal)) !== false) {
            $row = json_decode($line, true);
            if (($row['key'] ?? '') === $key && time() - (int)($row['time'] ?? 0) < 600) {
                throw new RuntimeException('BLOCKED: same card and amount submitted within 600s');
            }
        }
        $record = static function (array $row) use ($journal): void {
            fseek($journal, 0, SEEK_END);
            if (fwrite($journal, json_encode($row + ['time' => time()]) . "\n") === false || !fflush($journal)) {
                throw new RuntimeException('Cannot write sd_recharge.log');
            }
        };

        $all = sdAllText($xml);
        if (sdIsLoggedOut($xml)) {
            throw new RuntimeException('Sun Direct app is logged out; run Login first');
        }
        if (str_contains($all, 'Status:')) {
            throw new RuntimeException('An old result popup is open on the phone. Close it first.');
        }
        $step = 'sd_fill';
        sdOpenRechargeScreen($cfg, $base, $sid, $xml);
        sdEnter($cfg, $base, $sid, '//android.widget.EditText[starts-with(@hint,"Smart Card")]', $smc);
        sdEnter($cfg, $base, $sid, '//android.widget.EditText[@hint="Amount"]', (string)$amount);
        sdHideKeyboard($base, $sid);
        usleep(300000);

        $xml = sdScreenXml($base, $sid);
        $values = array_map(fn ($n) => trim((string)$n['text']), $xml->xpath('//android.widget.EditText'));
        if ($values !== [$smc, (string)$amount]) {
            throw new RuntimeException('Form values do not match: ' . implode(' | ', $values));
        }
        $before = sdExtractBalance(sdAllText($xml));
        if ($before === null || $before < $amount) {
            throw new RuntimeException('Low or unreadable balance: ' . ($before ?? 'none'));
        }

        $step = 'sd_submit';
        $button = sdFind($base, $sid, '//*[@text="SUBMIT" or @content-desc="SUBMIT"]');
        $record(['key' => $key, 'card_end' => substr($smc, -4), 'amount' => $amount, 'result' => 'SUBMITTING']);
        $submitted = true;
        sdApi($base, 'POST', "/session/{$sid}/element/{$button}/click", []); // once, never retried

        $res = null;
        $end = time() + 60;
        while ($res === null && time() < $end) {
            usleep(500000);
            $res = sdParseResult(sdAllText(sdScreenXml($base, $sid)), $amount);
        }
        $res ??= ['result' => 'PENDING', 'app_status' => 'NO_RESULT_SEEN'];
        $record(['key' => $key, 'card_end' => substr($smc, -4)] + $res);

        if ($res['result'] === 'SUCCESS') {
            try {
                sdDismissResultPopup($base, $sid, sdScreenXml($base, $sid));
            } catch (RuntimeException $e) {
                // Already recorded success; keep result even if popup close fails.
            }
            $bal = isset($res['balance']) ? (float)$res['balance'] : null;
            return ['success', $bal, "TOPUP_SUCCESS Txnid:{$res['txn_id']}"];
        }
        return ['verify', null, 'PENDING (check app history, do NOT retry): ' . ($res['app_status'] ?? 'UNKNOWN')];
    } catch (RuntimeException $e) {
        sdAcquireSession($cfg, $base, true);
        if ($submitted) {
            return ['verify', null, 'PENDING (check app history, do NOT retry): ' . $e->getMessage()];
        }
        throw $e;
    } finally {
        if ($journal !== null && $journal !== false) {
            flock($journal, LOCK_UN);
            fclose($journal);
        }
    }
}

if (!defined('LAPU_ROBOT_LIB')) {
    exit(main($argv));
}
