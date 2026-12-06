<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

function apiLogContext(?string $operator = null, ?int $taskId = null, ?int $userId = null, ?int $durationMs = null, $responseOverride = null): void
{
    if (!isset($GLOBALS['_api_log']) || !is_array($GLOBALS['_api_log'])) {
        return;
    }
    if ($operator !== null && $operator !== '') {
        $GLOBALS['_api_log']['operator'] = strtoupper(trim($operator));
    }
    if ($taskId !== null && $taskId > 0) {
        $GLOBALS['_api_log']['task_id'] = $taskId;
    }
    if ($userId !== null && $userId > 0) {
        $GLOBALS['_api_log']['user_id'] = $userId;
    }
    if ($durationMs !== null && $durationMs >= 0) {
        $GLOBALS['_api_log']['duration_ms'] = $durationMs;
    }
    if ($responseOverride !== null) {
        $GLOBALS['_api_log']['res_override'] = $responseOverride;
    }
}

function maskLogValue($value)
{
    if (!is_array($value)) {
        return $value;
    }
    $secretKeys = ['password', 'app_password', 'pin', 'token', 'otp', 'key', 'agent_key'];
    $out = [];
    foreach ($value as $k => $v) {
        if (is_string($k) && in_array(strtolower($k), $secretKeys, true)) {
            $out[$k] = '***';
        } else {
            $out[$k] = maskLogValue($v);
        }
    }
    return $out;
}

function writeApiLog($responseData, int $status): void
{
    $ctx = $GLOBALS['_api_log'] ?? null;
    if (!is_array($ctx)) {
        return;
    }
    $method = (string)($ctx['method'] ?? 'GET');
    $path = (string)($ctx['path'] ?? '');
    // Skip high-frequency polling reads & heartbeats unless they fail.
    if ($status < 400 && ($path === '/agent/heartbeat' || $method === 'GET')) {
        return;
    }
    $reqJson = json_encode(maskLogValue($ctx['req'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $resPayload = array_key_exists('res_override', $ctx) ? $ctx['res_override'] : $responseData;
    $resJson = json_encode(maskLogValue($resPayload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $fullPath = (string)($ctx['full_path'] ?? $path);
    $params = [
        'user_id' => $ctx['user_id'] ?? null,
        'operator' => $ctx['operator'] ?? null,
        'task_id' => $ctx['task_id'] ?? null,
        'method' => substr($method, 0, 10),
        'path' => substr($fullPath, 0, 120),
        'status_code' => $status,
        'request_body' => $reqJson !== false ? mb_substr($reqJson, 0, 4000, 'UTF-8') : null,
        'response_body' => $resJson !== false ? mb_substr($resJson, 0, 4000, 'UTF-8') : null,
        'duration_ms' => $ctx['duration_ms'] ?? max(0, (int)round((microtime(true) - ($ctx['start'] ?? microtime(true))) * 1000)),
    ];
    $sql = 'INSERT INTO api_logs (user_id, operator, task_id, method, path, status_code, request_body, response_body, duration_ms)
            VALUES (:user_id, :operator, :task_id, :method, :path, :status_code, :request_body, :response_body, :duration_ms)';
    try {
        executeSql($sql, $params);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') {
            return;
        }
        try {
            database()->exec(
                'CREATE TABLE IF NOT EXISTS api_logs (
                  id BIGINT AUTO_INCREMENT PRIMARY KEY,
                  user_id INT NULL,
                  operator VARCHAR(60) NULL,
                  task_id INT NULL,
                  method VARCHAR(10) NOT NULL,
                  path VARCHAR(120) NOT NULL,
                  status_code INT NOT NULL,
                  request_body TEXT NULL,
                  response_body TEXT NULL,
                  duration_ms INT NOT NULL DEFAULT 0,
                  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  INDEX idx_api_logs_operator_time (operator, id),
                  INDEX idx_api_logs_task (task_id),
                  INDEX idx_api_logs_status (status_code, id)
                ) ENGINE=InnoDB'
            );
            executeSql($sql, $params);
        } catch (Throwable $ignored) {
        }
    } catch (Throwable $ignored) {
    }
}

function respond($data, int $status = 200): void
{
    writeApiLog($data, $status);
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400): void
{
    respond(['detail' => $message], $status);
}

function database(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $name = getenv('DB_NAME') ?: 'lapu';
    $user = getenv('DB_USER') ?: 'root';
    $pass = getenv('DB_PASSWORD') ?: '';
    $pdo = new PDO(
        "mysql:host={$host};dbname={$name};charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    return $pdo;
}

function queryAll(string $sql, array $params = []): array
{
    $stmt = database()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function queryOne(string $sql, array $params = []): ?array
{
    $stmt = database()->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function executeSql(string $sql, array $params = []): int
{
    $stmt = database()->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

function jsonBody(): array
{
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function requiredString(array $data, string $key): string
{
    $value = $data[$key] ?? null;
    if (!is_string($value) || trim($value) === '') {
        fail(ucfirst(str_replace('_', ' ', $key)) . ' is required');
    }
    return trim($value);
}

function authUser(): array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        $header = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }
    $token = preg_replace('/^Bearer\s+/i', '', trim($header));
    if ($token === '') {
        fail('Login required', 401);
    }
    $user = queryOne('SELECT * FROM users WHERE token = :token', ['token' => $token]);
    if (!$user) {
        fail('Login required', 401);
    }
    apiLogContext(null, null, (int)$user['id']);
    return $user;
}

function encryptValue(string $value): string
{
    $key = secretKey();
    $iv = random_bytes(16);
    $encrypted = openssl_encrypt($value, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    if ($encrypted === false) {
        throw new RuntimeException('Unable to encrypt account credentials');
    }
    return base64_encode($iv . $encrypted);
}

function decryptValue(string $value): string
{
    $raw = base64_decode($value, true);
    if ($raw === false || strlen($raw) < 17) {
        throw new RuntimeException('Stored account credentials cannot be decrypted');
    }
    $plain = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', secretKey(), OPENSSL_RAW_DATA, substr($raw, 0, 16));
    if ($plain === false) {
        throw new RuntimeException('Stored account credentials cannot be decrypted');
    }
    return $plain;
}

function secretKey(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $configured = getenv('LAPU_SECRET_KEY');
    if ($configured !== false && $configured !== '') {
        $key = hash('sha256', $configured, true);
        return $key;
    }
    $path = __DIR__ . DIRECTORY_SEPARATOR . '.lapu-secret';
    if (is_file($path)) {
        $stored = file_get_contents($path);
        if ($stored === false || strlen($stored) !== 32) {
            throw new RuntimeException('Invalid backend secret key file');
        }
        $key = $stored;
        return $key;
    }
    $key = random_bytes(32);
    if (file_put_contents($path, $key, LOCK_EX) === false) {
        throw new RuntimeException('Cannot create backend secret key file');
    }
    return $key;
}

function serverWorkerKey(): string
{
    $configured = getenv('LAPU_WORKER_KEY');
    return ($configured !== false && $configured !== '')
        ? $configured
        : hash_hmac('sha256', 'lapu-server-worker-v1', secretKey());
}

function agentDevice(string $code, string $key): array
{
    if ($code === '*') {
        if ($key === '' || !hash_equals(serverWorkerKey(), $key)) {
            fail('Invalid device credentials', 401);
        }
        $ops = array_values(array_unique(array_filter(array_map(
            static fn (string $s): string => strtoupper(trim($s)),
            explode(',', (string)requestQuery('operators', ''))
        ))));
        if (!$ops) {
            fail('Worker operators are required', 400);
        }
        $placeholders = implode(',', array_fill(0, count($ops), '?'));
        $stmt = database()->prepare("UPDATE devices SET last_seen = CURRENT_TIMESTAMP WHERE operator IN ({$placeholders})");
        $stmt->execute($ops);
        return ['id' => 0, 'wildcard' => true, 'operators' => $ops];
    }

    $device = queryOne(
        'SELECT * FROM devices WHERE code = :code AND agent_key = :agent_key',
        ['code' => $code, 'agent_key' => $key]
    );
    if (!$device) {
        fail('Invalid device credentials', 401);
    }
    executeSql('UPDATE devices SET last_seen = CURRENT_TIMESTAMP WHERE id = :id', ['id' => $device['id']]);
    return $device;
}

function agentOwnsTask(array $device, array $taskRow): bool
{
    if (!empty($device['wildcard'])) {
        return in_array(strtoupper((string)($taskRow['operator'] ?? '')), $device['operators'], true);
    }
    return (int)($taskRow['device_id'] ?? 0) === (int)$device['id'];
}

function requestQuery(string $key, $default = null)
{
    return $_GET[$key] ?? $default;
}

function expireStuckTasks(): void
{
    // Auto-expire stuck login/balance tasks: >3m pending or >6m processing/otp_needed.
    executeSql(
        "UPDATE lapus l
         JOIN recharges r ON r.lapu_id = l.id
         SET l.login_status = 'logged_out'
         WHERE r.kind = 'login'
           AND ((r.status = 'pending' AND TIMESTAMPDIFF(SECOND, r.created_at, CURRENT_TIMESTAMP) > 180)
             OR (r.status IN ('processing', 'otp_needed') AND TIMESTAMPDIFF(SECOND, r.updated_at, CURRENT_TIMESTAMP) > 360))"
    );
    executeSql(
        "UPDATE recharges
         SET status = 'failed', operator_ref = 'timed out', otp = NULL
         WHERE kind IN ('login', 'balance', 'info')
           AND ((status = 'pending' AND TIMESTAMPDIFF(SECOND, created_at, CURRENT_TIMESTAMP) > 180)
             OR (status IN ('processing', 'otp_needed') AND TIMESTAMPDIFF(SECOND, updated_at, CURRENT_TIMESTAMP) > 360))"
    );
}

function lapuPayload(array $body, bool $isNew): array
{
    foreach (['operator', 'device_code', 'circle', 'number'] as $required) {
        requiredString($body, $required);
    }
    if (!isset($body['remark']) || !is_string($body['remark']) || trim($body['remark']) === '') {
        fail('Remark is required');
    }
    return [
        'operator' => strtoupper(trim($body['operator'])),
        'device_code' => trim($body['device_code']),
        'circle' => trim($body['circle']),
        'number' => trim($body['number']),
        'app_password' => (string)($body['app_password'] ?? ''),
        'pin' => (string)($body['pin'] ?? ''),
        'daily_home' => max(0, (int)($body['daily_home'] ?? 0)),
        'daily_roam' => max(0, (int)($body['daily_roam'] ?? 0)),
        'reset_home' => !empty($body['reset_home']) ? 1 : 0,
        'reset_roam' => !empty($body['reset_roam']) ? 1 : 0,
        'block_limit' => max(0, (int)($body['block_limit'] ?? 0)),
        'dealer_id' => !empty($body['dealer_id']) ? (int)$body['dealer_id'] : null,
        'remark' => trim($body['remark']),
        'margin' => (float)($body['margin'] ?? 0),
    ];
}

function planPayload(array $body): array
{
    $operator = strtoupper(requiredString($body, 'operator'));
    $amount = (float)($body['amount'] ?? 0);
    if ($amount <= 0) {
        fail('Amount must be greater than zero');
    }
    $description = requiredString($body, 'description');
    $planType = trim((string)($body['plan_type'] ?? 'Popular'));
    return [
        'operator' => $operator,
        'circle' => trim((string)($body['circle'] ?? '')),
        'plan_type' => $planType !== '' ? $planType : 'Popular',
        'amount' => $amount,
        'validity' => trim((string)($body['validity'] ?? '')),
        'description' => $description,
        'active' => array_key_exists('active', $body) ? (!empty($body['active']) ? 1 : 0) : 1,
    ];
}

function ownedPlanOrFail(int $id, array $user): array
{
    $plan = queryOne('SELECT id, user_id FROM plans WHERE id = :id', ['id' => $id]);
    if (!$plan) {
        fail('Plan not found', 404);
    }
    $isAdmin = $user['role'] === 'admin';
    if ($plan['user_id'] === null && !$isAdmin) {
        fail('Admin access required to modify default plans', 403);
    }
    if ($plan['user_id'] !== null && (int)$plan['user_id'] !== (int)$user['id'] && !$isAdmin) {
        fail('Plan not found', 404);
    }
    return $plan;
}

try {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $path = '/' . trim((string)($_GET['path'] ?? ''), '/');
    if ($path === '/') {
        fail('API route is required', 404);
    }
    $body = jsonBody();
    $rawUri = (string)($_SERVER['REQUEST_URI'] ?? $path);
    $safeUri = preg_replace('/([?&](?:key|token)=)[^&]+/i', '$1***', $rawUri) ?? $path;
    $GLOBALS['_api_log'] = [
        'start' => microtime(true),
        'method' => $method,
        'path' => $path,
        'full_path' => $safeUri,
        'user_id' => null,
        'operator' => !empty($body['operator']) && is_string($body['operator']) ? strtoupper(trim($body['operator'])) : null,
        'task_id' => !empty($body['recharge_id']) ? (int)$body['recharge_id'] : null,
        'req' => $body,
    ];

    if ($path === '/auth/register' && $method === 'POST') {
        $username = requiredString($body, 'username');
        $password = requiredString($body, 'password');
        if (strlen($password) < 4) {
            fail('Password must be at least 4 characters', 400);
        }
        $token = bin2hex(random_bytes(24));
        try {
            executeSql(
                'INSERT INTO users (username, password_hash, token) VALUES (:username, :password_hash, :token)',
                ['username' => $username, 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'token' => $token]
            );
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                fail('Username exists', 400);
            }
            throw $e;
        }
        respond(['token' => $token]);
    }

    if ($path === '/auth/login' && $method === 'POST') {
        $username = requiredString($body, 'username');
        $password = requiredString($body, 'password');
        $user = queryOne('SELECT id, password_hash, token FROM users WHERE username = :username', ['username' => $username]);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            fail('Wrong login', 401);
        }
        if (empty($user['token'])) {
            $user['token'] = bin2hex(random_bytes(24));
            executeSql('UPDATE users SET token = :token WHERE id = :id', ['token' => $user['token'], 'id' => $user['id']]);
        }
        respond(['token' => $user['token']]);
    }

    if ($path === '/me' && $method === 'GET') {
        $user = authUser();
        respond(['username' => $user['username'], 'wallet' => (float)$user['wallet'], 'role' => $user['role']]);
    }

    if ($path === '/wallet/add' && $method === 'POST') {
        $user = authUser();
        if ($user['role'] !== 'admin') {
            fail('Admin access required', 403);
        }
        $userId = (int)requestQuery('user_id', 0);
        $amount = (float)requestQuery('amount', 0);
        if ($userId < 1 || $amount <= 0) {
            fail('A valid user_id and positive amount are required');
        }
        $pdo = database();
        $pdo->beginTransaction();
        try {
            executeSql('UPDATE users SET wallet = wallet + :amount WHERE id = :id', ['amount' => $amount, 'id' => $userId]);
            $target = queryOne('SELECT wallet FROM users WHERE id = :id', ['id' => $userId]);
            if (!$target) {
                throw new RuntimeException('User not found');
            }
            executeSql(
                "INSERT INTO ledger (user_id, kind, amount, balance_after, note) VALUES (:id, 'topup', :amount, :balance, 'Wallet topup')",
                ['id' => $userId, 'amount' => $amount, 'balance' => $target['wallet']]
            );
            $pdo->commit();
            respond(['wallet' => (float)$target['wallet']]);
        } catch (Throwable $e) {
            $pdo->rollBack();
            if ($e instanceof RuntimeException && $e->getMessage() === 'User not found') {
                fail($e->getMessage(), 404);
            }
            throw $e;
        }
    }

    if ($path === '/dealers' && $method === 'GET') {
        $user = authUser();
        respond(queryAll('SELECT id, name FROM dealers WHERE user_id = :user_id ORDER BY name', ['user_id' => $user['id']]));
    }
    if ($path === '/dealers' && $method === 'POST') {
        $user = authUser();
        $name = trim((string)requestQuery('name', ''));
        if ($name === '') {
            fail('Dealer name is required');
        }
        executeSql('INSERT INTO dealers (user_id, name) VALUES (:user_id, :name)', ['user_id' => $user['id'], 'name' => $name]);
        respond(['ok' => true]);
    }

    if ($path === '/devices/generate' && $method === 'POST') {
        $user = authUser();
        $operator = strtoupper(trim((string)requestQuery('operator', '')));
        if ($operator === '') {
            fail('Operator is required');
        }
        $prefixes = ['AIRTEL' => 'AT', 'AIRTEL DTH' => 'AD', 'VODAFONEIDEA' => 'VI', 'JIO' => 'JO', 'JIO LITE' => 'JL',
            'BSNL' => 'BS', 'SUN DIRECT' => 'SD', 'DISH TV' => 'DT', 'TATASKY' => 'TS'];
        $code = '3425' . ($prefixes[$operator] ?? 'XX') . random_int(100000, 999999);
        $agentKey = bin2hex(random_bytes(16));
        executeSql(
            'INSERT INTO devices (code, operator, user_id, agent_key) VALUES (:code, :operator, :user_id, :agent_key)',
            ['code' => $code, 'operator' => $operator, 'user_id' => $user['id'], 'agent_key' => $agentKey]
        );
        respond(['code' => $code, 'agent_key' => $agentKey]);
    }
    if ($path === '/devices' && $method === 'GET') {
        $user = authUser();
        $operator = strtoupper(trim((string)requestQuery('operator', '')));
        $rows = queryAll(
            "SELECT id, code, operator, last_seen,
                    (last_seen IS NOT NULL AND TIMESTAMPDIFF(SECOND, last_seen, CURRENT_TIMESTAMP) <= 12) AS online
             FROM devices WHERE user_id = :user_id AND (:operator = '' OR operator = :operator_filter) ORDER BY id",
            ['user_id' => $user['id'], 'operator' => $operator, 'operator_filter' => $operator]
        );
        foreach ($rows as &$row) {
            $row['online'] = !empty($row['online']);
        }
        respond($rows);
    }

    if ($path === '/lapus' && $method === 'POST') {
        $user = authUser();
        $lapu = lapuPayload($body, true);
        $device = queryOne('SELECT id FROM devices WHERE code = :code AND user_id = :user_id', ['code' => $lapu['device_code'], 'user_id' => $user['id']]);
        if (!$device) {
            fail('Unknown device');
        }
        if ($lapu['dealer_id'] !== null && !queryOne('SELECT id FROM dealers WHERE id = :id AND user_id = :user_id', ['id' => $lapu['dealer_id'], 'user_id' => $user['id']])) {
            fail('Unknown dealer');
        }
        executeSql(
            'INSERT INTO lapus (user_id, device_id, dealer_id, operator, circle, number, app_password_enc, pin_enc, daily_home, daily_roam, reset_home, reset_roam, block_limit, margin, remark)
             VALUES (:user_id, :device_id, :dealer_id, :operator, :circle, :number, :app_password, :pin, :daily_home, :daily_roam, :reset_home, :reset_roam, :block_limit, :margin, :remark)',
            [
                'user_id' => $user['id'], 'device_id' => $device['id'], 'dealer_id' => $lapu['dealer_id'],
                'operator' => $lapu['operator'], 'circle' => $lapu['circle'], 'number' => $lapu['number'],
                'app_password' => encryptValue($lapu['app_password']), 'pin' => encryptValue($lapu['pin']),
                'daily_home' => $lapu['daily_home'], 'daily_roam' => $lapu['daily_roam'],
                'reset_home' => $lapu['reset_home'], 'reset_roam' => $lapu['reset_roam'],
                'block_limit' => $lapu['block_limit'], 'margin' => $lapu['margin'], 'remark' => $lapu['remark'],
            ]
        );
        respond(['ok' => true, 'message' => 'Lapu has been created successfully']);
    }
    if ($path === '/lapus' && $method === 'GET') {
        $user = authUser();
        expireStuckTasks();
        $search = trim((string)requestQuery('search', ''));
        $operator = strtoupper(trim((string)requestQuery('operator', '')));
        $status = trim((string)requestQuery('status', ''));
        $dealerId = (int)requestQuery('dealer_id', 0);
        $circle = trim((string)requestQuery('circle', ''));
        respond(queryAll(
            "SELECT l.id, l.operator, l.circle, l.number, l.daily_home, l.daily_roam, l.used_home, l.used_roam, l.block_limit, l.margin,
                    l.remark, l.balance, l.rom_allow, l.active, l.login_status, d.code AS device, d.last_seen,
                    (d.last_seen IS NOT NULL AND TIMESTAMPDIFF(SECOND, d.last_seen, CURRENT_TIMESTAMP) <= 12) AS device_online,
                    dl.name AS dealer,
                    lt.id AS last_task_id, lt.kind AS last_task_kind, lt.status AS last_task_status,
                    lt.operator_ref AS last_task_note, lt.created_at AS last_task_at
             FROM lapus l
             JOIN devices d ON d.id = l.device_id
             LEFT JOIN dealers dl ON dl.id = l.dealer_id
             LEFT JOIN recharges lt ON lt.id = (SELECT MAX(r2.id) FROM recharges r2 WHERE r2.lapu_id = l.id)
             WHERE l.user_id = :user_id
               AND (:search_number = '' OR l.number LIKE :search_like OR l.remark LIKE :search_like_remark)
               AND (:operator = '' OR l.operator = :operator_filter)
               AND (:status = '' OR (:status_active = 'Active' AND l.active = 1) OR (:status_inactive = 'Inactive' AND l.active = 0))
               AND (:dealer_id = 0 OR l.dealer_id = :dealer_filter)
               AND (:circle = '' OR l.circle = :circle_filter)
             ORDER BY l.id",
            [
                'user_id' => $user['id'], 'search_number' => $search,
                'search_like' => '%' . $search . '%', 'search_like_remark' => '%' . $search . '%',
                'operator' => $operator, 'operator_filter' => $operator,
                'status' => $status, 'status_active' => $status, 'status_inactive' => $status,
                'dealer_id' => $dealerId, 'dealer_filter' => $dealerId,
                'circle' => $circle, 'circle_filter' => $circle,
            ]
        ));
    }

    if (preg_match('#^/lapus/(\d+)$#', $path, $match) && $method === 'PUT') {
        $user = authUser();
        $id = (int)$match[1];
        $lapu = lapuPayload($body, false);
        $device = queryOne('SELECT id FROM devices WHERE code = :code AND user_id = :user_id', ['code' => $lapu['device_code'], 'user_id' => $user['id']]);
        if (!$device) {
            fail('Unknown device');
        }
        if ($lapu['dealer_id'] !== null && !queryOne('SELECT id FROM dealers WHERE id = :id AND user_id = :user_id', ['id' => $lapu['dealer_id'], 'user_id' => $user['id']])) {
            fail('Unknown dealer');
        }
        $updated = executeSql(
            'UPDATE lapus SET operator = :operator, device_id = :device_id, circle = :circle, number = :number, daily_home = :daily_home,
             daily_roam = :daily_roam, reset_home = :reset_home, reset_roam = :reset_roam, block_limit = :block_limit, margin = :margin,
             remark = :remark, dealer_id = :dealer_id WHERE id = :id AND user_id = :user_id',
            [
                'operator' => $lapu['operator'], 'device_id' => $device['id'], 'circle' => $lapu['circle'], 'number' => $lapu['number'],
                'daily_home' => $lapu['daily_home'], 'daily_roam' => $lapu['daily_roam'],
                'reset_home' => $lapu['reset_home'], 'reset_roam' => $lapu['reset_roam'],
                'block_limit' => $lapu['block_limit'], 'margin' => $lapu['margin'], 'remark' => $lapu['remark'],
                'dealer_id' => $lapu['dealer_id'], 'id' => $id, 'user_id' => $user['id'],
            ]
        );
        if ($updated === 0 && !queryOne('SELECT id FROM lapus WHERE id = :id AND user_id = :user_id', ['id' => $id, 'user_id' => $user['id']])) {
            fail('Lapu not found', 404);
        }
        if ($lapu['app_password'] !== '') {
            executeSql('UPDATE lapus SET app_password_enc = :value WHERE id = :id AND user_id = :user_id',
                ['value' => encryptValue($lapu['app_password']), 'id' => $id, 'user_id' => $user['id']]);
        }
        if ($lapu['pin'] !== '') {
            executeSql('UPDATE lapus SET pin_enc = :value WHERE id = :id AND user_id = :user_id',
                ['value' => encryptValue($lapu['pin']), 'id' => $id, 'user_id' => $user['id']]);
        }
        respond(['ok' => true]);
    }
    if (preg_match('#^/lapus/(\d+)$#', $path, $match) && $method === 'DELETE') {
        $user = authUser();
        $id = (int)$match[1];
        executeSql('DELETE FROM recharges WHERE lapu_id = :id AND user_id = :user_id', ['id' => $id, 'user_id' => $user['id']]);
        executeSql('DELETE FROM lapus WHERE id = :id AND user_id = :user_id', ['id' => $id, 'user_id' => $user['id']]);
        respond(['ok' => true]);
    }
    if (preg_match('#^/lapus/(\d+)/toggle$#', $path, $match) && $method === 'PATCH') {
        $user = authUser();
        $field = (string)requestQuery('field', '');
        if (!in_array($field, ['active', 'rom_allow'], true)) {
            fail('Invalid toggle field');
        }
        executeSql("UPDATE lapus SET {$field} = NOT {$field} WHERE id = :id AND user_id = :user_id",
            ['id' => (int)$match[1], 'user_id' => $user['id']]);
        respond(['ok' => true]);
    }
    if (preg_match('#^/lapus/(\d+)/pin$#', $path, $match) && $method === 'POST') {
        $user = authUser();
        $pin = requiredString($body, 'pin');
        executeSql('UPDATE lapus SET pin_enc = :pin WHERE id = :id AND user_id = :user_id',
            ['pin' => encryptValue($pin), 'id' => (int)$match[1], 'user_id' => $user['id']]);
        respond(['ok' => true]);
    }

    if ($path === '/summary' && $method === 'GET') {
        $user = authUser();
        respond(queryAll(
            'SELECT operator, COUNT(*) AS lapus, SUM(balance) AS balance, SUM(daily_home) AS limit_home
             FROM lapus WHERE user_id = :user_id GROUP BY operator',
            ['user_id' => $user['id']]
        ));
    }
    if ($path === '/otp-pending' && $method === 'GET') {
        $user = authUser();
        expireStuckTasks();
        respond(queryAll(
            "SELECT r.id, r.kind, l.number FROM recharges r JOIN lapus l ON l.id = r.lapu_id
             WHERE r.user_id = :user_id AND r.status = 'otp_needed' ORDER BY r.id",
            ['user_id' => $user['id']]
        ));
    }
    if (preg_match('#^/lapus/(\d+)/(login|balance)$#', $path, $match) && $method === 'POST') {
        $user = authUser();
        expireStuckTasks();
        $lapuId = (int)$match[1];
        $kind = $match[2];
        $lapu = queryOne('SELECT operator, circle FROM lapus WHERE id = :id AND user_id = :user_id',
            ['id' => $lapuId, 'user_id' => $user['id']]);
        if (!$lapu) {
            fail('Lapu not found', 404);
        }
        apiLogContext($lapu['operator']);
        $busy = queryOne(
            "SELECT id FROM recharges WHERE lapu_id = :lapu_id AND kind = :kind
             AND status IN ('pending', 'processing', 'otp_needed') LIMIT 1",
            ['lapu_id' => $lapuId, 'kind' => $kind]
        );
        if ($busy) {
            respond(['id' => $busy['id'], 'message' => 'Already running']);
        }
        executeSql(
            'INSERT INTO recharges (user_id, lapu_id, kind, operator, circle) VALUES (:user_id, :lapu_id, :kind, :operator, :circle)',
            ['user_id' => $user['id'], 'lapu_id' => $lapuId, 'kind' => $kind, 'operator' => $lapu['operator'], 'circle' => $lapu['circle']]
        );
        $tid = (int)database()->lastInsertId();
        apiLogContext($lapu['operator'], $tid);
        respond(['id' => $tid, 'message' => 'Please wait for the response']);
    }
    if ($path === '/customer-info' && $method === 'POST') {
        $user = authUser();
        expireStuckTasks();
        $operator = strtoupper(requiredString($body, 'operator'));
        $mobile = requiredString($body, 'mobile');
        if ($operator !== 'SUN DIRECT') {
            fail('Live customer info is currently supported for SUN DIRECT only', 400);
        }
        if (!preg_match('/^\d{6,20}$/', $mobile)) {
            fail('Enter a valid 6-20 digit smart card number', 400);
        }
        $lapu = queryOne(
            'SELECT id, circle FROM lapus WHERE user_id = :user_id AND operator = :op AND active = 1 ORDER BY id LIMIT 1',
            ['user_id' => $user['id'], 'op' => $operator]
        );
        if (!$lapu) {
            fail('No active ' . $operator . ' Lapu configured', 400);
        }
        executeSql(
            "INSERT INTO recharges (user_id, lapu_id, kind, mobile, operator, circle)
             VALUES (:user_id, :lapu_id, 'info', :mobile, :operator, :circle)",
            ['user_id' => $user['id'], 'lapu_id' => $lapu['id'], 'mobile' => $mobile, 'operator' => $operator, 'circle' => $lapu['circle']]
        );
        $tid = (int)database()->lastInsertId();
        apiLogContext($operator, $tid);
        respond(['id' => $tid, 'status' => 'pending']);
    }
    if (preg_match('#^/task/(\d+)$#', $path, $match) && $method === 'GET') {
        $user = authUser();
        expireStuckTasks();
        $task = queryOne('SELECT id, kind, status, operator_ref FROM recharges WHERE id = :id AND user_id = :user_id',
            ['id' => (int)$match[1], 'user_id' => $user['id']]);
        if (!$task) {
            fail('Task not found', 404);
        }
        respond($task);
    }
    if (preg_match('#^/task/(\d+)/cancel$#', $path, $match) && $method === 'POST') {
        $user = authUser();
        $id = (int)$match[1];
        $pdo = database();
        $pdo->beginTransaction();
        try {
            $task = queryOne(
                'SELECT * FROM recharges WHERE id = :id AND user_id = :user_id FOR UPDATE',
                ['id' => $id, 'user_id' => $user['id']]
            );
            if (!$task) {
                $pdo->rollBack();
                fail('Task not found', 404);
            }
            if (!in_array($task['status'], ['pending', 'processing', 'otp_needed'], true)) {
                $pdo->rollBack();
                fail('Task is already finished (' . $task['status'] . ')', 409);
            }
            if ($task['kind'] === 'recharge' && $task['status'] !== 'pending') {
                // Never auto-refund an in-flight recharge that may have been submitted to the operator.
                executeSql(
                    "UPDATE recharges SET status = 'verify', operator_ref = 'cancelled while in progress', otp = NULL WHERE id = :id",
                    ['id' => $id]
                );
                $pdo->commit();
                respond(['ok' => true, 'status' => 'verify', 'message' => 'Marked for manual verification (no auto-refund)']);
            }
            executeSql(
                "UPDATE recharges SET status = 'failed', operator_ref = 'cancelled by user', otp = NULL WHERE id = :id",
                ['id' => $id]
            );
            if ($task['kind'] === 'login' && $task['lapu_id']) {
                executeSql("UPDATE lapus SET login_status = 'logged_out' WHERE id = :lapu_id", ['lapu_id' => $task['lapu_id']]);
            } elseif ($task['kind'] === 'recharge') {
                executeSql('UPDATE users SET wallet = wallet + :amount WHERE id = :user_id',
                    ['amount' => $task['amount'], 'user_id' => $user['id']]);
                $wallet = queryOne('SELECT wallet FROM users WHERE id = :id', ['id' => $user['id']])['wallet'];
                executeSql(
                    "INSERT INTO ledger (user_id, kind, amount, balance_after, recharge_id, note)
                     VALUES (:user_id, 'refund', :amount, :balance, :recharge_id, 'Cancelled recharge refund')",
                    ['user_id' => $user['id'], 'amount' => $task['amount'], 'balance' => $wallet, 'recharge_id' => $id]
                );
            }
            $pdo->commit();
            respond(['ok' => true, 'status' => 'failed', 'message' => 'Task cancelled']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
    if (preg_match('#^/recharge/(\d+)/otp$#', $path, $match) && $method === 'POST') {
        $user = authUser();
        expireStuckTasks();
        $otp = requiredString($body, 'otp');
        $changed = executeSql(
            "UPDATE recharges SET otp = :otp, status = 'processing'
             WHERE id = :id AND user_id = :user_id AND status = 'otp_needed'",
            ['otp' => $otp, 'id' => (int)$match[1], 'user_id' => $user['id']]
        );
        if ($changed === 0) {
            fail('Task is no longer waiting for OTP (expired or already handled)', 409);
        }
        respond(['ok' => true]);
    }

    if ($path === '/recharge' && $method === 'POST') {
        $user = authUser();
        $mobile = requiredString($body, 'mobile');
        $operator = strtoupper(requiredString($body, 'operator'));
        $circle = requiredString($body, 'circle');
        $amount = (float)($body['amount'] ?? 0);
        $roaming = !empty($body['is_roaming']) ? 1 : 0;
        $clientRef = isset($body['client_ref']) && $body['client_ref'] !== '' ? (string)$body['client_ref'] : null;
        if ($amount <= 0) {
            fail('Amount must be greater than zero');
        }
        if ($clientRef !== null) {
            $old = queryOne('SELECT id, status FROM recharges WHERE client_ref = :client_ref AND user_id = :user_id',
                ['client_ref' => $clientRef, 'user_id' => $user['id']]);
            if ($old) {
                respond($old);
            }
        }
        $pdo = database();
        $pdo->beginTransaction();
        try {
            $useColumn = $roaming ? 'used_roam' : 'used_home';
            $limitColumn = $roaming ? 'daily_roam' : 'daily_home';
            $lapu = queryOne(
                "SELECT id FROM lapus WHERE user_id = :user_id AND active = 1 AND operator = :operator AND circle = :circle
                 AND (:roaming = 0 OR rom_allow = 1) AND ({$limitColumn} = 0 OR {$useColumn} + :amount_limit <= {$limitColumn})
                 AND balance - :amount_block >= block_limit ORDER BY {$useColumn} LIMIT 1 FOR UPDATE",
                ['user_id' => $user['id'], 'operator' => $operator, 'circle' => $circle, 'roaming' => $roaming,
                 'amount_limit' => $amount, 'amount_block' => $amount]
            );
            if (!$lapu) {
                throw new RuntimeException('No Lapu available (balance / limit / inactive)');
            }
            $changed = executeSql('UPDATE users SET wallet = wallet - :amount WHERE id = :id AND wallet >= :minimum',
                ['amount' => $amount, 'id' => $user['id'], 'minimum' => $amount]);
            if ($changed !== 1) {
                throw new RuntimeException('Low wallet');
            }
            $wallet = queryOne('SELECT wallet FROM users WHERE id = :id', ['id' => $user['id']])['wallet'];
            executeSql(
                'INSERT INTO recharges (user_id, lapu_id, mobile, operator, circle, amount, is_roaming, client_ref)
                 VALUES (:user_id, :lapu_id, :mobile, :operator, :circle, :amount, :roaming, :client_ref)',
                ['user_id' => $user['id'], 'lapu_id' => $lapu['id'], 'mobile' => $mobile, 'operator' => $operator,
                 'circle' => $circle, 'amount' => $amount, 'roaming' => $roaming, 'client_ref' => $clientRef]
            );
            $rechargeId = (int)$pdo->lastInsertId();
            apiLogContext($operator, $rechargeId, null, null, [
                'id' => $rechargeId,
                'status' => 'pending',
                'client_ref' => $clientRef,
                'mobile' => $mobile,
                'operator' => $operator,
                'amount' => $amount,
                'lapu_id' => $lapu['id'],
            ]);
            executeSql(
                "INSERT INTO ledger (user_id, kind, amount, balance_after, recharge_id, note)
                 VALUES (:user_id, 'debit', :amount, :balance, :recharge_id, :note)",
                ['user_id' => $user['id'], 'amount' => $amount, 'balance' => $wallet, 'recharge_id' => $rechargeId,
                 'note' => $operator . ' ' . $mobile]
            );
            $pdo->commit();
            respond(['id' => $rechargeId, 'status' => 'pending']);
        } catch (Throwable $e) {
            $pdo->rollBack();
            if ($e instanceof RuntimeException) {
                fail($e->getMessage());
            }
            throw $e;
        }
    }
    if ($path === '/recharges' && $method === 'GET') {
        $user = authUser();
        $status = (string)requestQuery('status', '');
        respond(queryAll(
            "SELECT r.id, r.mobile, r.operator, r.amount, r.status, r.operator_ref, r.created_at, l.number AS lapu
             FROM recharges r LEFT JOIN lapus l ON l.id = r.lapu_id
             WHERE r.user_id = :user_id AND r.kind = 'recharge' AND (:status = '' OR r.status = :status_filter)
             ORDER BY r.id DESC LIMIT 200",
            ['user_id' => $user['id'], 'status' => $status, 'status_filter' => $status]
        ));
    }
    if ($path === '/daybook' && $method === 'GET') {
        $user = authUser();
        respond(queryAll('SELECT kind, amount, balance_after, note, created_at FROM ledger WHERE user_id = :user_id ORDER BY id DESC LIMIT 200',
            ['user_id' => $user['id']]));
    }

    if ($path === '/plans' && $method === 'GET') {
        $user = authUser();
        $operator = strtoupper(trim((string)requestQuery('operator', '')));
        $circle = trim((string)requestQuery('circle', ''));
        $planType = trim((string)requestQuery('plan_type', ''));
        $search = trim((string)requestQuery('search', ''));
        $includeInactive = requestQuery('include_inactive', '0') === '1';
        $sql = "SELECT id, user_id, operator, circle, plan_type, amount, validity, description, active
                FROM plans
                WHERE (user_id IS NULL OR user_id = :user_id)
                  AND (:operator = '' OR operator = :operator_filter)
                  AND (:plan_type = '' OR plan_type = :plan_type_filter)
                  AND (:search = '' OR description LIKE :search_desc OR validity LIKE :search_val OR CAST(amount AS CHAR) LIKE :search_amt)";
        if ($includeInactive) {
            $sql .= " AND (:circle = '' OR circle = :circle_filter)";
        } else {
            $sql .= " AND active = 1 AND (:circle = '' OR circle = '' OR circle = :circle_filter)";
        }
        $sql .= ' ORDER BY operator, amount, id';
        $rows = queryAll($sql, [
            'user_id' => $user['id'],
            'operator' => $operator, 'operator_filter' => $operator,
            'plan_type' => $planType, 'plan_type_filter' => $planType,
            'search' => $search, 'search_desc' => '%' . $search . '%',
            'search_val' => '%' . $search . '%', 'search_amt' => '%' . $search . '%',
            'circle' => $circle, 'circle_filter' => $circle,
        ]);
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['amount'] = (float)$row['amount'];
            $row['active'] = (int)$row['active'];
            $row['can_edit'] = ($row['user_id'] !== null && (int)$row['user_id'] === (int)$user['id']) || $user['role'] === 'admin';
            unset($row['user_id']);
        }
        respond($rows);
    }
    if ($path === '/plans' && $method === 'POST') {
        $user = authUser();
        $plan = planPayload($body);
        $ownerId = (!empty($body['is_global']) && $user['role'] === 'admin') ? null : $user['id'];
        executeSql(
            'INSERT INTO plans (user_id, operator, circle, plan_type, amount, validity, description, active)
             VALUES (:user_id, :operator, :circle, :plan_type, :amount, :validity, :description, :active)',
            [
                'user_id' => $ownerId,
                'operator' => $plan['operator'],
                'circle' => $plan['circle'],
                'plan_type' => $plan['plan_type'],
                'amount' => $plan['amount'],
                'validity' => $plan['validity'],
                'description' => $plan['description'],
                'active' => $plan['active'],
            ]
        );
        respond(['ok' => true, 'id' => (int)database()->lastInsertId(), 'message' => 'Plan added']);
    }
    if (preg_match('#^/plans/(\d+)$#', $path, $match) && $method === 'PUT') {
        $user = authUser();
        $id = (int)$match[1];
        ownedPlanOrFail($id, $user);
        $plan = planPayload($body);
        executeSql(
            'UPDATE plans SET operator = :operator, circle = :circle, plan_type = :plan_type, amount = :amount,
             validity = :validity, description = :description, active = :active WHERE id = :id',
            [
                'operator' => $plan['operator'],
                'circle' => $plan['circle'],
                'plan_type' => $plan['plan_type'],
                'amount' => $plan['amount'],
                'validity' => $plan['validity'],
                'description' => $plan['description'],
                'active' => $plan['active'],
                'id' => $id,
            ]
        );
        respond(['ok' => true, 'message' => 'Plan updated']);
    }
    if (preg_match('#^/plans/(\d+)/toggle$#', $path, $match) && $method === 'PATCH') {
        $user = authUser();
        $id = (int)$match[1];
        ownedPlanOrFail($id, $user);
        executeSql('UPDATE plans SET active = NOT active WHERE id = :id', ['id' => $id]);
        respond(['ok' => true]);
    }
    if (preg_match('#^/plans/(\d+)$#', $path, $match) && $method === 'DELETE') {
        $user = authUser();
        $id = (int)$match[1];
        ownedPlanOrFail($id, $user);
        executeSql('DELETE FROM plans WHERE id = :id', ['id' => $id]);
        respond(['ok' => true]);
    }

    if ($path === '/agent/heartbeat' && ($method === 'GET' || $method === 'POST')) {
        agentDevice((string)requestQuery('code', ''), (string)requestQuery('key', ''));
        respond(['ok' => true]);
    }

    if ($path === '/agent/next' && $method === 'GET') {
        $device = agentDevice((string)requestQuery('code', ''), (string)requestQuery('key', ''));
        expireStuckTasks();
        $pdo = database();
        $pdo->beginTransaction();
        try {
            if (!empty($device['wildcard'])) {
                $ops = $device['operators'];
                $placeholders = implode(',', array_fill(0, count($ops), '?'));
                $stmt = $pdo->prepare(
                    "SELECT r.id, r.kind, r.mobile, r.amount, r.lapu_id, r.is_roaming
                     FROM recharges r JOIN lapus l ON l.id = r.lapu_id
                     WHERE r.status = 'pending' AND l.operator IN ({$placeholders})
                     ORDER BY (r.kind = 'recharge'), r.id LIMIT 1 FOR UPDATE"
                );
                $stmt->execute($ops);
                $job = $stmt->fetch() ?: null;
            } else {
                $job = queryOne(
                    "SELECT r.id, r.kind, r.mobile, r.amount, r.lapu_id, r.is_roaming
                     FROM recharges r JOIN lapus l ON l.id = r.lapu_id
                     WHERE r.status = 'pending' AND l.device_id = :device_id
                     ORDER BY (r.kind = 'recharge'), r.id LIMIT 1 FOR UPDATE",
                    ['device_id' => $device['id']]
                );
            }
            if (!$job) {
                $pdo->commit();
                respond(['job' => null]);
            }
            executeSql("UPDATE recharges SET status = 'processing' WHERE id = :id", ['id' => $job['id']]);
            $lapu = queryOne('SELECT operator, number, app_password_enc, pin_enc FROM lapus WHERE id = :id',
                ['id' => $job['lapu_id']]);
            $pdo->commit();
            $job['amount'] = (float)$job['amount'];
            $job['operator'] = $lapu['operator'];
            $job['lapu_number'] = $lapu['number'];
            $job['app_password'] = decryptValue($lapu['app_password_enc']);
            $job['pin'] = decryptValue($lapu['pin_enc']);
            respond(['job' => $job]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
    if ($path === '/agent/otp' && $method === 'GET') {
        $device = agentDevice((string)requestQuery('code', ''), (string)requestQuery('key', ''));
        $id = (int)requestQuery('recharge_id', 0);
        if ($id < 1) {
            fail('Valid recharge_id is required');
        }
        $pdo = database();
        $pdo->beginTransaction();
        try {
            $row = queryOne(
                'SELECT r.otp, l.device_id, l.operator FROM recharges r JOIN lapus l ON l.id = r.lapu_id WHERE r.id = :id FOR UPDATE',
                ['id' => $id]
            );
            if (!$row || !agentOwnsTask($device, $row)) {
                $pdo->commit();
                fail('Task not found for this device', 404);
            }
            if ($row['otp'] === null) {
                $pdo->commit();
                respond(['otp' => null]);
            }
            executeSql('UPDATE recharges SET otp = NULL WHERE id = :id', ['id' => $id]);
            $pdo->commit();
            respond(['otp' => $row['otp']]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
    if ($path === '/agent/result' && $method === 'POST') {
        $device = agentDevice((string)requestQuery('code', ''), (string)requestQuery('key', ''));
        $id = (int)($body['recharge_id'] ?? 0);
        $status = (string)($body['status'] ?? '');
        if ($id < 1 || !in_array($status, ['success', 'failed', 'pending', 'otp_needed', 'verify'], true)) {
            fail('Invalid agent result');
        }
        $pdo = database();
        $pdo->beginTransaction();
        try {
            $row = queryOne(
                'SELECT r.*, l.device_id, l.operator FROM recharges r JOIN lapus l ON l.id = r.lapu_id WHERE r.id = :id FOR UPDATE',
                ['id' => $id]
            );
            if (!$row || !agentOwnsTask($device, $row)) {
                fail('Task not found for this device', 404);
            }
            apiLogContext((string)$row['operator'], $id, (int)$row['user_id']);
            if (in_array($row['status'], ['success', 'failed', 'verify'], true)) {
                $pdo->commit();
                respond(['ok' => true]);
            }
            $note = $body['operator_ref'] ?? ($body['note'] ?? null);
            if ($note !== null) {
                $note = mb_substr((string)$note, 0, 255, 'UTF-8');
            }
            executeSql('UPDATE recharges SET status = :status, operator_ref = :operator_ref WHERE id = :id',
                ['status' => $status, 'operator_ref' => $note, 'id' => $id]);
            $balance = isset($body['balance']) && $body['balance'] !== '' ? (float)$body['balance'] : null;
            $taskMs = !empty($row['created_at']) ? max(0, (int)round((microtime(true) - strtotime((string)$row['created_at'])) * 1000)) : null;
            apiLogContext((string)$row['operator'], $id, (int)$row['user_id'], $taskMs, [
                'task_id' => $id,
                'kind' => $row['kind'],
                'status' => $status,
                'mobile' => $row['mobile'],
                'amount' => (float)$row['amount'],
                'client_ref' => $row['client_ref'],
                'operator_ref' => $note,
                'balance' => $balance,
            ]);
            if ($balance !== null) {
                executeSql('UPDATE lapus SET balance = :balance WHERE id = :lapu_id', ['balance' => $balance, 'lapu_id' => $row['lapu_id']]);
            }
            if ($row['kind'] === 'login' && in_array($status, ['success', 'failed'], true)) {
                executeSql('UPDATE lapus SET login_status = :login_status WHERE id = :lapu_id',
                    ['login_status' => $status === 'success' ? 'logged_in' : 'logged_out', 'lapu_id' => $row['lapu_id']]);
            }
            if ($row['kind'] === 'recharge' && $status === 'success') {
                $usedColumn = $row['is_roaming'] ? 'used_roam' : 'used_home';
                executeSql(
                    "UPDATE lapus SET {$usedColumn} = {$usedColumn} + :amount, balance = COALESCE(:balance, balance - :amount_balance) WHERE id = :lapu_id",
                    ['amount' => $row['amount'], 'balance' => $balance, 'amount_balance' => $row['amount'], 'lapu_id' => $row['lapu_id']]
                );
            } elseif ($row['kind'] === 'recharge' && $status === 'failed') {
                executeSql('UPDATE users SET wallet = wallet + :amount WHERE id = :user_id',
                    ['amount' => $row['amount'], 'user_id' => $row['user_id']]);
                $wallet = queryOne('SELECT wallet FROM users WHERE id = :id', ['id' => $row['user_id']])['wallet'];
                executeSql(
                    "INSERT INTO ledger (user_id, kind, amount, balance_after, recharge_id, note)
                     VALUES (:user_id, 'refund', :amount, :balance, :recharge_id, 'Failed recharge refund')",
                    ['user_id' => $row['user_id'], 'amount' => $row['amount'], 'balance' => $wallet, 'recharge_id' => $id]
                );
            }
            $pdo->commit();
            respond(['ok' => true]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    if ($path === '/api-logs' && $method === 'GET') {
        $user = authUser();
        $sql = 'SELECT l.id, l.user_id, l.operator, l.task_id, r.kind AS task_kind, r.client_ref, r.mobile, r.amount,
                       r.status AS task_status, r.operator_ref, l.method, l.path, l.status_code,
                       l.request_body, l.response_body, l.duration_ms, l.created_at
                FROM api_logs l
                LEFT JOIN recharges r ON r.id = l.task_id
                WHERE 1=1';
        $params = [];
        if ($user['role'] !== 'admin') {
            $sql .= ' AND l.user_id = :user_id';
            $params['user_id'] = $user['id'];
        }
        $op = strtoupper(trim((string)requestQuery('operator', '')));
        if ($op !== '') {
            $sql .= ' AND l.operator = :operator';
            $params['operator'] = $op;
        }
        $st = trim((string)requestQuery('status', ''));
        if ($st === 'error') {
            $sql .= ' AND l.status_code >= 400';
        } elseif ($st === 'ok') {
            $sql .= ' AND l.status_code < 400';
        } elseif (ctype_digit($st)) {
            $sql .= ' AND l.status_code = :sc';
            $params['sc'] = (int)$st;
        }
        $q = trim((string)requestQuery('search', ''));
        if ($q !== '') {
            $sql .= ' AND (l.path LIKE :q1 OR l.request_body LIKE :q2 OR l.response_body LIKE :q3 OR r.client_ref LIKE :q4 OR r.mobile LIKE :q5 OR CAST(l.task_id AS CHAR) = :q6 OR CAST(l.user_id AS CHAR) = :q7)';
            $params['q1'] = "%{$q}%";
            $params['q2'] = "%{$q}%";
            $params['q3'] = "%{$q}%";
            $params['q4'] = "%{$q}%";
            $params['q5'] = "%{$q}%";
            $params['q6'] = $q;
            $params['q7'] = $q;
        }
        $limit = max(1, min(250, (int)requestQuery('limit', 100)));
        $sql .= " ORDER BY l.id DESC LIMIT {$limit}";
        try {
            respond(queryAll($sql, $params));
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02') {
                respond([]);
            }
            throw $e;
        }
    }

    fail('Route not found', 404);
} catch (Throwable $e) {
    error_log((string)$e);
    respond(['detail' => 'Server error. Check the PHP/Apache error log.'], 500);
}
