<?php
// Prints the current app screen through Appium. Read only: taps and types nothing.

const BASE = 'http://127.0.0.1:4723';
const UDID = '10BF1806Z4005XE';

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
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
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

// Hide long digit runs (mobile, smart card) and rupee amounts before printing.
function mask(string $s): string
{
    $s = preg_replace('/\d{6,}/', 'XXXXXX', $s);
    return $s;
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

    $xml = simplexml_load_string((string) api('GET', "/session/$sid/source"));
    if ($xml === false) {
        throw new RuntimeException('Invalid screen XML');
    }

    foreach ($xml->xpath('//*') as $n) {
        $class = $n->getName();
        $label = trim((string) ($n['text'] ?: $n['content-desc']));
        $clickable = (string) $n['clickable'] === 'true';

        if (str_ends_with($class, 'EditText')) {
            echo 'INPUT  hint="', mask((string) $n['hint']), '" bounds=', $n['bounds'], "\n";
        } elseif ($label !== '') {
            echo $clickable ? 'BUTTON ' : 'TEXT   ', mask($label), ' ', $n['bounds'], "\n";
        } elseif ($clickable) {
            echo 'TAP    ', $class, ' ', $n['bounds'], "\n";
        }
    }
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
