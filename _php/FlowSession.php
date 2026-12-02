<?php
declare(strict_types=1);

final class FlowSession
{
    public const COOKIE_NAME = "dhl_flow_sid";
    public const STEPS = [
        "none" => 0,
        "landing" => 1,
        "contact_saved" => 2,
        "paid" => 3,
    ];

    private const TTL_SEC = 4 * 60 * 60;
    private const PURGE_INTERVAL_SEC = 120;

    private static int $lastPurgeAt = 0;

    private static function sessionsDir(): string
    {
        return dirname(__DIR__) . "/_data/sessions";
    }

    public static function cookiePath(): string
    {
        $base = rtrim((string) lab_config()["base_path"], "/");
        return $base === "" ? "/" : $base;
    }

    private static function maybePurgeExpired(): void
    {
        $now = time();
        if ($now - self::$lastPurgeAt < self::PURGE_INTERVAL_SEC) {
            return;
        }
        self::$lastPurgeAt = $now;
        $dir = self::sessionsDir();
        if (!is_dir($dir)) {
            return;
        }
        $cutoff = $now - self::TTL_SEC;
        foreach (glob($dir . "/*.json") ?: [] as $file) {
            if (filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }

    /**
     * Exclusive read–modify–write for one session file (safe for parallel users and double-submit).
     *
     * @param callable(array): array $fn return payload; set ok=false to abort without treat as success merge
     * @return array{ok?:bool,session?:array,error?:string}
     */
    public static function mutate(string $sid, callable $fn): array
    {
        try {
            $path = self::pathFor($sid);
        } catch (InvalidArgumentException) {
            return ["ok" => false, "error" => "session_expired"];
        }
        if (!is_file($path)) {
            return ["ok" => false, "error" => "session_expired"];
        }
        $fp = fopen($path, "c+");
        if ($fp === false) {
            return ["ok" => false, "error" => "session_busy"];
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                return ["ok" => false, "error" => "session_busy"];
            }
            rewind($fp);
            $raw = stream_get_contents($fp);
            $session = json_decode($raw ?: "", true);
            if (!is_array($session)) {
                flock($fp, LOCK_UN);
                return ["ok" => false, "error" => "session_expired"];
            }
            $result = $fn($session);
            if (!is_array($result)) {
                flock($fp, LOCK_UN);
                return ["ok" => false, "error" => "server_error"];
            }
            if (isset($result["ok"]) && $result["ok"] === false) {
                flock($fp, LOCK_UN);
                return $result;
            }
            $session["touchedAt"] = time();
            $encoded = json_encode($session, JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                flock($fp, LOCK_UN);
                return ["ok" => false, "error" => "server_error"];
            }
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, $encoded);
            fflush($fp);
            flock($fp, LOCK_UN);
            return array_merge($result, ["session" => $session]);
        } finally {
            fclose($fp);
        }
    }

    private static function newSession(): array
    {
        return [
            "id" => bin2hex(random_bytes(16)),
            "csrf" => bin2hex(random_bytes(24)),
            "step" => "none",
            "tracking" => null,
            "contact" => null,
            "paidAt" => null,
            "feeEur" => "1.99",
            "createdAt" => time(),
            "touchedAt" => time(),
            "clientMeta" => null,
        ];
    }

    private static function pathFor(string $sid): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $sid)) {
            throw new InvalidArgumentException("bad_sid");
        }
        return self::sessionsDir() . "/" . $sid . ".json";
    }

    public static function load(string $sid): ?array
    {
        $path = self::pathFor($sid);
        if (!is_readable($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        $data = json_decode($raw ?: "", true);
        return is_array($data) ? $data : null;
    }

    public static function save(array $session): void
    {
        $dir = self::sessionsDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $session["touchedAt"] = time();
        file_put_contents(
            self::pathFor($session["id"]),
            json_encode($session, JSON_UNESCAPED_UNICODE),
            LOCK_EX
        );
    }

    public static function cookieId(): ?string
    {
        $sid = $_COOKIE[self::COOKIE_NAME] ?? null;
        return is_string($sid) && strlen($sid) >= 8 ? $sid : null;
    }

    public static function setCookie(string $sid, int $maxAge): void
    {
        $cfg = lab_config();
        $secure = !empty($cfg["secure_cookie"]);
        setcookie(self::COOKIE_NAME, $sid, [
            "expires" => time() + $maxAge,
            "path" => self::cookiePath(),
            "secure" => $secure,
            "httponly" => true,
            "samesite" => "Strict",
        ]);
    }

    public static function clearCookie(): void
    {
        self::setCookie("", time() - 3600);
    }

    public static function getOrCreate(): array
    {
        self::maybePurgeExpired();
        $sid = self::cookieId();
        if ($sid) {
            $session = self::load($sid);
            if ($session) {
                return $session;
            }
        }
        $session = self::newSession();
        self::save($session);
        self::setCookie($session["id"], self::TTL_SEC);
        return $session;
    }

    /** @return array{session?:array,error?:string} */
    public static function getForWrite(): array
    {
        self::maybePurgeExpired();
        $sid = self::cookieId();
        if ($sid) {
            $session = self::load($sid);
            if ($session) {
                return ["session" => $session];
            }
            self::clearCookie();
            return ["error" => "session_expired"];
        }
        $session = self::newSession();
        self::save($session);
        self::setCookie($session["id"], self::TTL_SEC);
        return ["session" => $session];
    }

    public static function rank(string $step): int
    {
        return self::STEPS[$step] ?? 0;
    }

    public static function onLandingPage(array &$session): void
    {
        if (self::rank($session["step"]) < self::rank("landing")) {
            $session["step"] = "landing";
        }
    }

    /** Clear completed flow so book/payment can be tested again (same session cookie). */
    public static function restartForRetest(array &$session): void
    {
        $session["step"] = "landing";
        unset($session["contact"], $session["paidAt"]);
    }

    public static function applyTracking(array &$session, string $raw = ""): void
    {
        $compact = preg_replace('/\s+/', "", $raw) ?? "";
        if (strlen($compact) >= 10) {
            $session["tracking"] = substr($compact, 0, 35);
        } elseif (empty($session["tracking"])) {
            $session["tracking"] = "JD0146001234567890123";
        }
    }

    public static function publicState(array $session): array
    {
        $contact = $session["contact"] ?? null;
        return [
            "step" => $session["step"],
            "contact" => $contact
                ? [
                    "fullName" => $contact["fullName"] ?? "",
                    "address" => $contact["address"] ?? "",
                    "phone" => $contact["phone"] ?? "",
                    "email" => $contact["email"] ?? "",
                ]
                : null,
            "paid" => ($session["step"] ?? "") === "paid",
            "paidAt" => $session["paidAt"] ?? null,
            "feeEur" => $session["feeEur"] ?? "1.99",
            "csrf" => $session["csrf"] ?? "",
        ];
    }

    public static function validateCsrf(array $session, ?string $token): bool
    {
        if (!is_string($token) || $token === "") {
            return false;
        }
        $expected = $session["csrf"] ?? "";
        return is_string($expected) && hash_equals($expected, $token);
    }

    public static function saveContact(array &$session, array $body): array
    {
        $combined = trim((string) ($body["fullName"] ?? ""));
        if ($combined === "") {
            $combined = trim(
                trim((string) ($body["firstName"] ?? "")) . " " . trim((string) ($body["lastName"] ?? ""))
            );
        }
        $fullName = substr($combined, 0, 120);
        $address = substr(trim((string) ($body["address"] ?? "")), 0, 400);
        $phone = substr(trim((string) ($body["phone"] ?? "")), 0, 40);
        $email = substr(trim((string) ($body["email"] ?? "")), 0, 120);
        if ($fullName === "" || $address === "" || $phone === "" || $email === "" || !str_contains($email, "@")) {
            return ["ok" => false, "error" => "invalid_contact"];
        }
        $session["contact"] = compact("fullName", "address", "phone", "email");
        $session["step"] = "contact_saved";
        return ["ok" => true];
    }

    public static function markPaid(array &$session, array $body): array
    {
        if (self::rank($session["step"] ?? "none") < self::rank("contact_saved") || empty($session["contact"])) {
            return ["ok" => false, "error" => "contact_required"];
        }
        $cardName = substr(trim((string) ($body["cardName"] ?? "")), 0, 120);
        $cardNumber = preg_replace('/\D/', "", (string) ($body["cardNumber"] ?? "")) ?? "";
        $cardExp = trim((string) ($body["cardExp"] ?? ""));
        $cardCvc = preg_replace('/\D/', "", (string) ($body["cardCvc"] ?? "")) ?? "";
        if ($cardName === "" || strlen($cardNumber) < 12 || !preg_match('/^\d{2}\/\d{2}$/', $cardExp) || strlen($cardCvc) < 3) {
            return ["ok" => false, "error" => "invalid_payment"];
        }
        $session["step"] = "paid";
        $session["paidAt"] = gmdate("c");
        return ["ok" => true];
    }

    public static function redirectForPage(string $pageName, array $session): ?string
    {
        $map = [
            "index.html" => "none",
            "book.html" => "landing",
            "payment.html" => "contact_saved",
            "thanks.html" => "paid",
        ];
        $required = $map[$pageName] ?? "none";
        $base = rtrim(self::cookiePath(), "/");
        if (self::rank($session["step"] ?? "none") < self::rank($required)) {
            if ($required === "landing") {
                return $base . "/";
            }
            if ($required === "contact_saved") {
                return $base . "/book.html";
            }
            if ($required === "paid") {
                return $base . "/payment.html";
            }
            return $base . "/";
        }
        return null;
    }

    public static function attachClientMeta(array &$session, array $meta): void
    {
        if ($meta) {
            $session["clientMeta"] = $meta;
        }
    }
}