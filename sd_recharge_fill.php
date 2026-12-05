<?php
// Fills the Recharge form (SMC tab). It NEVER taps SUBMIT.
// Usage: php sd_recharge_fill.php <smart-card-no> [amount]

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

function type(string $sid, string $hint, string $value): void
{
    $id = find($sid, '//android.widget.EditText[@hint="' . $hint . '"]');
    api('POST', "/session/$sid/element/$id/click", []);
    api('POST', "/session/$sid/element/$id/clear", []);
    api('POST', "/session/$sid/element/$id/value", ['text' => $value]);
}

[$smc, $amount] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!preg_match('/^\d{6,20}$/', $smc) || ($amount !== '' && !preg_match('/^\d{1,5}$/', $amount))) {
    exit("Usage: php sd_recharge_fill.php <smart-card-no> [amount]\n");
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

    type($sid, 'Smart Card / CDSN No.', $smc);
    if ($amount !== '') {
        type($sid, 'Amount', $amount);
    }

    echo "Form filled. SUBMIT not tapped. Check the phone.\n";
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