<?php
// Reads Customer Information through the (i) icon. Never taps SUBMIT.
// Usage: php sd_customer_info.php <smart-card-no>

const BASE = 'http://127.0.0.1:4723';
const UDID = '10BF1806Z4005XE';
const ELEMENT_KEY = 'element-6066-11e4-a52e-4f735466cecf';

function api(string $method, string $path, ?array $body = null)
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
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
        throw new RuntimeException(strtok($json['value']['message'] ?? 'HTTP error', "\n"));
    }
    return $json['value'] ?? null;
}

function find(string $sid, string $xpath): string
{
    $end = time() + 10;
    do {
        try {
            return api('POST', "/session/$sid/element", ['using' => 'xpath', 'value' => $xpath])[ELEMENT_KEY];
        } catch (RuntimeException $e) {
            sleep(1);
        }
    } while (time() < $end);

    throw new RuntimeException("Not found on screen: $xpath");
}

function source(string $sid): SimpleXMLElement
{
    $xml = simplexml_load_string((string) api('GET', "/session/$sid/source"));
    if ($xml === false) {
        throw new RuntimeException('Invalid screen XML');
    }
    return $xml;
}

function box(SimpleXMLElement $node): array
{
    preg_match_all('/\d+/', (string) $node['bounds'], $m);
    return array_map('intval', $m[0]) + [0, 0, 0, 0];
}

function texts(SimpleXMLElement $xml): array
{
    $out = [];
    foreach ($xml->xpath('//*') as $n) {
        $t = trim((string) ($n['text'] ?: $n['content-desc']));
        if ($t !== '') {
            [$x1, $y1, $x2, $y2] = box($n);
            $out[] = ['text' => $t, 'x' => ($x1 + $x2) / 2, 'top' => $y1, 'bottom' => $y2];
        }
    }
    return $out;
}

// The popup shows each value directly under its label.
function valueBelow(array $items, string $label): ?string
{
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
}

function parseInfo(array $items): array
{
    $labels = [
        'name' => 'Name', 'smc' => 'SMC No./CR-ID', 'status' => 'Account Status',
        'box_type' => 'Box Type', 'balance' => 'Current Balance', 'base_pack' => 'Base Pack',
        'pack_amount' => 'Pack amount', 'expiry' => 'Pack Expiry Date', 'lr_amount' => 'LR Amount',
    ];
    return array_map(fn ($label) => valueBelow($items, $label), $labels);
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$smc = $argv[1] ?? '';
if (!preg_match('/^\d{6,20}$/', $smc)) {
    exit("Usage: php sd_customer_info.php <smart-card-no>\n");
}

$sid = null;
try {
    $sid = api('POST', '/session', ['capabilities' => ['alwaysMatch' => [
        'platformName' => 'Android',
        'appium:automationName' => 'UiAutomator2',
        'appium:udid' => UDID,
        'appium:noReset' => true,
        'appium:settings[waitForIdleTimeout]' => 0,
    ]]])['sessionId'];

    $tab = find($sid, '//*[@text="SMC / CDSN No." or @content-desc="SMC / CDSN No."]');
    api('POST', "/session/$sid/element/$tab/click", []);
    sleep(1);

    $input = '//android.widget.EditText[starts-with(@hint,"Smart Card")]';
    $id = find($sid, $input);
    api('POST', "/session/$sid/element/$id/click", []);
    api('POST', "/session/$sid/element/$id/clear", []);
    api('POST', "/session/$sid/element/$id/value", ['text' => $smc]);
    try {
        api('POST', "/session/$sid/appium/device/hide_keyboard", []);
    } catch (RuntimeException $e) {
        // Keyboard was not open.
    }
    sleep(1);

    // The (i) icon is the image on the same row, to the right of the input.
    $xml = source($sid);
    $inputs = $xml->xpath($input);
    if (!$inputs) {
        throw new RuntimeException('Smart card box disappeared');
    }
    [, $top, $right, $bottom] = box($inputs[0]);
    $icon = null;
    foreach ($xml->xpath('//android.widget.ImageView') as $img) {
        [$x1, $y1, $x2, $y2] = box($img);
        $cy = ($y1 + $y2) / 2;
        if ($x1 >= $right && $cy > $top && $cy < $bottom) {
            $icon = ['x' => intdiv($x1 + $x2, 2), 'y' => intdiv($y1 + $y2, 2)];
        }
    }
    if ($icon === null) {
        throw new RuntimeException('Info (i) icon not found');
    }
    api('POST', "/session/$sid/execute/sync", ['script' => 'mobile: clickGesture', 'args' => [$icon]]);

    find($sid, '//*[@text="Customer Information" or @content-desc="Customer Information"]');
    sleep(1);

    $items = texts(source($sid));
    $info = parseInfo($items);

    // Never report another customer's details.
    if ($info['smc'] !== $smc) {
        echo "--- Raw popup texts ---\n", implode("\n", array_column($items, 'text')), "\n";
        throw new RuntimeException('Popup smart card number does not match the request');
    }

    echo json_encode($info, JSON_PRETTY_PRINT), "\n";
    api('POST', "/session/$sid/back", []);
} catch (RuntimeException $e) {
    echo 'FAILED: ', $e->getMessage(), "\n";
} finally {
    if ($sid !== null) {
        try {
            api('DELETE', "/session/$sid");
        } catch (RuntimeException $e) {
            // Session already closed.
        }
    }
}
