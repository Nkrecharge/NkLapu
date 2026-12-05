<?php
// Sun Direct retailer app: login test through Appium. No recharge actions.
// Needs: Appium on 127.0.0.1:4723, app open on its login screen.
// Env: SD_MOBILE, SD_TPIN

const BASE = 'http://127.0.0.1:4723';
const UDID = '10BF1806Z4005XE';
const PKG = 'com.sundirect.rbuzz.retailerapp';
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
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $json = json_decode($raw, true);
    if ($status >= 400) {
        // Only the short message: never print request bodies (T-pin).
        $msg = $json['value']['message'] ?? "HTTP $status";
        throw new RuntimeException(strtok($msg, "\n"));
    }
    return $json['value'] ?? null;
}

function screen(string $sid): SimpleXMLElement
{
    $xml = simplexml_load_string((string) api('GET', "/session/$sid/source"));
    if ($xml === false) {
        throw new RuntimeException('Invalid screen XML');
    }
    return $xml;
}

function find(string $sid, string $xpath, int $seconds = 20): string
{
    $end = time() + $seconds;
    do {
        try {
            $el = api('POST', "/session/$sid/element", ['using' => 'xpath', 'value' => $xpath]);
            return $el[ELEMENT_KEY];
        } catch (RuntimeException $e) {
            sleep(1);
        }
    } while (time() < $end);

    throw new RuntimeException("Element not found: $xpath");
}

function type(string $sid, string $xpath, string $value): void
{
    $id = find($sid, $xpath);
    api('POST', "/session/$sid/element/$id/click", []);
    api('POST', "/session/$sid/element/$id/clear", []);
    api('POST', "/session/$sid/element/$id/value", ['text' => $value]);
}

$mobile = (string) getenv('SD_MOBILE');
$tpin = (string) getenv('SD_TPIN');
if ($mobile === '' || $tpin === '') {
    exit("Set SD_MOBILE and SD_TPIN first.\n");
}

$sid = null;
try {
    $session = api('POST', '/session', ['capabilities' => ['alwaysMatch' => [
        'platformName' => 'Android',
        'appium:automationName' => 'UiAutomator2',
        'appium:udid' => UDID,
        'appium:noReset' => true,
        'appium:settings[waitForIdleTimeout]' => 0,
    ]]]);
    $sid = $session['sessionId'];

    find($sid, '//*[@package="' . PKG . '"]');
    echo "1. App found\n";

    type($sid, '//android.widget.EditText[@hint="Mobile Number"]', $mobile);
    echo "2. Mobile number typed\n";

    type($sid, '//android.widget.EditText[@hint="T-pin number"]', $tpin);
    echo "3. T-pin typed\n";

    try {
        api('POST', "/session/$sid/appium/device/hide_keyboard", []);
    } catch (RuntimeException $e) {
        // Keyboard was not open.
    }

    // Default: type only. Pass --login to tap LOGIN.
    if (!in_array('--login', $argv, true)) {
        echo "Typed only. LOGIN not tapped. Check the phone.\n";
        return;
    }

    $login = find($sid, '//*[@text="LOGIN" or @content-desc="LOGIN"]');
    api('POST', "/session/$sid/element/$login/click", []);
    echo "4. LOGIN tapped (once, no retry)\n";

    sleep(10);

    $xml = screen($sid);
    $stillLogin = count($xml->xpath('//android.widget.EditText[@hint="T-pin number"]')) > 0;
    echo $stillLogin
        ? "5. Still on login screen: check the message below\n"
        : "5. Login screen is gone\n";

    echo "--- Screen texts ---\n";
    foreach ($xml->xpath('//*') as $node) {
        $text = trim((string) ($node['text'] ?: $node['content-desc']));
        // Do not echo typed input values.
        if ($text !== '' && $node->getName() !== 'android.widget.EditText') {
            echo $text, "\n";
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