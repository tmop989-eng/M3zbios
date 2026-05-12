<?php
/**
 * M3SB API SERVER v2.0 — Backend (Security-Hardened)
 * ═══════════════════════════════════════════════════════════
 * Security features:
 * - HMAC request signing & verification
 * - Replay protection (nonce + timestamp)
 * - AES-256-GCM response encryption for SDK
 * - Rate limiting per IP per endpoint
 * - Auto IP ban on excessive failures
 * - Device fingerprint binding
 * - UDID enrollment management
 * - Anti-tamper response signatures
 * - CSRF token validation for state-changing requests
 * - Session-IP and User-Agent binding
 * - HTTPS enforcement
 * - Trusted proxy validation
 * - Anomaly detection and suspicious request logging
 * - Ownership validation on all resource operations
 * - Input sanitization and length limits
 */

// ── HTTPS Enforcement ────────────────────────────────────────────────────────
require_once __DIR__ . '/config.php';

if (defined('FORCE_HTTPS') && FORCE_HTTPS) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
            || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
    if (!$isHttps && php_sapi_name() !== 'cli') {
        header('Location: https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'], true, 301);
        exit;
    }
}

// ── CORS Headers ─────────────────────────────────────────────────────────────
$allowed_origins = [
    // Add your domains here:
    // 'https://yourdomain.com',
    // 'https://www.yourdomain.com',
];

// Populate from SITE_URL if configured
if (defined('SITE_URL') && SITE_URL !== 'https://yourdomain.com' && !empty(SITE_URL)) {
    $siteOrigin = rtrim(SITE_URL, '/');
    if (!in_array($siteOrigin, $allowed_origins, true)) {
        $allowed_origins[] = $siteOrigin;
    }
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (!empty($allowed_origins) && in_array($origin, $allowed_origins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Signature, X-Timestamp, X-Nonce, X-Client-Hash, X-CSRF-Token');
    header('Access-Control-Max-Age: 86400');
    header('Vary: Origin');
} elseif (!empty($origin)) {
    // Log unauthorized origin attempts
    error_log("[M3SB] Unauthorized CORS origin: $origin");
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Security Headers ─────────────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Strict-Transport-Security: max-age=63072000; includeSubDomains; preload');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header("Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()");
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
// Remove server info leaks
header_remove('X-Powered-By');
header_remove('Server');

// ── Request Body Size Limit ──────────────────────────────────────────────────
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 2 * 1024 * 1024) {
    http_response_code(413);
    echo json_encode(['error' => 'Request body too large']);
    exit;
}

// ── Session ──────────────────────────────────────────────────────────────────
ini_set('session.name', 'm3sb_session');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', (string)SESSION_TIMEOUT);
ini_set('session.sid_length', '48');
ini_set('session.sid_bits_per_character', '6');
$isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
         || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
if ($isSecure) {
    ini_set('session.cookie_secure', '1');
}

session_start();

// ── Database Connection ──────────────────────────────────────────────────────
try {
    $db = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER, DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'error'   => 'Database connection failed',
        'message' => 'Please check your config.php settings.',
    ]);
    exit;
}

// ── Get Client IP (trusted-proxy-aware) ──────────────────────────────────────
function getClientIP(): string {
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    // Only trust forwarded headers if the direct client is a trusted proxy
    $trustedProxies = defined('TRUSTED_PROXIES') ? TRUSTED_PROXIES : [];
    $isTrustedProxy = false;
    foreach ($trustedProxies as $cidr) {
        if (ipInCidr($remoteAddr, $cidr)) {
            $isTrustedProxy = true;
            break;
        }
    }

    if ($isTrustedProxy) {
        $headers = ['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'];
        foreach ($headers as $header) {
            if (!empty($_SERVER[$header])) {
                $ip = trim(explode(',', $_SERVER[$header])[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $ip;
                }
            }
        }
    }

    return $remoteAddr;
}

function ipInCidr(string $ip, string $cidr): bool {
    if (strpos($cidr, '/') === false) {
        return $ip === $cidr;
    }
    [$subnet, $bits] = explode('/', $cidr);
    $ipLong     = ip2long($ip);
    $subnetLong = ip2long($subnet);
    $mask       = -1 << (32 - (int)$bits);
    return ($ipLong & $mask) === ($subnetLong & $mask);
}

$client_ip = getClientIP();

// ── Route ────────────────────────────────────────────────────────────────────
$action = trim($_GET['action'] ?? '');

// Validate action name — alphanumeric and underscores only
if ($action !== '' && !preg_match('/^[a-z_]{1,40}$/', $action)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid action']);
    exit;
}

// Public endpoints (no session required)
$public_actions  = ['sdk_verify', 'sdk_check', 'sdk_heartbeat', 'udid', 'udid_status', 'request_password_reset', 'verify_reset_code'];
$sdk_actions     = ['sdk_verify', 'sdk_check', 'sdk_heartbeat'];
// State-changing endpoints that require CSRF for browser clients
$csrf_exempt     = array_merge($sdk_actions, ['login', 'request_password_reset', 'verify_reset_code', 'session', 'udid', 'udid_status']);

// ── Global IP Ban Check ──────────────────────────────────────────────────────
$stmt = $db->prepare("SELECT id, reason FROM ip_bans WHERE ip = ? AND (expires_at IS NULL OR expires_at > NOW())");
$stmt->execute([$client_ip]);
$ip_ban = $stmt->fetch();

if ($ip_ban) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied', 'banned' => true]);
    exit;
}

// ── Rate Limiting ────────────────────────────────────────────────────────────
function checkRateLimit(PDO $db, string $ip, string $endpoint, int $max_hits): bool {
    $window = (int)(time() / RATE_LIMIT_WINDOW);

    $stmt = $db->prepare("
        INSERT INTO rate_limits (ip, endpoint, hits, window_start)
        VALUES (?, ?, 1, ?)
        ON DUPLICATE KEY UPDATE hits = hits + 1
    ");
    $stmt->execute([$ip, $endpoint, $window]);

    $stmt = $db->prepare("SELECT hits FROM rate_limits WHERE ip = ? AND endpoint = ? AND window_start = ?");
    $stmt->execute([$ip, $endpoint, $window]);
    $row = $stmt->fetch();

    return ($row['hits'] ?? 0) <= $max_hits;
}

$rate_category = in_array($action, $sdk_actions, true) ? 'sdk' : ($action === 'login' ? 'login' : 'global');
$rate_limits   = ['sdk' => RATE_LIMIT_SDK, 'login' => RATE_LIMIT_LOGIN, 'global' => RATE_LIMIT_GLOBAL];
$max_allowed   = $rate_limits[$rate_category] ?? RATE_LIMIT_GLOBAL;

if (!checkRateLimit($db, $client_ip, $rate_category, $max_allowed)) {
    http_response_code(429);
    echo json_encode(['error' => 'Rate limit exceeded', 'retry_after' => RATE_LIMIT_WINDOW]);
    exit;
}

// ── Anti-Crack: Request Signature Verification (SDK endpoints) ───────────────
function verifyRequestSignature(string $body): bool {
    if (!REQUIRE_REQUEST_SIGNATURE) return true;

    $signature = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
    $timestamp = $_SERVER['HTTP_X_TIMESTAMP'] ?? '';
    $nonce     = $_SERVER['HTTP_X_NONCE']     ?? '';

    if (!$signature || !$timestamp || !$nonce) return false;

    // Timestamp freshness check
    $ts = (int)$timestamp;
    if (abs(time() - $ts) > REPLAY_WINDOW_SECONDS) return false;

    // Build expected signature
    $payload  = $timestamp . '.' . $nonce . '.' . $body;
    $expected = hash_hmac('sha256', $payload, SDK_SIGNING_KEY);

    return hash_equals($expected, $signature);
}

// ── Anti-Crack: Replay Protection ────────────────────────────────────────────
function checkReplayProtection(PDO $db): bool {
    if (!ENABLE_REPLAY_PROTECTION) return true;

    $nonce = $_SERVER['HTTP_X_NONCE'] ?? '';
    if (!$nonce || strlen($nonce) > 64 || !preg_match('/^[a-zA-Z0-9_\-]+$/', $nonce)) return false;

    $stmt = $db->prepare("SELECT nonce FROM used_nonces WHERE nonce = ?");
    $stmt->execute([$nonce]);
    if ($stmt->fetch()) return false;

    $stmt = $db->prepare("INSERT IGNORE INTO used_nonces (nonce, used_at) VALUES (?, ?)");
    $stmt->execute([$nonce, time()]);

    // Probabilistic cleanup
    if (mt_rand(1, 100) === 1) {
        $cutoff = time() - 120;
        $db->prepare("DELETE FROM used_nonces WHERE used_at < ?")->execute([$cutoff]);
    }

    return true;
}

// ── Anti-Crack: Track Failed Attempts ────────────────────────────────────────
function trackFailedAttempt(PDO $db, string $ip, string $type = 'sdk_verify'): void {
    $stmt = $db->prepare("
        INSERT INTO failed_attempts (ip, type, count, first_at, last_at)
        VALUES (?, ?, 1, NOW(), NOW())
        ON DUPLICATE KEY UPDATE count = count + 1, last_at = NOW()
    ");
    $stmt->execute([$ip, $type]);

    $stmt = $db->prepare("SELECT count FROM failed_attempts WHERE ip = ? AND type = ?");
    $stmt->execute([$ip, $type]);
    $row = $stmt->fetch();

    if ($row && (int)$row['count'] >= MAX_FAILED_ATTEMPTS) {
        $expires = date('Y-m-d H:i:s', time() + AUTO_BAN_DURATION_HOURS * 3600);
        $stmt = $db->prepare("INSERT IGNORE INTO ip_bans (ip, reason, expires_at, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->execute([$ip, 'Auto-ban: excessive failed attempts (' . $type . ')', $expires]);
        $db->prepare("DELETE FROM failed_attempts WHERE ip = ? AND type = ?")->execute([$ip, $type]);

        logSuspicious($db, $ip, 'auto_ban', "Auto-banned after $type threshold exceeded");
    }
}

// ── Response Encryption (AES-256-GCM for SDK) ────────────────────────────────
function encryptResponse(array $data): array {
    if (!OBFUSCATE_RESPONSES) return $data;

    $json = json_encode($data);
    $key  = hash('sha256', ENCRYPTION_KEY, true);
    $iv   = random_bytes(12); // GCM uses 12-byte IV

    $cipher = openssl_encrypt($json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) return $data;

    $hmac = hash_hmac('sha256', $iv . $tag . $cipher, ANTI_TAMPER_SALT);

    return [
        'encrypted' => true,
        'data'      => base64_encode($iv . $tag . $cipher),
        'sig'       => $hmac,
        'ts'        => time(),
    ];
}

// ── CSRF Token Management (Token Pool — supports multiple tabs) ─────────────
function generateCsrfToken(): string {
    $token = bin2hex(random_bytes(32));
    if (!isset($_SESSION['csrf_tokens']) || !is_array($_SESSION['csrf_tokens'])) {
        $_SESSION['csrf_tokens'] = [];
    }
    // Keep max 10 tokens (sliding window for multi-tab use)
    $_SESSION['csrf_tokens'][] = ['token' => $token, 'ts' => time()];
    if (count($_SESSION['csrf_tokens']) > 10) {
        $_SESSION['csrf_tokens'] = array_slice($_SESSION['csrf_tokens'], -10);
    }
    // Backward compat — also set single token
    $_SESSION['csrf_token']    = $token;
    $_SESSION['csrf_token_ts'] = time();
    return $token;
}

function verifyCsrfToken(string $token): bool {
    // Check token pool first
    if (isset($_SESSION['csrf_tokens']) && is_array($_SESSION['csrf_tokens'])) {
        foreach ($_SESSION['csrf_tokens'] as $i => $entry) {
            if (time() - ($entry['ts'] ?? 0) > CSRF_TOKEN_EXPIRY) {
                unset($_SESSION['csrf_tokens'][$i]);
                continue;
            }
            if (hash_equals($entry['token'], $token)) {
                // Remove used token (one-time use)
                unset($_SESSION['csrf_tokens'][$i]);
                $_SESSION['csrf_tokens'] = array_values($_SESSION['csrf_tokens']);
                return true;
            }
        }
        $_SESSION['csrf_tokens'] = array_values($_SESSION['csrf_tokens']);
    }
    // Fallback to single token for backward compatibility
    if (empty($_SESSION['csrf_token'])) return false;
    if (empty($_SESSION['csrf_token_ts'])) return false;
    if (time() - $_SESSION['csrf_token_ts'] > CSRF_TOKEN_EXPIRY) return false;
    return hash_equals($_SESSION['csrf_token'], $token);
}

// ── Anomaly Detection / Suspicious Request Logging ───────────────────────────
function logSuspicious(PDO $db, string $ip, string $type, string $detail): void {
    if (!defined('LOG_SUSPICIOUS') || !LOG_SUSPICIOUS) return;
    try {
        $db->prepare("
            INSERT INTO suspicious_logs (ip, type, detail, user_agent, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ")->execute([
            $ip, $type, substr($detail, 0, 1000),
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500)
        ]);
    } catch (\Throwable $e) {
        // Table may not exist yet — ignore
    }
}

// ── Verify SDK request headers ───────────────────────────────────────────────
if (in_array($action, $sdk_actions, true)) {
    $raw_body = file_get_contents('php://input');

    if (REQUIRE_REQUEST_SIGNATURE && !verifyRequestSignature($raw_body)) {
        trackFailedAttempt($db, $client_ip, 'invalid_signature');
        logSuspicious($db, $client_ip, 'invalid_sig', "Action=$action");
        http_response_code(403);
        echo json_encode(['error' => 'Invalid request signature']);
        exit;
    }

    if (ENABLE_REPLAY_PROTECTION && !checkReplayProtection($db)) {
        trackFailedAttempt($db, $client_ip, 'replay_detected');
        logSuspicious($db, $client_ip, 'replay', "Action=$action");
        http_response_code(403);
        echo json_encode(['error' => 'Replay detected']);
        exit;
    }
}

// ── Session check for protected routes ───────────────────────────────────────
if ($action !== 'login' && $action !== 'session' && !in_array($action, $public_actions, true)) {
    if (!isset($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['error' => 'Not authenticated', 'expired' => true]);
        exit;
    }
    // Session timeout check
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > SESSION_TIMEOUT)) {
        session_destroy();
        http_response_code(401);
        echo json_encode(['error' => 'Session expired', 'expired' => true]);
        exit;
    }
    // Session-IP binding
    if (isset($_SESSION['login_ip']) && $_SESSION['login_ip'] !== $client_ip) {
        logSuspicious($db, $client_ip, 'session_ip_mismatch', "Expected={$_SESSION['login_ip']}");
        logAudit($db, 'session_ip_mismatch', 'user', $_SESSION['user_id']);
        session_destroy();
        http_response_code(401);
        echo json_encode(['error' => 'Session invalidated', 'expired' => true]);
        exit;
    }
    // Session User-Agent binding
    $currentUA = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);
    if (isset($_SESSION['login_ua']) && $_SESSION['login_ua'] !== $currentUA) {
        logSuspicious($db, $client_ip, 'session_ua_mismatch', 'UA changed mid-session');
        session_destroy();
        http_response_code(401);
        echo json_encode(['error' => 'Session invalidated', 'expired' => true]);
        exit;
    }

    $_SESSION['last_activity'] = time();

    // CSRF check for state-changing requests
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array($action, $csrf_exempt, true)) {
        $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!$csrfToken || !verifyCsrfToken($csrfToken)) {
            http_response_code(403);
            echo json_encode(['error' => 'CSRF token invalid or missing']);
            exit;
        }
    }
}

// ── Helpers ──────────────────────────────────────────────────────────────────
function logAudit(PDO $db, string $action, ?string $entity_type = null, $entity_id = null): void {
    try {
        $stmt = $db->prepare("
            INSERT INTO audit_logs
                (actor_user_id, actor_email, action, entity_type, entity_id, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([
            $_SESSION['user_id']    ?? null,
            $_SESSION['user_email'] ?? null,
            $action,
            $entity_type,
            $entity_id,
            getClientIP(),
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
        ]);
    } catch (\Throwable $e) { /* Audit failure must not break the request */ }
}

function requireMaster(): void {
    if (($_SESSION['user_role'] ?? '') !== 'master_admin') {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied']);
        exit;
    }
}

/**
 * Verify the current user owns the given package or is master_admin.
 */
function requirePackageOwnership(PDO $db, int $packageId): void {
    if (($_SESSION['user_role'] ?? '') === 'master_admin') return;
    $stmt = $db->prepare("SELECT id FROM packages WHERE id = ? AND owner_user_id = ?");
    $stmt->execute([$packageId, $_SESSION['user_id']]);
    if (!$stmt->fetch()) {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied']);
        exit;
    }
}

/**
 * Verify the license belongs to a package the current user owns.
 */
function requireLicenseOwnership(PDO $db, int $licenseId): void {
    if (($_SESSION['user_role'] ?? '') === 'master_admin') return;
    $stmt = $db->prepare("
        SELECT l.id FROM licenses l
        JOIN packages p ON l.package_id = p.id
        WHERE l.id = ? AND p.owner_user_id = ?
    ");
    $stmt->execute([$licenseId, $_SESSION['user_id']]);
    if (!$stmt->fetch()) {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied']);
        exit;
    }
}

function jsonBody(): array {
    // Validate Content-Type for POST requests
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        if ($contentType && !str_contains($contentType, 'application/json')) {
            return [];
        }
    }
    $raw = file_get_contents('php://input');
    if (empty($raw)) return [];
    $data = json_decode($raw, true);
    if (!is_array($data)) return [];
    return $data;
}

function ok(array $data = []): void {
    echo json_encode(array_merge(['success' => true], $data));
}

/**
 * Sanitize string for safe use in email subject/headers — strip CR/LF.
 */
function sanitizeHeader(string $value): string {
    return str_replace(["\r", "\n", "\0"], '', $value);
}

// ── Email Functions ──────────────────────────────────────────────────────────
function sendEmail(string $to, string $subject, string $htmlBody): bool {
    $to      = sanitizeHeader($to);
    $subject = sanitizeHeader($subject);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;

    try {
        // Try HTTP API first (Brevo) - works when SMTP ports are blocked
        if (defined('BREVO_API_KEY') && BREVO_API_KEY && BREVO_API_KEY !== 'YOUR_BREVO_API_KEY') {
            $result = sendViaBrevoAPI($to, $subject, $htmlBody);
            if ($result) return true;
            error_log('[M3SB] Brevo API failed, falling back to SMTP');
        }

        // Try SMTP
        if (defined('SMTP_HOST') && SMTP_HOST && defined('SMTP_PASS') && SMTP_PASS !== 'YOUR_APP_PASSWORD_HERE') {
            return sendViaSMTP($to, $subject, $htmlBody);
        }

        // Fallback to PHP mail()
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "From: " . sanitizeHeader(SMTP_FROM_NAME) . " <" . sanitizeHeader(SMTP_FROM) . ">\r\n";
        $headers .= "Reply-To: " . sanitizeHeader(SMTP_FROM) . "\r\n";
        return mail($to, $subject, $htmlBody, $headers);
    } catch (\Throwable $e) {
        error_log('[M3SB] Email send failed: ' . $e->getMessage());
        return false;
    }
}

function sendViaBrevoAPI(string $to, string $subject, string $htmlBody): bool {
    $apiKey = BREVO_API_KEY;
    $fromEmail = defined('SMTP_FROM') ? SMTP_FROM : 'noreply@m3sb.com';
    $fromName  = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'M3SB';

    $payload = json_encode([
        'sender'  => ['name' => $fromName, 'email' => $fromEmail],
        'to'      => [['email' => $to]],
        'subject' => $subject,
        'htmlContent' => $htmlBody,
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Content-Type: application/json',
            'api-key: ' . $apiKey,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        error_log('[M3SB] Brevo cURL error: ' . $curlErr);
        return false;
    }

    if ($httpCode >= 200 && $httpCode < 300) {
        return true;
    }

    error_log("[M3SB] Brevo API HTTP $httpCode: $response");
    return false;
}

function sendViaSMTP(string $to, string $subject, string $body): bool {
    $host = SMTP_HOST;
    $port = SMTP_PORT;
    $user = SMTP_USER;
    $pass = SMTP_PASS;
    $from = SMTP_FROM;
    $fromName = SMTP_FROM_NAME;

    $socket = @fsockopen('tls://' . $host, 465, $errno, $errstr, 15);
    if (!$socket) {
        $socket = @fsockopen($host, $port, $errno, $errstr, 15);
        if (!$socket) {
            error_log("[M3SB] SMTP connect failed: $errstr ($errno) host=$host port=$port");
            return false;
        }
    }

    $response = fgets($socket, 512);
    if (substr($response, 0, 3) !== '220') { fclose($socket); return false; }

    $commands = ["EHLO " . gethostname()];

    if ($port == 587) {
        foreach ($commands as $cmd) {
            fwrite($socket, $cmd . "\r\n");
            do { $response = fgets($socket, 512); } while (isset($response[3]) && $response[3] === '-');
        }
        fwrite($socket, "STARTTLS\r\n");
        $response = fgets($socket, 512);
        if (substr($response, 0, 3) !== '220') { fclose($socket); return false; }
        if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            fclose($socket);
            return false;
        }
        fwrite($socket, "EHLO " . gethostname() . "\r\n");
        do { $response = fgets($socket, 512); } while (isset($response[3]) && $response[3] === '-');
    } else {
        foreach ($commands as $cmd) {
            fwrite($socket, $cmd . "\r\n");
            do { $response = fgets($socket, 512); } while (isset($response[3]) && $response[3] === '-');
        }
    }

    fwrite($socket, "AUTH LOGIN\r\n");
    $response = fgets($socket, 512);
    fwrite($socket, base64_encode($user) . "\r\n");
    $response = fgets($socket, 512);
    fwrite($socket, base64_encode($pass) . "\r\n");
    $response = fgets($socket, 512);
    if (substr($response, 0, 3) !== '235') {
        error_log("[M3SB] SMTP auth failed: $response");
        fclose($socket);
        return false;
    }

    fwrite($socket, "MAIL FROM:<" . sanitizeHeader($from) . ">\r\n");
    $response = fgets($socket, 512);
    fwrite($socket, "RCPT TO:<" . sanitizeHeader($to) . ">\r\n");
    $response = fgets($socket, 512);
    fwrite($socket, "DATA\r\n");
    $response = fgets($socket, 512);

    $message  = "From: " . sanitizeHeader($fromName) . " <" . sanitizeHeader($from) . ">\r\n";
    $message .= "To: " . sanitizeHeader($to) . "\r\n";
    $message .= "Subject: " . sanitizeHeader($subject) . "\r\n";
    $message .= "MIME-Version: 1.0\r\n";
    $message .= "Content-Type: text/html; charset=UTF-8\r\n";
    $message .= "\r\n";
    // Dot-stuff the body to prevent early termination
    $message .= str_replace("\r\n.", "\r\n..", $body) . "\r\n";
    $message .= ".\r\n";

    fwrite($socket, $message);
    $response = fgets($socket, 512);
    $sent = substr($response, 0, 3) === '250';

    if (!$sent) {
        error_log("[M3SB] SMTP send failed to=$to response=$response");
    }

    fwrite($socket, "QUIT\r\n");
    fclose($socket);

    return $sent;
}

function generateVerificationCode(): string {
    return str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
}

function m3sb_email_wrapper(string $icon, string $accentColor, string $innerContent): string {
    $year = date('Y');
    return <<<HTML
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>M3SB</title>
</head>
<body style="margin:0;padding:0;background-color:#f4f6f8;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','Helvetica Neue',Arial,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f6f8;">
<tr><td align="center" style="padding:40px 16px;">

  <table role="presentation" width="520" cellpadding="0" cellspacing="0" style="max-width:520px;width:100%;background-color:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;">

    <!-- Header -->
    <tr><td style="background-color:#1a1a2e;padding:28px 40px;text-align:center;">
      <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;">
        <tr>
          <td style="width:40px;height:40px;background-color:{$accentColor};border-radius:10px;text-align:center;vertical-align:middle;">
            <span style="font-size:20px;line-height:40px;color:#ffffff;">{$icon}</span>
          </td>
          <td style="padding-left:12px;">
            <div style="font-size:20px;font-weight:700;color:#ffffff;letter-spacing:-0.3px;">M3SB</div>
            <div style="font-size:10px;color:#a0aec0;font-weight:600;letter-spacing:1px;text-transform:uppercase;margin-top:2px;">Security Platform</div>
          </td>
        </tr>
      </table>
    </td></tr>

    <!-- Body -->
    <tr><td style="padding:32px 40px 36px;">
      {$innerContent}
    </td></tr>

    <!-- Footer -->
    <tr><td style="padding:20px 40px;border-top:1px solid #e2e8f0;text-align:center;background-color:#f9fafb;">
      <p style="margin:0 0 4px;font-size:11px;color:#a0aec0;">This is an automated message from M3SB Security Platform.</p>
      <p style="margin:0;font-size:11px;color:#cbd5e0;">&copy; {$year} M3SB &mdash; All rights reserved.</p>
    </td></tr>

  </table>

</td></tr>
</table>
</body>
</html>
HTML;
}

function buildVerificationEmail(string $code, string $type): string {
    $titles = [
        'password_reset'  => ['Password Reset Request',   'We received a request to reset your account password. Enter the verification code below to proceed.'],
        'password_change' => ['Password Change',          'A password change was initiated on your account. Use the code below to confirm this action.'],
        'account_setup'   => ['Verify Your Account',      'Welcome to M3SB. Please verify your email address by entering the code below.'],
    ];
    $info   = $titles[$type] ?? ['Security Verification', 'Use the verification code below to complete your request.'];
    $title  = htmlspecialchars($info[0], ENT_QUOTES, 'UTF-8');
    $desc   = htmlspecialchars($info[1], ENT_QUOTES, 'UTF-8');
    $safeCode = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');

    $digits = str_split($safeCode);
    $codeBoxes = '';
    foreach ($digits as $d) {
        $codeBoxes .= '<td style="width:44px;height:52px;background-color:#1a1a2e;border-radius:8px;text-align:center;vertical-align:middle;"><span style="font-family:Consolas,Monaco,monospace;font-size:24px;font-weight:700;color:#ffffff;">' . $d . '</span></td>';
        $codeBoxes .= '<td style="width:6px;"></td>';
    }

    $inner = <<<INNER
      <h1 style="margin:0 0 10px;font-size:22px;font-weight:700;color:#1a202c;">{$title}</h1>
      <p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#4a5568;">{$desc}</p>

      <div style="background-color:#f7fafc;border:1px solid #e2e8f0;border-radius:10px;padding:24px 16px;margin:0 0 24px;text-align:center;">
        <div style="font-size:10px;font-weight:700;color:#2b6cb0;letter-spacing:1.5px;text-transform:uppercase;margin:0 0 14px;">Verification Code</div>
        <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;">
          <tr>{$codeBoxes}</tr>
        </table>
        <div style="margin-top:14px;font-size:12px;color:#a0aec0;">Expires in <strong style="color:#4a5568;">10 minutes</strong></div>
      </div>

      <div style="background-color:#fff5f5;border:1px solid #fed7d7;border-radius:8px;padding:12px 16px;">
        <p style="margin:0;font-size:12px;line-height:1.5;color:#4a5568;">
          <strong style="color:#e53e3e;">&#9888; Security Notice:</strong> Never share this code with anyone. M3SB staff will never ask for your verification code.
        </p>
      </div>
INNER;

    return m3sb_email_wrapper('&#x1F512;', '#2b6cb0', $inner);
}

function buildAccountCreatedEmail(string $email, string $tempPassword): string {
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $safePass  = htmlspecialchars($tempPassword, ENT_QUOTES, 'UTF-8');

    $inner = <<<INNER
      <h1 style="margin:0 0 10px;font-size:22px;font-weight:700;color:#1a202c;">Welcome to M3SB</h1>
      <p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#4a5568;">Your account has been successfully created. Use the credentials below to sign in to your dashboard.</p>

      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 12px;">
        <tr><td style="background-color:#f7fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px 16px;">
          <div style="font-size:10px;font-weight:700;color:#2b6cb0;letter-spacing:1px;text-transform:uppercase;margin:0 0 6px;">Email Address</div>
          <div style="font-family:Consolas,Monaco,monospace;font-size:14px;color:#1a202c;">{$safeEmail}</div>
        </td></tr>
      </table>

      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;">
        <tr><td style="background-color:#f7fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px 16px;">
          <div style="font-size:10px;font-weight:700;color:#2b6cb0;letter-spacing:1px;text-transform:uppercase;margin:0 0 6px;">Temporary Password</div>
          <div style="font-family:Consolas,Monaco,monospace;font-size:14px;color:#1a202c;">{$safePass}</div>
        </td></tr>
      </table>

      <div style="background-color:#fffff0;border:1px solid #fefcbf;border-radius:8px;padding:12px 16px;">
        <p style="margin:0;font-size:12px;line-height:1.5;color:#4a5568;">
          <strong style="color:#d69e2e;">&#9888; Important:</strong> Change your password immediately after your first sign-in for security purposes.
        </p>
      </div>
INNER;

    return m3sb_email_wrapper('&#x2713;', '#38a169', $inner);
}

function buildPasswordResetByAdminEmail(string $email, string $tempPassword): string {
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $safePass  = htmlspecialchars($tempPassword, ENT_QUOTES, 'UTF-8');

    $inner = <<<INNER
      <h1 style="margin:0 0 10px;font-size:22px;font-weight:700;color:#1a202c;">Password Reset by Administrator</h1>
      <p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#4a5568;">An administrator has reset your account password. Please use the new credentials below to sign in.</p>

      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 12px;">
        <tr><td style="background-color:#f7fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px 16px;">
          <div style="font-size:10px;font-weight:700;color:#d69e2e;letter-spacing:1px;text-transform:uppercase;margin:0 0 6px;">Account Email</div>
          <div style="font-family:Consolas,Monaco,monospace;font-size:14px;color:#1a202c;">{$safeEmail}</div>
        </td></tr>
      </table>

      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;">
        <tr><td style="background-color:#f7fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px 16px;">
          <div style="font-size:10px;font-weight:700;color:#d69e2e;letter-spacing:1px;text-transform:uppercase;margin:0 0 6px;">New Temporary Password</div>
          <div style="font-family:Consolas,Monaco,monospace;font-size:14px;color:#1a202c;">{$safePass}</div>
        </td></tr>
      </table>

      <div style="background-color:#fff5f5;border:1px solid #fed7d7;border-radius:8px;padding:12px 16px;">
        <p style="margin:0;font-size:12px;line-height:1.5;color:#4a5568;">
          <strong style="color:#e53e3e;">&#9888; Important:</strong> Change your password immediately after signing in. If you did not expect this reset, contact your administrator.
        </p>
      </div>
INNER;

    return m3sb_email_wrapper('&#x1F511;', '#d69e2e', $inner);
}

function buildNewLoginEmail(string $email, string $ip, string $time): string {
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $safeIP    = htmlspecialchars($ip, ENT_QUOTES, 'UTF-8');
    $safeTime  = htmlspecialchars($time, ENT_QUOTES, 'UTF-8');

    $inner = <<<INNER
      <h1 style="margin:0 0 10px;font-size:22px;font-weight:700;color:#1a202c;">New Sign-In Detected</h1>
      <p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#4a5568;">We detected a sign-in to your M3SB account from a new location. If this was you, no action is needed.</p>

      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e2e8f0;border-radius:8px;overflow:hidden;margin:0 0 24px;">
        <tr><td style="background-color:#f7fafc;border-bottom:1px solid #e2e8f0;padding:12px 16px;">
          <div style="font-size:10px;font-weight:700;color:#d69e2e;letter-spacing:1px;text-transform:uppercase;margin:0 0 4px;">Account</div>
          <div style="font-family:Consolas,Monaco,monospace;font-size:13px;color:#1a202c;">{$safeEmail}</div>
        </td></tr>
        <tr><td style="background-color:#f7fafc;border-bottom:1px solid #e2e8f0;padding:12px 16px;">
          <div style="font-size:10px;font-weight:700;color:#d69e2e;letter-spacing:1px;text-transform:uppercase;margin:0 0 4px;">IP Address</div>
          <div style="font-family:Consolas,Monaco,monospace;font-size:13px;color:#1a202c;">{$safeIP}</div>
        </td></tr>
        <tr><td style="background-color:#f7fafc;padding:12px 16px;">
          <div style="font-size:10px;font-weight:700;color:#d69e2e;letter-spacing:1px;text-transform:uppercase;margin:0 0 4px;">Date &amp; Time</div>
          <div style="font-family:Consolas,Monaco,monospace;font-size:13px;color:#1a202c;">{$safeTime} UTC</div>
        </td></tr>
      </table>

      <div style="background-color:#fff5f5;border:1px solid #fed7d7;border-radius:8px;padding:12px 16px;">
        <p style="margin:0;font-size:12px;line-height:1.5;color:#4a5568;">
          <strong style="color:#e53e3e;">&#9888; Not you?</strong> Change your password immediately and contact your administrator to secure your account.
        </p>
      </div>
INNER;

    return m3sb_email_wrapper('&#x26A0;', '#d69e2e', $inner);
}

function buildKeyBannedEmail(string $licenseKey, string $reason, string $packageName): string {
    $maskedKey   = htmlspecialchars(substr($licenseKey, 0, 8) . '...' . substr($licenseKey, -4), ENT_QUOTES, 'UTF-8');
    $safeReason  = htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
    $safePkg     = htmlspecialchars($packageName, ENT_QUOTES, 'UTF-8');

    $inner = <<<INNER
      <h1 style="margin:0 0 10px;font-size:22px;font-weight:700;color:#1a202c;">License Key Suspended</h1>
      <p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#4a5568;">A license key in the <strong style="color:#1a202c;">{$safePkg}</strong> package has been suspended due to a policy violation.</p>

      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #fed7d7;border-radius:8px;overflow:hidden;margin:0 0 24px;">
        <tr><td style="background-color:#fff5f5;border-bottom:1px solid #fed7d7;padding:12px 16px;">
          <div style="font-size:10px;font-weight:700;color:#e53e3e;letter-spacing:1px;text-transform:uppercase;margin:0 0 4px;">License Key</div>
          <div style="font-family:Consolas,Monaco,monospace;font-size:14px;color:#1a202c;">{$maskedKey}</div>
        </td></tr>
        <tr><td style="background-color:#fff5f5;padding:12px 16px;">
          <div style="font-size:10px;font-weight:700;color:#e53e3e;letter-spacing:1px;text-transform:uppercase;margin:0 0 4px;">Reason</div>
          <div style="font-size:13px;color:#1a202c;line-height:1.5;">{$safeReason}</div>
        </td></tr>
      </table>

      <div style="background-color:#f7fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px 16px;">
        <p style="margin:0;font-size:12px;line-height:1.5;color:#4a5568;">
          If you believe this is an error, please contact support with your license key details.
        </p>
      </div>
INNER;

    return m3sb_email_wrapper('&#x26D4;', '#e53e3e', $inner);
}

function validatePasswordStrength(string $password): ?string {
    if (strlen($password) < 8) return 'Password must be at least 8 characters';
    if (strlen($password) > 128) return 'Password must not exceed 128 characters';
    if (!preg_match('/[A-Z]/', $password)) return 'Password must contain at least one uppercase letter';
    if (!preg_match('/[a-z]/', $password)) return 'Password must contain at least one lowercase letter';
    if (!preg_match('/[0-9]/', $password)) return 'Password must contain at least one number';
    return null;
}

// ── Main Switch ──────────────────────────────────────────────────────────────
try {
    switch ($action) {

        // ══════════════════════════════════════════════════════════════════════
        // AUTH
        // ══════════════════════════════════════════════════════════════════════

        case 'login': {
            $data     = jsonBody();
            $email    = trim($data['email']    ?? '');
            $password = $data['password'] ?? '';

            if (!$email || !$password) {
                http_response_code(400);
                echo json_encode(['error' => 'Email and password are required']);
                break;
            }

            if (strlen($email) > 255 || strlen($password) > 128) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid input length']);
                break;
            }

            $stmt = $db->prepare("SELECT * FROM users WHERE email = ? AND status = 'active'");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                // Constant-time dummy hash to prevent user enumeration via timing
                password_verify('dummy', '$2y$12$' . str_repeat('a', 53));
                trackFailedAttempt($db, $client_ip, 'login');
                logSuspicious($db, $client_ip, 'login_fail', "email=$email");
                http_response_code(401);
                echo json_encode(['error' => 'Invalid email or password']);
                break;
            }

            // Rehash if cost factor is outdated
            if (password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT, ['cost' => 12])) {
                $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
                $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$newHash, $user['id']]);
            }

            // Detect default admin password — force change
            $isDefaultPassword = (
                $user['email'] === 'admin@m3sb.com'
                && empty($user['password_changed_at'])
            );

            // Clear failed login attempts on success
            $db->prepare("DELETE FROM failed_attempts WHERE ip = ? AND type = 'login'")->execute([$client_ip]);

            session_regenerate_id(true);
            $_SESSION['user_id']       = $user['id'];
            $_SESSION['user_email']    = $user['email'];
            $_SESSION['user_role']     = $user['role'];
            $_SESSION['last_activity'] = time();
            $_SESSION['login_ip']      = $client_ip;
            $_SESSION['login_ua']      = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);

            // Generate initial CSRF token
            $csrfToken = generateCsrfToken();

            // Send login notification if new IP detected
            $stmt2 = $db->prepare("SELECT DISTINCT ip_address FROM audit_logs WHERE actor_user_id = ? AND action = 'login' ORDER BY created_at DESC LIMIT 10");
            $stmt2->execute([$user['id']]);
            $knownIps = array_column($stmt2->fetchAll(), 'ip_address');
            if (!empty($knownIps) && !in_array($client_ip, $knownIps, true)) {
                sendEmail(
                    $user['email'],
                    'M3SB — New Login Detected',
                    buildNewLoginEmail($user['email'], $client_ip, date('Y-m-d H:i:s'))
                );
            }

            logAudit($db, 'login', 'user', $user['id']);

            $loginResponse = ['message' => 'Logged in successfully', 'csrf_token' => $csrfToken];
            if ($isDefaultPassword) {
                $loginResponse['must_change_password'] = true;
                $loginResponse['warning'] = 'You are using the default password. Please change it immediately!';
            }
            ok($loginResponse);
            break;
        }

        case 'logout': {
            logAudit($db, 'logout', 'user', $_SESSION['user_id'] ?? null);
            session_destroy();
            ok();
            break;
        }

        case 'session': {
            if (!isset($_SESSION['user_id'])) {
                echo json_encode(['logged_in' => false]);
                break;
            }

            if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > SESSION_TIMEOUT)) {
                session_destroy();
                echo json_encode(['logged_in' => false, 'expired' => true]);
                break;
            }

            // Session-IP binding
            if (isset($_SESSION['login_ip']) && $_SESSION['login_ip'] !== $client_ip) {
                logAudit($db, 'session_ip_mismatch', 'user', $_SESSION['user_id']);
                session_destroy();
                echo json_encode(['logged_in' => false, 'ip_changed' => true]);
                break;
            }

            $_SESSION['last_activity'] = time();

            // Refresh CSRF token
            $csrfToken = generateCsrfToken();

            $stmt = $db->prepare("SELECT id, email, role, plan_id, max_packages_override, credits, credits_unlimited FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $user = $stmt->fetch();

            echo json_encode([
                'logged_in'  => true,
                'me'         => $user,
                'package_id' => $_SESSION['current_package_id'] ?? null,
                'csrf_token' => $csrfToken,
            ]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // PASSWORD RESET (Public)
        // ══════════════════════════════════════════════════════════════════════

        case 'request_password_reset': {
            $data  = jsonBody();
            $email = trim($data['email'] ?? '');

            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
                http_response_code(400);
                echo json_encode(['error' => 'Valid email required']);
                break;
            }

            // Always respond with success to prevent email enumeration
            $stmt = $db->prepare("SELECT id, email FROM users WHERE email = ? AND status = 'active'");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user) {
                $stmt = $db->prepare("SELECT COUNT(*) as cnt FROM email_verifications WHERE email = ? AND type = 'password_reset' AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
                $stmt->execute([$email]);
                if ((int)$stmt->fetch()['cnt'] >= 3) {
                    ok(['message' => 'If this email exists, a reset code has been sent']);
                    break;
                }

                $code = generateVerificationCode();
                $expires = date('Y-m-d H:i:s', time() + EMAIL_VERIFICATION_EXPIRY);

                $db->prepare("INSERT INTO email_verifications (user_id, email, code, type, expires_at, created_at) VALUES (?, ?, ?, 'password_reset', ?, NOW())")
                   ->execute([$user['id'], $email, password_hash($code, PASSWORD_BCRYPT, ['cost' => 10]), $expires]);

                sendEmail($email, 'M3SB — Password Reset Code', buildVerificationEmail($code, 'password_reset'));
            }

            ok(['message' => 'If this email exists, a reset code has been sent']);
            break;
        }

        case 'verify_reset_code': {
            $data     = jsonBody();
            $email    = trim($data['email']    ?? '');
            $code     = trim($data['code']     ?? '');
            $password = $data['new_password']   ?? '';

            if (!$email || !$code || !$password) {
                http_response_code(400);
                echo json_encode(['error' => 'Email, code, and new password are required']);
                break;
            }

            if (strlen($code) !== 6 || !ctype_digit($code)) {
                trackFailedAttempt($db, $client_ip, 'reset_code');
                http_response_code(400);
                echo json_encode(['error' => 'Invalid or expired reset code']);
                break;
            }

            $pwErr = validatePasswordStrength($password);
            if ($pwErr) {
                http_response_code(400);
                echo json_encode(['error' => $pwErr]);
                break;
            }

            $stmt = $db->prepare("
                SELECT ev.*, u.id as uid FROM email_verifications ev
                JOIN users u ON ev.user_id = u.id
                WHERE ev.email = ? AND ev.type = 'password_reset' AND ev.used = 0 AND ev.expires_at > NOW()
                ORDER BY ev.created_at DESC LIMIT 1
            ");
            $stmt->execute([$email]);
            $verification = $stmt->fetch();

            if (!$verification) {
                trackFailedAttempt($db, $client_ip, 'reset_code');
                http_response_code(400);
                echo json_encode(['error' => 'Invalid or expired reset code']);
                break;
            }

            if ((int)$verification['attempts'] >= 5) {
                $db->prepare("UPDATE email_verifications SET used = 1 WHERE id = ?")->execute([$verification['id']]);
                http_response_code(400);
                echo json_encode(['error' => 'Too many attempts. Please request a new code']);
                break;
            }

            $db->prepare("UPDATE email_verifications SET attempts = attempts + 1 WHERE id = ?")->execute([$verification['id']]);

            if (!password_verify($code, $verification['code'])) {
                trackFailedAttempt($db, $client_ip, 'reset_code');
                http_response_code(400);
                echo json_encode(['error' => 'Invalid or expired reset code']);
                break;
            }

            $db->prepare("UPDATE email_verifications SET used = 1 WHERE id = ?")->execute([$verification['id']]);

            $password_hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            $db->prepare("UPDATE users SET password_hash = ?, password_changed_at = NOW() WHERE id = ?")->execute([$password_hash, $verification['uid']]);

            $db->prepare("UPDATE email_verifications SET used = 1 WHERE user_id = ? AND used = 0")->execute([$verification['uid']]);

            ok(['message' => 'Password has been reset successfully']);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // PASSWORD CHANGE (Authenticated)
        // ══════════════════════════════════════════════════════════════════════

        case 'request_password_change': {
            if (!isset($_SESSION['user_id'])) {
                http_response_code(401);
                echo json_encode(['error' => 'Not authenticated']);
                break;
            }

            $data            = jsonBody();
            $current_password = $data['current_password'] ?? '';

            if (!$current_password) {
                http_response_code(400);
                echo json_encode(['error' => 'Current password is required']);
                break;
            }

            $stmt = $db->prepare("SELECT id, email, password_hash FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($current_password, $user['password_hash'])) {
                http_response_code(401);
                echo json_encode(['error' => 'Current password is incorrect']);
                break;
            }

            $stmt = $db->prepare("SELECT COUNT(*) as cnt FROM email_verifications WHERE user_id = ? AND type = 'password_change' AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
            $stmt->execute([$user['id']]);
            if ((int)$stmt->fetch()['cnt'] >= 3) {
                http_response_code(429);
                echo json_encode(['error' => 'Too many requests. Please wait 10 minutes']);
                break;
            }

            $code = generateVerificationCode();
            $expires = date('Y-m-d H:i:s', time() + EMAIL_VERIFICATION_EXPIRY);

            $db->prepare("INSERT INTO email_verifications (user_id, email, code, type, expires_at, created_at) VALUES (?, ?, ?, 'password_change', ?, NOW())")
               ->execute([$user['id'], $user['email'], password_hash($code, PASSWORD_BCRYPT, ['cost' => 10]), $expires]);

            sendEmail($user['email'], 'M3SB — Password Change Verification', buildVerificationEmail($code, 'password_change'));

            ok(['message' => 'Verification code sent to your email']);
            break;
        }

        case 'confirm_password_change': {
            if (!isset($_SESSION['user_id'])) {
                http_response_code(401);
                echo json_encode(['error' => 'Not authenticated']);
                break;
            }

            $data         = jsonBody();
            $code         = trim($data['code'] ?? '');
            $new_password = $data['new_password'] ?? '';

            if (!$code || !$new_password) {
                http_response_code(400);
                echo json_encode(['error' => 'Code and new password are required']);
                break;
            }

            if (strlen($code) !== 6 || !ctype_digit($code)) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid verification code']);
                break;
            }

            $pwErr = validatePasswordStrength($new_password);
            if ($pwErr) {
                http_response_code(400);
                echo json_encode(['error' => $pwErr]);
                break;
            }

            $user_id = $_SESSION['user_id'];

            $stmt = $db->prepare("
                SELECT * FROM email_verifications
                WHERE user_id = ? AND type = 'password_change' AND used = 0 AND expires_at > NOW()
                ORDER BY created_at DESC LIMIT 1
            ");
            $stmt->execute([$user_id]);
            $verification = $stmt->fetch();

            if (!$verification) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid or expired verification code']);
                break;
            }

            if ((int)$verification['attempts'] >= 5) {
                $db->prepare("UPDATE email_verifications SET used = 1 WHERE id = ?")->execute([$verification['id']]);
                http_response_code(400);
                echo json_encode(['error' => 'Too many attempts. Please request a new code']);
                break;
            }

            $db->prepare("UPDATE email_verifications SET attempts = attempts + 1 WHERE id = ?")->execute([$verification['id']]);

            if (!password_verify($code, $verification['code'])) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid verification code']);
                break;
            }

            $db->prepare("UPDATE email_verifications SET used = 1 WHERE id = ?")->execute([$verification['id']]);

            $password_hash = password_hash($new_password, PASSWORD_BCRYPT, ['cost' => 12]);
            $db->prepare("UPDATE users SET password_hash = ?, password_changed_at = NOW() WHERE id = ?")->execute([$password_hash, $user_id]);

            logAudit($db, 'password_change', 'user', $user_id);

            $db->prepare("UPDATE email_verifications SET used = 1 WHERE user_id = ? AND used = 0")->execute([$user_id]);

            ok(['message' => 'Password changed successfully']);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // PACKAGES
        // ══════════════════════════════════════════════════════════════════════

        case 'packages_list': {
            $user_id   = $_SESSION['user_id'];
            $is_master = $_SESSION['user_role'] === 'master_admin';

            if ($is_master) {
                $stmt = $db->query("
                    SELECT p.*, u.email as owner_email,
                        (SELECT COUNT(*) FROM licenses WHERE package_id = p.id) as license_count,
                        (SELECT COUNT(*) FROM licenses WHERE package_id = p.id AND status = 'active') as active_license_count,
                        (SELECT COUNT(*) FROM licenses WHERE package_id = p.id AND status = 'banned') as banned_license_count
                    FROM packages p
                    LEFT JOIN users u ON p.owner_user_id = u.id
                    ORDER BY p.created_at DESC
                ");
            } else {
                $stmt = $db->prepare("
                    SELECT p.*,
                        (SELECT COUNT(*) FROM licenses WHERE package_id = p.id) as license_count,
                        (SELECT COUNT(*) FROM licenses WHERE package_id = p.id AND status = 'active') as active_license_count,
                        (SELECT COUNT(*) FROM licenses WHERE package_id = p.id AND status = 'banned') as banned_license_count
                    FROM packages p
                    WHERE p.owner_user_id = ?
                    ORDER BY p.created_at DESC
                ");
                $stmt->execute([$user_id]);
            }

            echo json_encode(['packages' => $stmt->fetchAll()]);
            break;
        }

        case 'packages_create': {
            $data         = jsonBody();
            $name         = trim($data['name'] ?? '');
            $allow_inject = !empty($data['allow_inject']) ? 1 : 0;
            $user_id      = $_SESSION['user_id'];

            if (!$name || strlen($name) > 255) {
                http_response_code(400);
                echo json_encode(['error' => 'Package name is required (max 255 chars)']);
                break;
            }

            // Enforce max 5 packages for regular users
            if (($_SESSION['user_role'] ?? '') !== 'master_admin') {
                $cstmt = $db->prepare("SELECT COUNT(*) as cnt FROM packages WHERE owner_user_id = ?");
                $cstmt->execute([$user_id]);
                $pkgCount = (int)$cstmt->fetch()['cnt'];

                $ustmt = $db->prepare("SELECT max_packages_override FROM users WHERE id = ?");
                $ustmt->execute([$user_id]);
                $urow = $ustmt->fetch();
                $maxPkgs = ($urow && $urow['max_packages_override']) ? (int)$urow['max_packages_override'] : 5;

                if ($pkgCount >= $maxPkgs) {
                    http_response_code(400);
                    echo json_encode(['error' => 'Maximum ' . $maxPkgs . ' packages allowed']);
                    break;
                }
            }

            $token = bin2hex(random_bytes(32));

            $stmt = $db->prepare("
                INSERT INTO packages (name, token, owner_user_id, allow_inject, status, device_id_mode, created_at)
                VALUES (?, ?, ?, ?, 'active', 'udid', NOW())
            ");
            $stmt->execute([$name, $token, $user_id, $allow_inject]);
            $package_id = $db->lastInsertId();

            logAudit($db, 'package_create', 'package', $package_id);
            ok(['package_id' => $package_id, 'token' => $token]);
            break;
        }

        case 'packages_update': {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid package ID']); break; }

            requirePackageOwnership($db, $id);

            $data         = jsonBody();
            $allow_inject = !empty($data['allow_inject']) ? 1 : 0;
            $name         = trim($data['name'] ?? '');
            $status       = ($data['status'] ?? 'active');
            $deviceMode   = ($data['device_id_mode'] ?? 'udid');

            if (!$name || strlen($name) > 255) {
                http_response_code(400);
                echo json_encode(['error' => 'Package name is required (max 255 chars)']);
                break;
            }
            if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';
            if (!in_array($deviceMode, ['container', 'udid'], true)) $deviceMode = 'udid';

            $stmt = $db->prepare("
                UPDATE packages SET
                    name             = ?,
                    status           = ?,
                    allow_inject     = ?,
                    device_id_mode   = ?,
                    latest_version   = ?,
                    update_url       = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $name,
                $status,
                $allow_inject,
                $deviceMode,
                substr(trim($data['latest_version'] ?? ''), 0, 50) ?: null,
                substr(trim($data['update_url'] ?? ''), 0, 500) ?: null,
                $id,
            ]);

            logAudit($db, 'package_update', 'package', $id);
            ok();
            break;
        }

        case 'packages_delete': {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid package ID']); break; }

            requirePackageOwnership($db, $id);

            // Transactional cascade delete
            $db->beginTransaction();
            try {
                $db->prepare("DELETE FROM license_devices WHERE license_id IN (SELECT id FROM licenses WHERE package_id = ?)")->execute([$id]);
                $db->prepare("DELETE FROM licenses WHERE package_id = ?")->execute([$id]);
                $db->prepare("DELETE FROM packages WHERE id = ?")->execute([$id]);
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }

            logAudit($db, 'package_delete', 'package', $id);
            ok();
            break;
        }

        case 'package_set': {
            $data       = jsonBody();
            $package_id = (int)($data['package_id'] ?? 0);

            if ($package_id > 0) {
                requirePackageOwnership($db, $package_id);
            }

            $_SESSION['current_package_id'] = $package_id;
            ok();
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // LICENSES
        // ══════════════════════════════════════════════════════════════════════

        case 'licenses_list': {
            $package_id = (int)($_SESSION['current_package_id'] ?? 0);
            if (!$package_id) {
                echo json_encode(['items' => [], 'total' => 0]);
                break;
            }

            requirePackageOwnership($db, $package_id);

            $q      = trim($_GET['q']      ?? '');
            $status = trim($_GET['status'] ?? '');
            $limit  = max(1, min(500, (int)($_GET['limit']  ?? 50)));
            $offset = max(0, (int)($_GET['offset'] ?? 0));

            $where  = ["package_id = ?"];
            $params = [$package_id];

            if ($q) {
                $where[]  = "(license_key LIKE ? OR note LIKE ?)";
                $params[] = "%$q%";
                $params[] = "%$q%";
            }
            if ($status && in_array($status, ['active', 'banned', 'expired'], true)) {
                $where[]  = "status = ?";
                $params[] = $status;
            }

            $wc = implode(' AND ', $where);

            $stmt = $db->prepare("SELECT COUNT(*) as total FROM licenses WHERE $wc");
            $stmt->execute($params);
            $total = (int)$stmt->fetch()['total'];

            $params[] = $offset;
            $params[] = $limit;
            $stmt = $db->prepare("
                SELECT id,
                    CONCAT(LEFT(license_key, 8), '...') as alias,
                    license_key,
                    status, expires_at, duration_days,
                    max_devices, devices_used, hwid_lock, note, created_at
                FROM licenses
                WHERE $wc
                ORDER BY created_at DESC
                LIMIT ?, ?
            ");
            $stmt->execute($params);

            echo json_encode(['items' => $stmt->fetchAll(), 'total' => $total]);
            break;
        }

        case 'licenses_create': {
            $package_id = (int)($_SESSION['current_package_id'] ?? 0);
            if (!$package_id) {
                http_response_code(400);
                echo json_encode(['error' => 'Select a package first']);
                break;
            }
            requirePackageOwnership($db, $package_id);

            $data      = jsonBody();
            $add_days  = !empty($data['add_days']) ? (int)$data['add_days'] : null;
            $expires   = $add_days ? date('Y-m-d H:i:s', strtotime("+$add_days days")) : null;

            // Build key with alias prefix
            $alias_id = !empty($data['alias_id']) ? (int)$data['alias_id'] : 0;
            $prefix = 'M3SBAPI'; // default
            if ($alias_id > 0) {
                $astmt = $db->prepare("SELECT alias_name FROM aliases WHERE id = ? AND user_id = ?");
                $astmt->execute([$alias_id, $_SESSION['user_id']]);
                $arow = $astmt->fetch();
                if ($arow) $prefix = $arow['alias_name'];
            }
            $durationLabel = 'key';
            if ($add_days) {
                if ($add_days >= 28) $durationLabel = 'month';
                elseif ($add_days >= 7) $durationLabel = 'week';
                else $durationLabel = 'day';
            }
            $randomPart = strtoupper(substr(bin2hex(random_bytes(6)), 0, 11));
            $key = $prefix . '-' . $durationLabel . '-' . $randomPart;

            $stmt = $db->prepare("
                INSERT INTO licenses (package_id, license_key, max_devices, duration_days, expires_at, note, hwid_lock, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'active', NOW())
            ");
            $stmt->execute([
                $package_id,
                $key,
                max(1, (int)($data['max_devices'] ?? 1)),
                $add_days,
                $expires,
                substr(trim($data['note'] ?? ''), 0, 500),
                substr(trim($data['hwid_lock'] ?? ''), 0, 128) ?: null,
            ]);

            $license_id = $db->lastInsertId();
            logAudit($db, 'license_create', 'license', $license_id);
            ok(['key' => $key, 'license_key' => $key]);
            break;
        }

        case 'licenses_bulk_create': {
            $package_id = (int)($_SESSION['current_package_id'] ?? 0);
            if (!$package_id) {
                http_response_code(400);
                echo json_encode(['error' => 'Select a package first']);
                break;
            }
            requirePackageOwnership($db, $package_id);

            $data     = jsonBody();
            $count    = min(max(1, (int)($data['count'] ?? 10)), 500);
            $add_days = !empty($data['add_days']) ? (int)$data['add_days'] : null;
            $max_devs = max(1, (int)($data['max_devices'] ?? 1));
            $expires  = $add_days ? date('Y-m-d H:i:s', strtotime("+$add_days days")) : null;

            $stmt = $db->prepare("
                INSERT INTO licenses (package_id, license_key, max_devices, duration_days, expires_at, status, created_at)
                VALUES (?, ?, ?, ?, ?, 'active', NOW())
            ");

            // Build keys with alias prefix
            $alias_id = !empty($data['alias_id']) ? (int)$data['alias_id'] : 0;
            $prefix = 'M3SBAPI';
            if ($alias_id > 0) {
                $astmt = $db->prepare("SELECT alias_name FROM aliases WHERE id = ? AND user_id = ?");
                $astmt->execute([$alias_id, $_SESSION['user_id']]);
                $arow = $astmt->fetch();
                if ($arow) $prefix = $arow['alias_name'];
            }
            $durationLabel = 'key';
            if ($add_days) {
                if ($add_days >= 28) $durationLabel = 'month';
                elseif ($add_days >= 7) $durationLabel = 'week';
                else $durationLabel = 'day';
            }

            $keys = [];
            $db->beginTransaction();
            try {
                for ($i = 0; $i < $count; $i++) {
                    $randomPart = strtoupper(substr(bin2hex(random_bytes(6)), 0, 11));
                    $key = $prefix . '-' . $durationLabel . '-' . $randomPart;
                    $stmt->execute([$package_id, $key, $max_devs, $add_days, $expires]);
                    $keys[] = $key;
                }
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }

            logAudit($db, 'license_bulk_create', 'package', $package_id);
            ok(['count' => $count, 'keys' => $keys]);
            break;
        }

        case 'license_reveal': {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid license ID']); break; }
            requireLicenseOwnership($db, $id);

            $stmt = $db->prepare("SELECT license_key FROM licenses WHERE id = ?");
            $stmt->execute([$id]);
            $row  = $stmt->fetch();
            echo json_encode(['license_key' => $row['license_key'] ?? '']);
            break;
        }

        case 'license_devices': {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid license ID']); break; }
            requireLicenseOwnership($db, $id);

            $stmt = $db->prepare("SELECT * FROM license_devices WHERE license_id = ? ORDER BY last_seen_at DESC");
            $stmt->execute([$id]);
            echo json_encode(['devices' => $stmt->fetchAll()]);
            break;
        }

        case 'license_ban': {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid license ID']); break; }
            requireLicenseOwnership($db, $id);

            $data   = jsonBody();
            $reason = substr(trim($data['reason'] ?? ''), 0, 500);
            $stmt   = $db->prepare("UPDATE licenses SET status = 'banned', ban_reason = ? WHERE id = ?");
            $stmt->execute([$reason, $id]);
            logAudit($db, 'license_ban', 'license', $id);
            ok();
            break;
        }

        case 'license_unban': {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid license ID']); break; }
            requireLicenseOwnership($db, $id);

            $stmt = $db->prepare("UPDATE licenses SET status = 'active', ban_reason = NULL WHERE id = ?");
            $stmt->execute([$id]);
            logAudit($db, 'license_unban', 'license', $id);
            ok();
            break;
        }

        case 'license_delete': {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid license ID']); break; }
            requireLicenseOwnership($db, $id);

            $db->beginTransaction();
            try {
                $db->prepare("DELETE FROM license_devices WHERE license_id = ?")->execute([$id]);
                $db->prepare("DELETE FROM licenses WHERE id = ?")->execute([$id]);
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            logAudit($db, 'license_delete', 'license', $id);
            ok();
            break;
        }

        case 'license_reset_devices': {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid license ID']); break; }
            requireLicenseOwnership($db, $id);

            $db->prepare("DELETE FROM license_devices WHERE license_id = ?")->execute([$id]);
            $db->prepare("UPDATE licenses SET devices_used = 0 WHERE id = ?")->execute([$id]);
            logAudit($db, 'license_reset_devices', 'license', $id);
            ok();
            break;
        }

        case 'license_add_days': {
            $id   = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid license ID']); break; }
            requireLicenseOwnership($db, $id);

            $data = jsonBody();
            $days = (int)($data['days'] ?? 0);

            if ($days < 1 || $days > 3650) {
                http_response_code(400);
                echo json_encode(['error' => 'Days must be between 1 and 3650']);
                break;
            }

            $stmt = $db->prepare("
                UPDATE licenses SET
                    expires_at    = DATE_ADD(COALESCE(expires_at, NOW()), INTERVAL ? DAY),
                    duration_days = COALESCE(duration_days, 0) + ?
                WHERE id = ?
            ");
            $stmt->execute([$days, $days, $id]);
            logAudit($db, 'license_add_days', 'license', $id);
            ok();
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // DASHBOARD
        // ══════════════════════════════════════════════════════════════════════

        case 'dashboard_stats': {
            $package_id = (int)($_SESSION['current_package_id'] ?? 0);
            if (!$package_id) {
                echo json_encode(['total' => 0, 'active' => 0, 'banned' => 0, 'expired' => 0]);
                break;
            }

            requirePackageOwnership($db, $package_id);

            $stmt = $db->prepare("
                SELECT
                    COUNT(*) as total,
                    SUM(CASE WHEN status = 'active'  THEN 1 ELSE 0 END) as active,
                    SUM(CASE WHEN status = 'banned'  THEN 1 ELSE 0 END) as banned,
                    SUM(CASE WHEN status = 'expired' THEN 1 ELSE 0 END) as expired
                FROM licenses WHERE package_id = ?
            ");
            $stmt->execute([$package_id]);
            $s = $stmt->fetch();

            echo json_encode([
                'total'   => (int)($s['total']   ?? 0),
                'active'  => (int)($s['active']  ?? 0),
                'banned'  => (int)($s['banned']  ?? 0),
                'expired' => (int)($s['expired'] ?? 0),
            ]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // MY AUDIT
        // ══════════════════════════════════════════════════════════════════════

        case 'myaudit_list': {
            $user_id = $_SESSION['user_id'];
            $limit   = max(1, min(200, (int)($_GET['limit']  ?? 50)));
            $offset  = max(0, (int)($_GET['offset'] ?? 0));

            $stmt = $db->prepare("SELECT COUNT(*) as total FROM audit_logs WHERE actor_user_id = ?");
            $stmt->execute([$user_id]);
            $total = (int)$stmt->fetch()['total'];

            $stmt = $db->prepare("SELECT * FROM audit_logs WHERE actor_user_id = ? ORDER BY created_at DESC LIMIT ?, ?");
            $stmt->execute([$user_id, $offset, $limit]);

            echo json_encode(['items' => $stmt->fetchAll(), 'total' => $total]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // PLANS
        // ══════════════════════════════════════════════════════════════════════

        case 'plans_list': {
            $stmt = $db->query("SELECT * FROM plans ORDER BY id");
            echo json_encode(['plans' => $stmt->fetchAll()]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // MASTER: GLOBAL KEYS
        // ══════════════════════════════════════════════════════════════════════

        case 'licenses_search_global': {
            requireMaster();

            $q           = trim($_GET['q']           ?? '');
            $status      = trim($_GET['status']      ?? '');
            $owner_email = trim($_GET['owner_email'] ?? '');
            $limit       = max(1, min(500, (int)($_GET['limit']  ?? 50)));
            $offset      = max(0, (int)($_GET['offset'] ?? 0));

            $where  = ["1=1"];
            $params = [];

            if ($q) {
                $where[]  = "l.license_key LIKE ?";
                $params[] = "%$q%";
            }
            if ($status && in_array($status, ['active', 'banned', 'expired'], true)) {
                $where[]  = "l.status = ?";
                $params[] = $status;
            }
            if ($owner_email) {
                $where[]  = "u.email LIKE ?";
                $params[] = "%$owner_email%";
            }

            $wc = implode(' AND ', $where);

            $stmt = $db->prepare("SELECT COUNT(*) as total FROM licenses l LEFT JOIN packages p ON l.package_id = p.id LEFT JOIN users u ON p.owner_user_id = u.id WHERE $wc");
            $stmt->execute($params);
            $total = (int)$stmt->fetch()['total'];

            $params[] = $offset;
            $params[] = $limit;
            $stmt = $db->prepare("
                SELECT l.id,
                    CONCAT(LEFT(l.license_key, 8), '...') as key_prefix,
                    l.status, l.expires_at, l.max_devices, l.devices_used,
                    p.name as package_name, p.id as package_id
                FROM licenses l
                LEFT JOIN packages p ON l.package_id = p.id
                LEFT JOIN users u ON p.owner_user_id = u.id
                WHERE $wc
                ORDER BY l.created_at DESC
                LIMIT ?, ?
            ");
            $stmt->execute($params);

            echo json_encode(['items' => $stmt->fetchAll(), 'total' => $total]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // MASTER: USERS
        // ══════════════════════════════════════════════════════════════════════

        case 'users_list': {
            requireMaster();
            $stmt = $db->query("
                SELECT id, email, role, status, plan_id, max_packages_override, credits, credits_unlimited, created_at
                FROM users ORDER BY created_at DESC
            ");
            echo json_encode(['users' => $stmt->fetchAll()]);
            break;
        }

        case 'users_create': {
            requireMaster();
            $data  = jsonBody();
            $email = trim($data['email'] ?? '');

            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
                http_response_code(400);
                echo json_encode(['error' => 'Valid email required (max 255 chars)']);
                break;
            }

            $stmt = $db->prepare("SELECT id FROM users WHERE email = ?");
            $stmt->execute([$email]);
            if ($stmt->fetch()) {
                http_response_code(409);
                echo json_encode(['error' => 'A user with this email already exists']);
                break;
            }

            $role = $data['role'] ?? 'user';
            if (!in_array($role, ['user', 'master_admin'], true)) $role = 'user';

            $status = $data['status'] ?? 'active';
            if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';

            $password          = bin2hex(random_bytes(8));
            $password_hash     = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            $credits_unlimited = !empty($data['credits_unlimited']) ? 1 : 0;

            $stmt = $db->prepare("
                INSERT INTO users (email, password_hash, role, status, plan_id, max_packages_override, credits, credits_unlimited, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $email,
                $password_hash,
                $role,
                $status,
                $data['plan_id']               ?? null,
                $data['max_packages_override'] ?? null,
                max(0, (int)($data['credits']  ?? 0)),
                $credits_unlimited,
            ]);

            $new_id = $db->lastInsertId();
            logAudit($db, 'user_create', 'user', $new_id);

            sendEmail(
                $email,
                'M3SB — Your Account Has Been Created',
                buildAccountCreatedEmail($email, $password)
            );

            ok(['temp_password' => $password, 'email_sent' => true]);
            break;
        }

        case 'users_patch': {
            requireMaster();
            $id   = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid user ID']); break; }

            $data = jsonBody();

            if (!empty($data['reset_password'])) {
                $stmt = $db->prepare("SELECT email FROM users WHERE id = ?");
                $stmt->execute([$id]);
                $target_user = $stmt->fetch();

                if (!$target_user) {
                    http_response_code(404);
                    echo json_encode(['error' => 'User not found']);
                    break;
                }

                $password      = bin2hex(random_bytes(8));
                $password_hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
                $db->prepare("UPDATE users SET password_hash = ?, password_changed_at = NOW() WHERE id = ?")->execute([$password_hash, $id]);
                logAudit($db, 'user_reset_password', 'user', $id);

                sendEmail(
                    $target_user['email'],
                    'M3SB — Your Password Has Been Reset',
                    buildPasswordResetByAdminEmail($target_user['email'], $password)
                );

                ok(['temp_password' => $password, 'email_sent' => true]);
                break;
            }

            $role = $data['role'] ?? 'user';
            if (!in_array($role, ['user', 'master_admin'], true)) $role = 'user';

            $status = $data['status'] ?? 'active';
            if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';

            $credits_unlimited = !empty($data['credits_unlimited']) ? 1 : 0;
            $stmt = $db->prepare("
                UPDATE users SET
                    status                = ?,
                    role                  = ?,
                    plan_id               = ?,
                    max_packages_override = ?,
                    credits               = ?,
                    credits_unlimited     = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $status,
                $role,
                $data['plan_id']               ?? null,
                $data['max_packages_override'] ?? null,
                max(0, (int)($data['credits']  ?? 0)),
                $credits_unlimited,
                $id,
            ]);
            logAudit($db, 'user_update', 'user', $id);
            ok();
            break;
        }

        case 'users_delete': {
            requireMaster();
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid user ID']); break; }

            if ($id === (int)$_SESSION['user_id']) {
                http_response_code(400);
                echo json_encode(['error' => 'Cannot delete your own account']);
                break;
            }

            logAudit($db, 'user_delete', 'user', $id);

            $db->beginTransaction();
            try {
                $stmt = $db->prepare("SELECT id FROM packages WHERE owner_user_id = ?");
                $stmt->execute([$id]);
                $pkgs = $stmt->fetchAll();
                foreach ($pkgs as $pkg) {
                    $db->prepare("DELETE FROM license_devices WHERE license_id IN (SELECT id FROM licenses WHERE package_id = ?)")->execute([$pkg['id']]);
                    $db->prepare("DELETE FROM licenses WHERE package_id = ?")->execute([$pkg['id']]);
                }
                $db->prepare("DELETE FROM packages WHERE owner_user_id = ?")->execute([$id]);
                $db->prepare("DELETE FROM credits_ledger WHERE user_id = ?")->execute([$id]);
                $db->prepare("DELETE FROM email_verifications WHERE user_id = ?")->execute([$id]);
                $db->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            ok();
            break;
        }

        case 'user_secret_get': {
            requireMaster();
            $id   = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid user ID']); break; }

            $stmt = $db->prepare("SELECT user_secret FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $row  = $stmt->fetch();
            echo json_encode(['user_secret' => $row['user_secret'] ?? '']);
            break;
        }

        case 'user_secret_regen': {
            requireMaster();
            $id     = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid user ID']); break; }

            $secret = bin2hex(random_bytes(32));
            $stmt   = $db->prepare("UPDATE users SET user_secret = ? WHERE id = ?");
            $stmt->execute([$secret, $id]);
            logAudit($db, 'user_secret_regen', 'user', $id);
            echo json_encode(['user_secret' => $secret]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // MASTER: AUDIT LOG
        // ══════════════════════════════════════════════════════════════════════

        case 'audit_list': {
            requireMaster();
            $limit  = max(1, min(200, (int)($_GET['limit']  ?? 50)));
            $offset = max(0, (int)($_GET['offset'] ?? 0));

            $stmt2 = $db->query("SELECT COUNT(*) as total FROM audit_logs");
            $total  = (int)$stmt2->fetch()['total'];

            $stmt = $db->prepare("
                SELECT a.*, u.email as actor_email
                FROM audit_logs a
                LEFT JOIN users u ON a.actor_user_id = u.id
                ORDER BY a.created_at DESC
                LIMIT ?, ?
            ");
            $stmt->execute([$offset, $limit]);
            $items = $stmt->fetchAll();

            echo json_encode(['items' => $items, 'logs' => $items, 'total' => $total]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // MASTER: IP BANS
        // ══════════════════════════════════════════════════════════════════════

        case 'ip_bans_list': {
            requireMaster();
            $stmt = $db->query("SELECT * FROM ip_bans ORDER BY created_at DESC");
            echo json_encode(['items' => $stmt->fetchAll()]);
            break;
        }

        case 'ip_ban_create': {
            requireMaster();
            $data    = jsonBody();
            $ip      = trim($data['ip'] ?? '');
            $reason  = substr(trim($data['reason'] ?? ''), 0, 500);
            $hours   = (int)($data['hours'] ?? 0);
            $expires = $hours > 0 ? date('Y-m-d H:i:s', time() + $hours * 3600) : null;

            if (!$ip || !filter_var($ip, FILTER_VALIDATE_IP)) {
                http_response_code(400);
                echo json_encode(['error' => 'Valid IP address required']);
                break;
            }

            $stmt = $db->prepare("INSERT INTO ip_bans (ip, reason, expires_at, created_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE reason = ?, expires_at = ?");
            $stmt->execute([$ip, $reason, $expires, $reason, $expires]);
            logAudit($db, 'ip_ban_create', 'ip_ban', $ip);
            ok();
            break;
        }

        case 'ip_ban_delete': {
            requireMaster();
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid ban ID']); break; }

            $db->prepare("DELETE FROM ip_bans WHERE id = ?")->execute([$id]);
            logAudit($db, 'ip_ban_delete', 'ip_ban', $id);
            ok();
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // MASTER: SUSPICIOUS ACTIVITY LOG
        // ══════════════════════════════════════════════════════════════════════

        case 'suspicious_list': {
            requireMaster();
            $limit  = max(1, min(200, (int)($_GET['limit']  ?? 50)));
            $offset = max(0, (int)($_GET['offset'] ?? 0));

            try {
                $stmt = $db->prepare("SELECT COUNT(*) as total FROM suspicious_logs");
                $stmt->execute();
                $total = (int)$stmt->fetch()['total'];

                $stmt = $db->prepare("SELECT * FROM suspicious_logs ORDER BY created_at DESC LIMIT ?, ?");
                $stmt->execute([$offset, $limit]);
                echo json_encode(['items' => $stmt->fetchAll(), 'total' => $total]);
            } catch (\Throwable $e) {
                echo json_encode(['items' => [], 'total' => 0]);
            }
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // MASTER: CREDITS
        // ══════════════════════════════════════════════════════════════════════

        case 'credits_balance': {
            requireMaster();
            $stmt    = $db->query("SELECT SUM(credits) as balance FROM users");
            $balance = (int)($stmt->fetch()['balance'] ?? 0);
            echo json_encode(['balance' => $balance]);
            break;
        }

        case 'credits_ledger': {
            requireMaster();
            $limit  = max(1, min(200, (int)($_GET['limit']  ?? 50)));
            $offset = max(0, (int)($_GET['offset'] ?? 0));

            $stmt2 = $db->query("SELECT COUNT(*) as total FROM credits_ledger");
            $total  = (int)$stmt2->fetch()['total'];

            $stmt = $db->prepare("
                SELECT cl.*, u.email as user_email
                FROM credits_ledger cl
                LEFT JOIN users u ON cl.user_id = u.id
                ORDER BY cl.created_at DESC
                LIMIT ?, ?
            ");
            $stmt->execute([$offset, $limit]);

            echo json_encode(['items' => $stmt->fetchAll(), 'total' => $total]);
            break;
        }

        case 'credits_grant': {
            requireMaster();
            $data   = jsonBody();
            $user   = trim($data['user']   ?? '');
            $amount = (int)($data['amount'] ?? 0);
            $note   = substr(trim($data['note'] ?? ''), 0, 500);

            if (!$user || $amount < 1) {
                http_response_code(400);
                echo json_encode(['error' => 'User and positive amount required']);
                break;
            }

            if (is_numeric($user)) {
                $stmt = $db->prepare("SELECT id FROM users WHERE id = ?");
            } else {
                $stmt = $db->prepare("SELECT id FROM users WHERE email = ?");
            }
            $stmt->execute([$user]);
            $user_row = $stmt->fetch();

            if (!$user_row) {
                http_response_code(404);
                echo json_encode(['error' => 'User not found']);
                break;
            }

            $user_id = $user_row['id'];
            $db->prepare("UPDATE users SET credits = credits + ? WHERE id = ?")->execute([$amount, $user_id]);
            $db->prepare("INSERT INTO credits_ledger (user_id, amount, type, note, created_at) VALUES (?, ?, 'grant', ?, NOW())")->execute([$user_id, $amount, $note]);

            logAudit($db, 'credits_grant', 'user', $user_id);
            ok();
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // MASTER: UDID ENROLLMENTS
        // ══════════════════════════════════════════════════════════════════════

        case 'udid_list_admin': {
            if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'master_admin') {
                http_response_code(403);
                echo json_encode(['error' => 'Access denied']);
                break;
            }

            $limit  = max(1, min(200, (int)($_GET['limit']  ?? 50)));
            $offset = max(0, (int)($_GET['offset'] ?? 0));
            $status = trim($_GET['status'] ?? '');

            $where  = ["1=1"];
            $params = [];
            if ($status && in_array($status, ['pending', 'completed', 'expired'], true)) {
                $where[]  = "status = ?";
                $params[] = $status;
            }
            $wc = implode(' AND ', $where);

            $stmt2 = $db->prepare("SELECT COUNT(*) as total FROM udid_enrollments WHERE $wc");
            $stmt2->execute($params);
            $total = (int)$stmt2->fetch()['total'];

            $params[] = $offset;
            $params[] = $limit;
            $stmt = $db->prepare("SELECT * FROM udid_enrollments WHERE $wc ORDER BY created_at DESC LIMIT ?, ?");
            $stmt->execute($params);

            echo json_encode(['items' => $stmt->fetchAll(), 'total' => $total]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // SDK ENDPOINTS (PUBLIC — ANTI-CRACK PROTECTED)
        // ══════════════════════════════════════════════════════════════════════

        case 'sdk_verify': {
            $data = jsonBody() ?: [];

            $package_token = trim($data['token']       ?? $data['package_token'] ?? '');
            $license_key   = trim($data['license_key'] ?? '');
            $device_id     = trim($data['udid']        ?? $data['device_id']     ?? '');
            $real_udid     = trim($data['real_udid']   ?? $data['udid']          ?? '');
            $client_hash   = trim($data['client_hash'] ?? $_SERVER['HTTP_X_CLIENT_HASH'] ?? '');
            $app_version   = trim($data['app_version'] ?? '');

            if (!$license_key || !$package_token) {
                http_response_code(400);
                $resp = ['valid' => false, 'message' => 'Missing license_key or token'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            // Input length validation
            if (strlen($license_key) > 255 || strlen($package_token) > 128) {
                trackFailedAttempt($db, $client_ip, 'sdk_verify');
                $resp = ['valid' => false, 'message' => 'Invalid input'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            // IP ban check (redundant but explicit for SDK path)
            if ($ip_ban) {
                $resp = ['valid' => false, 'status' => 'ip_banned', 'message' => 'Access denied'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            // Client integrity check
            if ($client_hash && ENABLE_SSL_PINNING_CHECK) {
                $expectedHash = hash_hmac('sha256', $package_token . '.' . ($app_version ?: '0'), SDK_SIGNING_KEY);
                if (!hash_equals($expectedHash, $client_hash)) {
                    trackFailedAttempt($db, $client_ip, 'client_integrity');
                    logSuspicious($db, $client_ip, 'client_integrity_fail', "hash=$client_hash");
                    $resp = ['valid' => false, 'status' => 'integrity_fail', 'message' => 'Client integrity check failed'];
                    echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                    break;
                }
            }

            // Package lookup
            $stmt = $db->prepare("SELECT * FROM packages WHERE token = ? AND status = 'active'");
            $stmt->execute([$package_token]);
            $package = $stmt->fetch();

            if (!$package) {
                trackFailedAttempt($db, $client_ip, 'sdk_verify');
                $resp = ['valid' => false, 'status' => 'invalid_package', 'message' => 'Invalid or inactive package'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            // License lookup
            $stmt = $db->prepare("SELECT * FROM licenses WHERE license_key = ? AND package_id = ?");
            $stmt->execute([$license_key, $package['id']]);
            $license = $stmt->fetch();

            if (!$license) {
                trackFailedAttempt($db, $client_ip, 'sdk_verify');
                $resp = ['valid' => false, 'status' => 'not_found', 'message' => 'License key not found'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            if ($license['status'] === 'banned') {
                $resp = ['valid' => false, 'status' => 'banned', 'message' => 'License is banned'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            // Check expiration
            if ($license['expires_at'] && strtotime($license['expires_at']) < time()) {
                $db->prepare("UPDATE licenses SET status = 'expired' WHERE id = ?")->execute([$license['id']]);
                $resp = ['valid' => false, 'status' => 'expired', 'message' => 'License has expired'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            // HWID lock check — timing-safe comparison
            if (!empty($license['hwid_lock']) && $device_id) {
                $device_hash = hash('sha256', $device_id . ANTI_TAMPER_SALT);
                if (!hash_equals($license['hwid_lock'], $device_hash)) {
                    $resp = ['valid' => false, 'status' => 'hwid_mismatch', 'message' => 'Device not authorized for this license'];
                    echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                    break;
                }
            }

            // Device registration
            if ($device_id) {
                $mode        = $package['device_id_mode'] ?? 'udid';
                $hash_to_use = ($mode === 'udid' && $real_udid)
                    ? hash('sha256', $real_udid . ANTI_TAMPER_SALT)
                    : hash('sha256', $device_id . ANTI_TAMPER_SALT);
                $udid_store  = $real_udid ?: null;

                $stmt = $db->prepare("SELECT id FROM license_devices WHERE license_id = ? AND device_id_hash = ?");
                $stmt->execute([$license['id'], $hash_to_use]);
                $existing = $stmt->fetch();

                if ($existing) {
                    $db->prepare("UPDATE license_devices SET last_seen_at = NOW(), real_udid = COALESCE(?, real_udid) WHERE id = ?")
                       ->execute([$udid_store, $existing['id']]);
                } else {
                    $current = (int)$license['devices_used'];
                    $max     = (int)$license['max_devices'];

                    if ($max > 0 && $current >= $max) {
                        $resp = [
                            'valid'   => false,
                            'status'  => 'device_limit',
                            'message' => "Device limit reached ($current/$max)",
                        ];
                        echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                        break;
                    }

                    $db->prepare("INSERT INTO license_devices (license_id, device_id_hash, real_udid, first_seen_at, last_seen_at) VALUES (?, ?, ?, NOW(), NOW())")
                       ->execute([$license['id'], $hash_to_use, $udid_store]);

                    $db->prepare("UPDATE licenses SET devices_used = devices_used + 1 WHERE id = ?")->execute([$license['id']]);

                    if (!$license['activated_at']) {
                        $db->prepare("UPDATE licenses SET activated_at = NOW() WHERE id = ?")->execute([$license['id']]);
                    }

                    // Auto-bind HWID on first device
                    if (empty($license['hwid_lock']) && $device_id) {
                        $hwid_hash = hash('sha256', $device_id . ANTI_TAMPER_SALT);
                        $db->prepare("UPDATE licenses SET hwid_lock = ? WHERE id = ? AND hwid_lock IS NULL")
                           ->execute([$hwid_hash, $license['id']]);
                    }
                }
            }

            // Clear failed attempts on success
            $db->prepare("DELETE FROM failed_attempts WHERE ip = ? AND type = 'sdk_verify'")->execute([$client_ip]);

            $stmt = $db->prepare("SELECT devices_used FROM licenses WHERE id = ?");
            $stmt->execute([$license['id']]);
            $upd = $stmt->fetch();

            // Build response with anti-tamper signature
            $resp = [
                'valid'        => true,
                'status'       => 'active',
                'allow_inject' => (int)$package['allow_inject'],
                'device_mode'  => $package['device_id_mode'],
                'expires_at'   => $license['expires_at'],
                'max_devices'  => (int)$license['max_devices'],
                'devices_used' => (int)($upd['devices_used'] ?? $license['devices_used']),
                'message'      => 'License valid',
                'ts'           => time(),
            ];

            $resp['response_sig'] = hash_hmac('sha256', json_encode($resp), ANTI_TAMPER_SALT);

            echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
            break;
        }

        case 'sdk_check': {
            // Accept both GET and POST for sdk_check
            $license_key   = trim($_POST['license_key']   ?? $_GET['license_key']   ?? '');
            $package_token = trim($_POST['token']         ?? $_GET['token']         ?? $_POST['package_token'] ?? $_GET['package_token'] ?? '');

            if (!$license_key || !$package_token) {
                http_response_code(400);
                $resp = ['valid' => false, 'message' => 'Missing license_key or token'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            if (strlen($license_key) > 255 || strlen($package_token) > 128) {
                $resp = ['valid' => false, 'message' => 'Invalid input'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            $stmt = $db->prepare("
                SELECT l.status, l.expires_at, l.max_devices, l.devices_used,
                       p.allow_inject, p.device_id_mode, p.latest_version, p.update_url
                FROM licenses l
                JOIN packages p ON l.package_id = p.id
                WHERE l.license_key = ? AND p.token = ? AND p.status = 'active'
            ");
            $stmt->execute([$license_key, $package_token]);
            $row = $stmt->fetch();

            if (!$row) {
                trackFailedAttempt($db, $client_ip, 'sdk_check');
                $resp = ['valid' => false, 'status' => 'not_found'];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            $expired = $row['expires_at'] && strtotime($row['expires_at']) < time();
            $valid   = $row['status'] === 'active' && !$expired;

            $resp = [
                'valid'          => $valid,
                'status'         => $expired ? 'expired' : $row['status'],
                'allow_inject'   => (int)$row['allow_inject'],
                'device_mode'    => $row['device_id_mode'],
                'expires_at'     => $row['expires_at'],
                'max_devices'    => (int)$row['max_devices'],
                'devices_used'   => (int)$row['devices_used'],
                'latest_version' => $row['latest_version'],
                'update_url'     => $row['update_url'],
                'ts'             => time(),
            ];

            $resp['response_sig'] = hash_hmac('sha256', json_encode($resp), ANTI_TAMPER_SALT);

            echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
            break;
        }

        case 'sdk_heartbeat': {
            $data        = jsonBody() ?: [];
            $license_key = trim($data['license_key'] ?? '');
            $token       = trim($data['token']       ?? '');

            if (!$license_key || !$token) {
                $resp = ['alive' => false];
                echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
                break;
            }

            $stmt = $db->prepare("
                SELECT l.status, l.expires_at
                FROM licenses l
                JOIN packages p ON l.package_id = p.id
                WHERE l.license_key = ? AND p.token = ? AND p.status = 'active'
            ");
            $stmt->execute([$license_key, $token]);
            $row = $stmt->fetch();

            $alive = false;
            if ($row) {
                $expired = $row['expires_at'] && strtotime($row['expires_at']) < time();
                $alive   = $row['status'] === 'active' && !$expired;
            }

            $resp = ['alive' => $alive, 'ts' => time()];
            $resp['sig'] = hash_hmac('sha256', json_encode($resp), ANTI_TAMPER_SALT);

            echo json_encode(OBFUSCATE_RESPONSES ? encryptResponse($resp) : $resp);
            break;
        }

        case 'udid': {
            $udid = $_SERVER['HTTP_X_UDID'] ?? $_GET['udid'] ?? '';
            $udid = preg_replace('/[^A-Fa-f0-9\-]/', '', $udid);
            echo json_encode(['udid' => $udid, 'message' => $udid ? 'OK' : 'UDID not provided']);
            break;
        }

        case 'udid_status': {
            $challenge = trim($_GET['challenge'] ?? '');
            if (!$challenge || !preg_match('/^[a-f0-9]{64}$/', $challenge)) {
                echo json_encode(['status' => 'invalid']);
                break;
            }

            $stmt = $db->prepare("SELECT udid, status FROM udid_enrollments WHERE challenge_id = ?");
            $stmt->execute([$challenge]);
            $row = $stmt->fetch();

            echo json_encode([
                'status' => $row['status'] ?? 'not_found',
                'udid'   => $row['status'] === 'completed' ? $row['udid'] : null,
            ]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // RESELLERS
        // ══════════════════════════════════════════════════════════════════════

        case 'resellers_list': {
            requireMaster();
            $stmt = $db->query("
                SELECT r.*, p.name as package_name, u.email as created_by_email
                FROM resellers r
                LEFT JOIN packages p ON r.package_id = p.id
                LEFT JOIN users u ON r.created_by = u.id
                ORDER BY r.created_at DESC
            ");
            echo json_encode(['resellers' => $stmt->fetchAll()]);
            break;
        }

        case 'resellers_create': {
            requireMaster();
            $data  = jsonBody();
            $email = trim($data['email'] ?? '');
            $package_id = (int)($data['package_id'] ?? 0);
            $credits = max(0, (int)($data['credits'] ?? 0));

            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
                http_response_code(400);
                echo json_encode(['error' => 'Valid email required']);
                break;
            }
            if ($package_id <= 0) {
                http_response_code(400);
                echo json_encode(['error' => 'Select a package']);
                break;
            }

            // Check package exists
            $pstmt = $db->prepare("SELECT id FROM packages WHERE id = ?");
            $pstmt->execute([$package_id]);
            if (!$pstmt->fetch()) {
                http_response_code(404);
                echo json_encode(['error' => 'Package not found']);
                break;
            }

            // Check duplicate
            $stmt = $db->prepare("SELECT id FROM resellers WHERE email = ?");
            $stmt->execute([$email]);
            if ($stmt->fetch()) {
                http_response_code(409);
                echo json_encode(['error' => 'Reseller with this email already exists']);
                break;
            }

            $password      = bin2hex(random_bytes(8));
            $password_hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

            $stmt = $db->prepare("
                INSERT INTO resellers (email, password_hash, package_id, credits, status, created_by, created_at)
                VALUES (?, ?, ?, ?, 'active', ?, NOW())
            ");
            $stmt->execute([$email, $password_hash, $package_id, $credits, $_SESSION['user_id']]);
            $new_id = $db->lastInsertId();
            logAudit($db, 'reseller_create', 'reseller', $new_id);
            ok(['temp_password' => $password, 'reseller_id' => $new_id]);
            break;
        }

        case 'resellers_patch': {
            requireMaster();
            $id   = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid ID']); break; }
            $data = jsonBody();

            if (!empty($data['reset_password'])) {
                $password      = bin2hex(random_bytes(8));
                $password_hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
                $db->prepare("UPDATE resellers SET password_hash = ? WHERE id = ?")->execute([$password_hash, $id]);
                logAudit($db, 'reseller_reset_password', 'reseller', $id);
                ok(['temp_password' => $password]);
                break;
            }

            $status = $data['status'] ?? 'active';
            if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';

            $stmt = $db->prepare("UPDATE resellers SET status = ?, credits = ?, package_id = ? WHERE id = ?");
            $stmt->execute([
                $status,
                max(0, (int)($data['credits'] ?? 0)),
                (int)($data['package_id'] ?? 0),
                $id,
            ]);
            logAudit($db, 'reseller_update', 'reseller', $id);
            ok();
            break;
        }

        case 'resellers_delete': {
            requireMaster();
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid ID']); break; }
            $db->prepare("DELETE FROM resellers WHERE id = ?")->execute([$id]);
            logAudit($db, 'reseller_delete', 'reseller', $id);
            ok();
            break;
        }

        case 'reseller_generate_key': {
            requireMaster();
            $data = jsonBody();
            $reseller_id = (int)($data['reseller_id'] ?? 0);
            $duration = trim($data['duration'] ?? 'month');

            if ($reseller_id <= 0) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid reseller']);
                break;
            }

            // Get reseller
            $rstmt = $db->prepare("SELECT * FROM resellers WHERE id = ? AND status = 'active'");
            $rstmt->execute([$reseller_id]);
            $reseller = $rstmt->fetch();
            if (!$reseller) {
                http_response_code(404);
                echo json_encode(['error' => 'Reseller not found or inactive']);
                break;
            }

            // Credit cost
            $costs = ['day' => 1, 'week' => 3, 'month' => 5];
            $cost = $costs[$duration] ?? 5;
            $daysMap = ['day' => 1, 'week' => 7, 'month' => 30];
            $add_days = $daysMap[$duration] ?? 30;

            if ($reseller['credits'] < $cost) {
                http_response_code(400);
                echo json_encode(['error' => 'Not enough credits. Need ' . $cost . ', have ' . $reseller['credits']]);
                break;
            }

            // Generate key
            $randomPart = strtoupper(substr(bin2hex(random_bytes(6)), 0, 11));
            $key = 'M3SBAPI-' . $duration . '-' . $randomPart;
            $expires = date('Y-m-d H:i:s', strtotime("+$add_days days"));

            $db->beginTransaction();
            try {
                $db->prepare("INSERT INTO licenses (package_id, license_key, max_devices, duration_days, expires_at, note, status, created_at) VALUES (?, ?, 1, ?, ?, ?, 'active', NOW())")
                   ->execute([$reseller['package_id'], $key, $add_days, $expires, 'Generated by reseller: ' . $reseller['email']]);
                $db->prepare("UPDATE resellers SET credits = credits - ? WHERE id = ?")->execute([$cost, $reseller_id]);
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }

            logAudit($db, 'reseller_generate_key', 'reseller', $reseller_id);
            ok(['key' => $key, 'cost' => $cost, 'remaining_credits' => $reseller['credits'] - $cost]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // ALL PACKAGES (MASTER ONLY)
        // ══════════════════════════════════════════════════════════════════════

        case 'all_packages_list': {
            requireMaster();
            $stmt = $db->query("
                SELECT p.*, u.email as owner_email,
                    (SELECT COUNT(*) FROM licenses WHERE package_id = p.id) as license_count,
                    (SELECT COUNT(*) FROM licenses WHERE package_id = p.id AND status = 'active') as active_license_count,
                    (SELECT COUNT(*) FROM licenses WHERE package_id = p.id AND status = 'banned') as banned_license_count
                FROM packages p
                LEFT JOIN users u ON p.owner_user_id = u.id
                ORDER BY p.created_at DESC
            ");
            echo json_encode(['packages' => $stmt->fetchAll()]);
            break;
        }

        case 'all_packages_reveal_token': {
            requireMaster();
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid package ID']); break; }
            $stmt = $db->prepare("SELECT token FROM packages WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            echo json_encode(['token' => $row['token'] ?? '']);
            break;
        }

        case 'all_packages_generate_key': {
            requireMaster();
            $data = jsonBody();
            $pkg_id  = (int)($data['package_id'] ?? 0);
            $add_days = !empty($data['add_days']) ? (int)$data['add_days'] : null;
            $max_devs = max(1, (int)($data['max_devices'] ?? 1));

            if ($pkg_id <= 0) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid package']);
                break;
            }

            $expires = $add_days ? date('Y-m-d H:i:s', strtotime("+$add_days days")) : null;
            $durationLabel = 'key';
            if ($add_days) {
                if ($add_days >= 28) $durationLabel = 'month';
                elseif ($add_days >= 7) $durationLabel = 'week';
                else $durationLabel = 'day';
            }
            $randomPart = strtoupper(substr(bin2hex(random_bytes(6)), 0, 11));
            $key = 'M3SBAPI-' . $durationLabel . '-' . $randomPart;

            $stmt = $db->prepare("INSERT INTO licenses (package_id, license_key, max_devices, duration_days, expires_at, note, status, created_at) VALUES (?, ?, ?, ?, ?, 'Admin generated', 'active', NOW())");
            $stmt->execute([$pkg_id, $key, $max_devs, $add_days, $expires]);

            logAudit($db, 'admin_generate_key', 'package', $pkg_id);
            ok(['key' => $key, 'license_key' => $key]);
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // ALIASES
        // ══════════════════════════════════════════════════════════════════════

        case 'aliases_list': {
            $user_id = $_SESSION['user_id'] ?? 0;
            if (!$user_id) { http_response_code(401); echo json_encode(['error' => 'Not logged in']); break; }
            $stmt = $db->prepare("SELECT * FROM aliases WHERE user_id = ? ORDER BY created_at DESC");
            $stmt->execute([$user_id]);
            echo json_encode(['aliases' => $stmt->fetchAll()]);
            break;
        }

        case 'aliases_create': {
            $user_id = $_SESSION['user_id'] ?? 0;
            if (!$user_id) { http_response_code(401); echo json_encode(['error' => 'Not logged in']); break; }

            $data = jsonBody();
            $alias_name = strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', $data['alias_name'] ?? '')));

            if (!$alias_name || strlen($alias_name) > 50 || strlen($alias_name) < 2) {
                http_response_code(400);
                echo json_encode(['error' => 'Alias must be 2-50 alphanumeric characters']);
                break;
            }

            // Check limit for non-master users
            if (($_SESSION['user_role'] ?? '') !== 'master_admin') {
                $cstmt = $db->prepare("SELECT COUNT(*) as cnt FROM aliases WHERE user_id = ?");
                $cstmt->execute([$user_id]);
                if ((int)$cstmt->fetch()['cnt'] >= 10) {
                    http_response_code(400);
                    echo json_encode(['error' => 'Maximum 10 aliases allowed']);
                    break;
                }
            }

            // Check duplicate
            $stmt = $db->prepare("SELECT id FROM aliases WHERE user_id = ? AND alias_name = ?");
            $stmt->execute([$user_id, $alias_name]);
            if ($stmt->fetch()) {
                http_response_code(409);
                echo json_encode(['error' => 'Alias already exists']);
                break;
            }

            $stmt = $db->prepare("INSERT INTO aliases (user_id, alias_name, created_at) VALUES (?, ?, NOW())");
            $stmt->execute([$user_id, $alias_name]);
            $alias_id = $db->lastInsertId();
            logAudit($db, 'alias_create', 'alias', $alias_id);
            ok(['alias_id' => $alias_id, 'alias_name' => $alias_name]);
            break;
        }

        case 'aliases_delete': {
            $user_id = $_SESSION['user_id'] ?? 0;
            if (!$user_id) { http_response_code(401); echo json_encode(['error' => 'Not logged in']); break; }
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(['error' => 'Invalid ID']); break; }
            $db->prepare("DELETE FROM aliases WHERE id = ? AND user_id = ?")->execute([$id, $user_id]);
            logAudit($db, 'alias_delete', 'alias', $id);
            ok();
            break;
        }

        // ══════════════════════════════════════════════════════════════════════
        // 404
        // ══════════════════════════════════════════════════════════════════════

        default: {
            http_response_code(404);
            echo json_encode(['error' => 'Unknown action']);
        }
    }

    // Periodic cleanup (1% chance per request) — all using prepared statements
    if (mt_rand(1, 100) === 1) {
        $cutoffWindow = (int)(time() / RATE_LIMIT_WINDOW - 5);
        $cutoffNonce  = time() - 120;
        $cutoffCsrf   = time() - CSRF_TOKEN_EXPIRY;

        $db->prepare("DELETE FROM rate_limits WHERE window_start < ?")->execute([$cutoffWindow]);
        $db->prepare("DELETE FROM used_nonces WHERE used_at < ?")->execute([$cutoffNonce]);
        $db->exec("DELETE FROM email_verifications WHERE expires_at < NOW()");

        // Clean old suspicious logs (keep 30 days)
        try {
            $db->exec("DELETE FROM suspicious_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
        } catch (\Throwable $e) { /* Table may not exist */ }
    }

} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => 'Internal server error',
    ]);
    // Log error to file, never expose to client
    error_log('M3SB Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
}
