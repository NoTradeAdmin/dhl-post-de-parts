<?php
declare(strict_types=1);

/** Load KEY=VALUE pairs from .env into getenv (only unset keys). */
function lab_load_dotenv(string $path): void
{
    if (!is_readable($path)) {
        return;
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        return;
    }
    foreach (preg_split('/\r\n|\n|\r/', $raw) as $line) {
        $line = trim($line);
        if ($line === "" || str_starts_with($line, "#")) {
            continue;
        }
        $eq = strpos($line, "=");
        if ($eq === false) {
            continue;
        }
        $key = trim(substr($line, 0, $eq));
        $val = trim(substr($line, $eq + 1));
        if ($val !== "" && (($val[0] === '"' && str_ends_with($val, '"')) || ($val[0] === "'" && str_ends_with($val, "'")))) {
            $val = substr($val, 1, -1);
        }
        if ($key !== "" && getenv($key) === false) {
            putenv("{$key}={$val}");
            $_ENV[$key] = $val;
        }
    }
}

lab_load_dotenv(dirname(__DIR__, 3) . "/.env");
lab_load_dotenv(dirname(__DIR__, 2) . "/.env");
lab_load_dotenv(dirname(__DIR__) . "/.env");

function lab_request_is_https(): bool
{
    if (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off") {
        return true;
    }
    $proto = $_SERVER["HTTP_X_FORWARDED_PROTO"] ?? $_SERVER["HTTP_X_FORWARDED_SSL"] ?? "";
    if (is_string($proto) && strcasecmp($proto, "https") === 0) {
        return true;
    }
    $port = (int) ($_SERVER["SERVER_PORT"] ?? 0);
    return $port === 443;
}

function lab_config(): array
{
    static $cfg;
    if ($cfg !== null) {
        return $cfg;
    }
    $defaults = [
        "base_path" => "/redelivery-failed",
        "secure_cookie" => lab_request_is_https(),
        "telegram_bot_token" => getenv("TELEGRAM_BOT_TOKEN") ?: "",
        "telegram_chat_id" => getenv("TELEGRAM_CHAT_ID") ?: "",
    ];
    $local = dirname(__DIR__) . "/config.local.php";
    if (is_readable($local)) {
        $loaded = require $local;
        if (is_array($loaded)) {
            $defaults = array_merge($defaults, $loaded);
        }
    }
    // Never set Secure cookies on plain HTTP — browsers drop them and the flow loses the session.
    if (!empty($defaults["secure_cookie"]) && !lab_request_is_https()) {
        $defaults["secure_cookie"] = false;
    }
    $cfg = $defaults;
    return $cfg;
}

function lab_json(int $status, array $body): void
{
    http_response_code($status);
    header("Content-Type: application/json; charset=utf-8");
    header("Cache-Control: no-store");
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
}

/** Run work after the HTTP response is sent (keeps concurrent users from blocking on Telegram). */
function lab_defer(callable $job): void
{
    $GLOBALS["_lab_defer_queue"] ??= [];
    $GLOBALS["_lab_defer_queue"][] = $job;
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;
    register_shutdown_function(static function (): void {
        if (function_exists("fastcgi_finish_request")) {
            @fastcgi_finish_request();
        }
        foreach ($GLOBALS["_lab_defer_queue"] ?? [] as $fn) {
            try {
                $fn();
            } catch (Throwable $e) {
                error_log("lab_defer: " . $e->getMessage());
            }
        }
    });
}

function lab_read_json_body(int $maxBytes = 32768): array
{
    $raw = file_get_contents("php://input") ?: "";
    if (strlen($raw) > $maxBytes) {
        throw new RuntimeException("body_too_large");
    }
    if ($raw === "") {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

require_once __DIR__ . "/FlowSession.php";
require_once __DIR__ . "/ClientMeta.php";
require_once __DIR__ . "/Telegram.php";