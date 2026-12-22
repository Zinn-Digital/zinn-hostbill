<?php
/**
 * P7-222: the address Zinn Digital posts your clients' service events to.
 *
 * Subscribe it once (POST /v1/reseller/webhook-subscriptions, or the reseller page in the
 * Zinn® dashboard) with the URL
 *   https://<your HostBill>/includes/modules/Hosting/zinn/webhook.php
 * and put the signing secret you are shown ONCE into zinn-webhook-config.php (copy
 * zinn-webhook-config.sample.php). A correctly signed site.* event sets the account whose "Zinn site id" (username) is the site to the
 * matching HostBill status; reseller.webhook_verify answers 200. A bad or stale signature is a
 * 401 and changes nothing; an event older than the last one applied changes nothing.
 *
 * @package Zinn\HostBill
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

require_once __DIR__ . '/ZinnHostBillClientPdoStore.php';

/** @param array<string,mixed> $body */
function zinn_webhook_answer(int $code, array $body): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    zinn_webhook_answer(405, ['error' => 'POST only']);
}
$zinnHeaders = [];
foreach ($_SERVER as $name => $value) {
    if (strncmp((string) $name, 'HTTP_', 5) === 0) {
        $zinnHeaders[str_replace('_', '-', strtolower(substr((string) $name, 5)))] = (string) $value;
    }
}
try {
    $zinnStore = ZinnHostBillClientPdoStore::fromConfig(require __DIR__ . '/zinn-webhook-config.php');
    $zinnAnswer = ZinnHostBillClient::receive((string) file_get_contents('php://input'), $zinnHeaders, $zinnStore);
} catch (\Throwable $e) {
    error_log('Zinn webhook: ' . $e->getMessage());
    zinn_webhook_answer(500, ['error' => 'the delivery could not be stored; Zinn will retry it']);
}
zinn_webhook_answer($zinnAnswer['code'], $zinnAnswer['body']);
