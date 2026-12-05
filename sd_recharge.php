<?php
// Sun Direct top-up. Without --confirm it only fills and checks the form.
// Usage: php sd_recharge.php <smc> <amount> [--confirm]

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

const MAX_AMOUNT = 500;      // raise only if the customer asks
const REPEAT_GUARD = 600;    // seconds: same card + amount is blocked

// SUCCESS only on an exact success message for the same amount. Anything else is PENDING.
function parseResult(string $all, int $amount): ?array
{
    if (!preg_match('/Status:\s*([A-Z_]+)/', $all, $s)) {
        return null;
    }
    preg_match('/Amount:\s*([\d.]+)/', $all, $a);
    preg_match('/Balance:\s*([\d.]+)/', $all, $b);
    preg_match('/Txnid:\s*(\w+)/i', $all, $t);
    $ok = $s[1] === 'TOPUP_SUCCESS' && isset($a[1], $t[1]) && (float) $a[1] === (float) $amount;

    return [
        'result' => $ok ? 'SUCCESS' : 'PENDING',
        'app_status' => $s[1],
        'amount' => $a[1] ?? null,
        'balance' => isset($b[1]) ? rtrim($b[1], '.') : null,
        'txn_id' => $t[1] ?? null,
    ];
}

function allText(string $sid): string
{
    return implode(' ', array_column(texts(source($sid)), 'text'));
}

function enter(string $sid, string $xpath, string $value): void
{
    $id = find($sid, $xpath);
    api('POST', "/session/$sid/element/$id/click", []);
    api('POST', "/session/$sid/element/$id/clear", []);
    api('POST', "/session/$sid/element/$id/value", ['text' => $value]);
}

function hideKeyboard(string $sid): void
{
    try {
        api('POST', "/session/$sid/appium/device/hide_keyboard", []);
    } catch (RuntimeException $e) {
        // Keyboard was not open.
    }
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$smc = $argv[1] ?? '';
$amountArg = $argv[2] ?? '';
$confirm = ($argv[3] ?? '') === '--confirm';
if (!preg_match('/^\d{11}$/', $smc) || !preg_match('/^[1-9]\d{0,4}$/', $amountArg) || (int) $amountArg > MAX_AMOUNT) {
    exit("Usage: php sd_recharge.php <11-digit-smc> <amount up to " . MAX_AMOUNT . "> [--confirm]\n");
}
$amount = (int) $amountArg;

// One recharge at a time. The journal stores a hash, not the card number.
$journal = fopen(__DIR__ . '/logs/sd_recharge.log', 'c+');
if ($journal === false || !flock($journal, LOCK_EX | LOCK_NB)) {
    exit("Cannot lock logs/sd_recharge.log (not writable, or another recharge is running).\n");
}
$key = hash('sha256', "$smc|$amount");
while (($line = fgets($journal)) !== false) {
    $row = json_decode($line, true);
    if ($confirm && ($row['key'] ?? '') === $key && time() - $row['time'] < REPEAT_GUARD) {
        exit("BLOCKED: same card and amount was submitted recently. Check the app history.\n");
    }
}

function record($journal, array $row): void
{
    fseek($journal, 0, SEEK_END);
    if (fwrite($journal, json_encode($row + ['time' => time()]) . "\n") === false || !fflush($journal)) {
        throw new RuntimeException('Cannot write the journal');
    }
}

$sid = null;
$submitted = false;
try {
    $sid = api('POST', '/session', ['capabilities' => ['alwaysMatch' => [
        'platformName' => 'Android',
        'appium:automationName' => 'UiAutomator2',
        'appium:udid' => UDID,
        'appium:noReset' => true,
        'appium:settings[waitForIdleTimeout]' => 0,
    ]]])['sessionId'];

    $tab = find($sid, '//*[@text="SMC / CDSN No." or @content-desc="SMC / CDSN No."]');
    if (str_contains(allText($sid), 'Status:')) {
        throw new RuntimeException('An old result popup is open. Close it first.');
    }
    api('POST', "/session/$sid/element/$tab/click", []);
    sleep(1);

    enter($sid, '//android.widget.EditText[starts-with(@hint,"Smart Card")]', $smc);
    enter($sid, '//android.widget.EditText[@hint="Amount"]', (string) $amount);
    hideKeyboard($sid);
    sleep(1);

    // Read the boxes back before spending money.
    $values = array_map(fn ($n) => trim((string) $n['text']), source($sid)->xpath('//android.widget.EditText'));
    if ($values !== [$smc, (string) $amount]) {
        throw new RuntimeException('Form values do not match: ' . implode(' | ', $values));
    }

    if (!preg_match('/₹\s*([\d,]+(?:\.\d+)?)/u', allText($sid), $m)) {
        throw new RuntimeException('Cannot read the balance');
    }
    $before = (float) str_replace(',', '', $m[1]);
    if ($before < $amount) {
        throw new RuntimeException("Low balance: $before");
    }

    $button = find($sid, '//*[@text="SUBMIT" or @content-desc="SUBMIT"]');
    if (!$confirm) {
        echo "DRY RUN OK. Balance $before. SUBMIT not tapped.\n";
    } else {
        record($journal, ['key' => $key, 'card_end' => substr($smc, -4), 'amount' => $amount, 'result' => 'SUBMITTING']);
        $submitted = true;
        api('POST', "/session/$sid/element/$button/click", []);   // once, never retried

        $result = null;
        $end = time() + 60;
        while ($result === null && time() < $end) {
            sleep(1);
            $result = parseResult(allText($sid), $amount);
        }
        $result ??= ['result' => 'PENDING', 'app_status' => 'NO_RESULT_SEEN'];
        record($journal, ['key' => $key, 'card_end' => substr($smc, -4)] + $result);
        echo json_encode($result, JSON_PRETTY_PRINT), "\n";
    }
} catch (RuntimeException $e) {
    // After SUBMIT an error does not mean the recharge failed.
    echo $submitted ? 'PENDING (check app history, do NOT retry): ' : 'NOT SUBMITTED: ', $e->getMessage(), "\n";
} finally {
    if ($sid !== null) {
        try {
            api('DELETE', "/session/$sid");
        } catch (RuntimeException $e) {
            // Session already closed.
        }
    }
}
