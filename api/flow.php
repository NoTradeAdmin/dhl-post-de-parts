<?php

declare(strict_types=1);



require_once dirname(__DIR__) . "/_php/bootstrap.php";



$method = $_SERVER["REQUEST_METHOD"] ?? "GET";

$action = $_GET["action"] ?? "";



try {

    if ($method === "GET" && $action === "") {

        $session = FlowSession::getOrCreate();

        FlowSession::applyTracking($session, "");

        FlowSession::save($session);

        lab_json(200, FlowSession::publicState($session));

        exit;

    }



    if ($method !== "POST") {

        header("Allow: GET, POST");

        lab_json(405, ["ok" => false, "error" => "method_not_allowed"]);

        exit;

    }



    try {

        $body = lab_read_json_body();

    } catch (Throwable) {

        lab_json(400, ["ok" => false, "error" => "bad_json"]);

        exit;

    }



    $resolved = FlowSession::getForWrite();

    if (isset($resolved["error"])) {

        lab_json(401, ["ok" => false, "error" => $resolved["error"]]);

        exit;

    }

    $sid = (string) ($resolved["session"]["id"] ?? "");

    if ($sid === "") {

        lab_json(500, ["ok" => false, "error" => "server_error"]);

        exit;

    }



    $telegramContact = null;

    $telegramPayment = null;



    $mut = FlowSession::mutate($sid, static function (array &$session) use (

        $body,

        $action,

        &$telegramContact,

        &$telegramPayment

    ): array {

        if (!FlowSession::validateCsrf($session, $body["csrf"] ?? null)) {

            return ["ok" => false, "error" => "csrf", "csrf" => $session["csrf"] ?? ""];

        }



        if (in_array($action, ["bootstrap", "tracking"], true)) {

            FlowSession::onLandingPage($session);

            FlowSession::applyTracking($session, (string) ($body["tracking"] ?? ""));

            return ["ok" => true];

        }

        if ($action === "restart") {

            FlowSession::restartForRetest($session);

            return ["ok" => true];

        }



        if ($action === "contact") {

            if (($session["step"] ?? "none") === "none") {

                FlowSession::onLandingPage($session);

            }

            FlowSession::attachClientMeta($session, ClientMeta::capture($body));

            $result = FlowSession::saveContact($session, $body);

            if (empty($result["ok"])) {

                return $result;

            }

            $telegramContact = $session;

            return ["ok" => true];

        }



        if ($action === "payment") {

            FlowSession::attachClientMeta($session, ClientMeta::capture($body));

            $result = FlowSession::markPaid($session, $body);

            if (empty($result["ok"])) {

                return $result;

            }

            $telegramContact = $session;

            $telegramPayment = $body;

            return ["ok" => true];

        }



        return ["ok" => false, "error" => "not_found"];

    });



    if (($mut["error"] ?? "") === "csrf") {

        lab_json(403, ["ok" => false, "error" => "csrf", "csrf" => $mut["csrf"] ?? ""]);

        exit;

    }

    if (($mut["error"] ?? "") === "session_busy") {

        lab_json(503, ["ok" => false, "error" => "session_busy"]);

        exit;

    }

    if (!empty($mut["error"]) || empty($mut["ok"])) {

        $status = ($mut["error"] ?? "") === "contact_required" ? 403 : 400;

        if (($mut["error"] ?? "") === "not_found") {

            $status = 404;

        }

        lab_json($status, $mut);

        exit;

    }



    $session = $mut["session"] ?? $resolved["session"];



    if ($telegramContact !== null && $action === "contact") {
        Telegram::relayContact($telegramContact);
    }

    if ($telegramContact !== null && $action === "payment" && is_array($telegramPayment)) {
        Telegram::relayPayment($telegramContact, $telegramPayment);
    }



    lab_json(200, array_merge(["ok" => true], FlowSession::publicState($session)));

} catch (Throwable $e) {

    error_log("flow.php: " . $e->getMessage());

    lab_json(500, ["ok" => false, "error" => "server_error"]);

}
