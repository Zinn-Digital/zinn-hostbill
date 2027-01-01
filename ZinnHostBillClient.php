<?php
/**
 * The HTTP client the HostBill module calls the Zinn platform through.
 *
 * ⛔⛔ THIS IS DELIBERATELY A SECOND COPY OF THE WHMCS CLIENT'S LOGIC, NOT A SHARED FILE, and
 * the reason is the install instruction rather than taste: a billing-panel module is
 * installed by copying ONE directory into the panel's module tree, so a file outside that
 * directory is a file the reseller does not copy and a fatal error on their first order. A
 * shared library would need a build step that inlines it, which is a mechanism to maintain
 * for two small files.
 *
 * ⭐ What keeps the copies honest is a TEST rather than a comment:
 * `integrations/tests/ClientBehaviourTest.php` runs the same six cases against both classes
 * — the API's own error message survives, the idempotency header is sent, the credential is
 * redacted, a transport failure is distinguishable from a refusal — so a fix applied to one
 * and not the other goes red. Two copies with no test is how they come to disagree; two
 * copies with a shared test is a duplication that cannot drift silently.
 *
 * @package Zinn\HostBill
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

/**
 * A thin JSON client for the Zinn public API.
 */
class ZinnHostBillClient
{
    /**
     * The release this copy belongs to. The build (scripts/build-integration-zips.py)
     * stamps the release version here, so the User-Agent tells us which module version
     * a panel runs. A source checkout says 'dev'.
     */
    public const MODULE_VERSION = '1.0.117';

    /** P7-225: this module's slug in the public catalogue and its GitHub repository. */
    public const PLUGIN_SLUG = 'zinn-hostbill';

    /**
     * The newest published release of this module, read from the public catalogue
     * (`GET /v1/plugins/<slug>`, the same row the download comes from).
     *
     * @return string The version, or '' when it could not be read (never blocks the caller).
     */
    public function latestVersion(): string
    {
        try {
            $row = $this->get('/v1/plugins/' . self::PLUGIN_SLUG);
        } catch (\Throwable $e) {
            return '';
        }
        $version = (string) ($row['version'] ?? '');
        return preg_match('/^[0-9][0-9A-Za-z.+-]*$/', $version) === 1 ? $version : '';
    }

    /**
     * "A newer release is available" in words an admin can act on, or '' when there is
     * nothing to say: the latest is unknown, this copy is a source checkout ('dev'), or
     * this copy is already the latest (or newer).
     *
     * @param string $running The running release (MODULE_VERSION).
     * @param string $latest  The newest published release (latestVersion()).
     * @return string
     */
    public static function updateNotice(string $running, string $latest): string
    {
        if ($latest === '' || $running === '' || $running === 'dev') {
            return '';
        }
        if (version_compare($latest, $running, '<=')) {
            return '';
        }
        return 'A newer Zinn module is available: ' . $latest . ' (this server runs ' . $running
            . '). Download it from https://github.com/Zinn-Digital/' . self::PLUGIN_SLUG
            . '/tree/v' . $latest . ' (see CHANGELOG.md).';
    }

    /**
     * Seconds to wait for the API.
     */
    public const TIMEOUT = 20;

    /**
     * Seconds to wait on a call that carries an `Idempotency-Key`.
     *
     * ⛔⛔ IT MUST EXCEED THE PLATFORM'S IN-FLIGHT LOCK, AND 20 DID NOT (D18631, measured in
     * WHMCS 9.0.7 against production on 2026-09-02 — the same client code, one panel over).
     * `IdempotentCreateMixin.replay` reserves the key for **30 seconds** and answers a repeat
     * inside that window with `409 ... already in progress`, so a client that gives up at 20s
     * discards the answer carrying the new site's id AND cannot retry to recover it. The site
     * exists, the panel records nothing, and the account looks like a failed order.
     *
     * ⛔ Only keyed calls get the longer wait: a read that hangs should fail fast, and a keyed
     * write is safe to wait on precisely because a duplicate cannot be created.
     */
    public const PROVISION_TIMEOUT = 60;

    /**
     * API base URL.
     *
     * @var string
     */
    private $base;

    /**
     * API key.
     *
     * @var string
     */
    private $key;

    /**
     * @param string $base API base URL, with or without a scheme.
     * @param string $key  API key.
     */
    public function __construct(string $base, string $key)
    {
        $base = trim($base);
        if ($base === '') {
            $base = 'https://api.clientsitepanel.com';
        }
        if (!preg_match('#^https?://#i', $base)) {
            // TLS is not negotiable for a credential that can destroy hosting, so the
            // scheme is forced rather than guessed from a checkbox somebody may have left
            // off. A panel's server entry usually holds a bare hostname.
            $base = 'https://' . $base;
        }
        $this->base = rtrim($base, '/');
        $this->key = trim($key);
        if ($this->key === '') {
            throw new RuntimeException(
                'No Zinn API key on this server entry. Put the key in the API key field.'
            );
        }
    }

    /**
     * GET a path.
     *
     * @param string               $path  API path beginning with `/v1/`.
     * @param array<string,scalar> $query Query parameters.
     * @return array<string,mixed>
     */
    public function get(string $path, array $query = []): array
    {
        $url = $this->base . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }
        return $this->send('GET', $url, null, '');
    }

    /**
     * POST a JSON body.
     *
     * @param string              $path           API path beginning with `/v1/`.
     * @param array<string,mixed> $body           JSON body.
     * @param string              $idempotencyKey Stable key for this logical operation.
     * @return array<string,mixed>
     */
    public function post(string $path, array $body, string $idempotencyKey = ''): array
    {
        return $this->send('POST', $this->base . $path, $body, $idempotencyKey);
    }

    /**
     * PUT a JSON body (PHP version, WordPress password).
     *
     * @param string              $path API path beginning with `/v1/`.
     * @param array<string,mixed> $body JSON body.
     * @return array<string,mixed>
     */
    public function put(string $path, array $body): array
    {
        return $this->send('PUT', $this->base . $path, $body, '');
    }

    /**
     * DELETE a path.
     *
     * @param string $path API path beginning with `/v1/`.
     * @return array<string,mixed>
     */
    public function delete(string $path, ?array $body = null): array
    {
        return $this->send('DELETE', $this->base . $path, $body, '');
    }

    /**
     * The headers one request carries.
     *
     * ⭐ Public and pure so a test can assert the `Idempotency-Key` is actually sent. A
     * retried provision that silently omitted it would bill the reseller for a second site,
     * and that is not visible in a diff — only in a header list.
     *
     * @param bool   $hasBody        Whether a JSON body is being sent.
     * @param string $idempotencyKey Idempotency key, or an empty string.
     * @return array<int,string>
     */

    /**
     * The `Idempotency-Key` a request actually carries.
     *
     * ⛔⛔ THE CALLER'S KEY NAMES THE OPERATION; THE BODY HASH SAYS WHICH ONE (D18635).
     * The module's keys are stable per service (`whmcs-site-42`), per client (`whmcs-org-7`)
     * and per plan — which is right for a retry and wrong for everything else, because the
     * platform fingerprints the BODY and answers a key reused with a different one:
     *
     *     {"result":"error","message":"Idempotency-Key reused with a different request body."}
     *
     * Measured inside WHMCS 9.0.7 on 2026-09-02: terminate a service, re-order it on a new
     * domain, and the create is refused — for the full 24-hour replay window, on the one
     * button that sells anything. The same trap fires when a client's company name is edited
     * (the org body changes) or a product's billing interval is switched.
     *
     * ⭐ Hashing the body REMOVES the class rather than patching three call sites, and it
     * keeps the property the keys exist for: a genuine retry sends the same bytes, so it
     * still replays; a different request is a different operation and is allowed to proceed.
     * Fixing the three call sites individually would have been an enumeration of the cases
     * somebody thought of (§2.24).
     *
     * @param string                   $logicalKey The caller's key, or an empty string.
     * @param array<string,mixed>|null $body       The JSON body, or null.
     * @return string
     */

    /**
     * Your SEO and AI product price list: what YOUR clients pay (docs/1480).
     *
     * Every SEO data and done-for-you SEO product you can resell, with our list price, your
     * cost after your reseller discount, your own price and your margin, all integers in
     * minor units of `currency`. `groups` holds your two on/off switches; a product in a
     * group that is off is refused by `orderExtra()`.
     *
     * @param string $currency ISO 4217 code, e.g. `GBP`. Empty for your account's currency.
     * @return array<string,mixed> `{currency, groups: [...], items: [...]}`
     */
    public function extraPrices(string $currency = ''): array
    {
        $currency = strtoupper(trim($currency));
        return $this->get('/v1/reseller/extra-prices', $currency === '' ? [] : ['currency' => $currency]);
    }

    /**
     * The body of `orderExtra()`: ALWAYS `billed_to: reseller` (docs/1480 RS-4).
     *
     * ⛔⛔ Never drop `billed_to`. The platform's default for this call is `client`: left
     * out, the product is CHARGED TO YOUR CLIENT'S SAVED CARD at your price for them, as if
     * they bought it themselves. A billing module bills the client itself, so it must
     * always send `reseller` (the product then bills to you at your cost on your wholesale
     * statement). integrations/tests/ClientBehaviourTest.php fails for any client that
     * drops it.
     *
     * @param string $extraCode      The product code, from `extraPrices()`.
     * @param string $orderReference Your own stable id for this order (an addon or invoice
     *                               line id, `[A-Za-z0-9._:-]`, at most 64). A repeat with the
     *                               same reference returns the first purchase.
     * @param string $siteId         The client's site the product is for, or empty.
     * @return array<string,string>
     */
    public static function extraOrderBody(string $extraCode, string $orderReference, string $siteId = ''): array
    {
        $extraCode      = trim($extraCode);
        $orderReference = trim($orderReference);
        if ($extraCode === '' || $orderReference === '') {
            throw new \RuntimeException(
                'A product code and your own order reference are both required to order an '
                . 'SEO product for a client.'
            );
        }
        $body = [
            'extra_code'      => $extraCode,
            'billed_to'       => 'reseller',
            'order_reference' => $orderReference,
        ];
        if (trim($siteId) !== '') {
            $body['site_id'] = trim($siteId);
        }
        return $body;
    }

    /**
     * Order an SEO or AI product for one of your clients, billed to YOU, never the client's
     * card (the body is `extraOrderBody()`, always `billed_to: reseller`). It runs and bills
     * on your wholesale statement at your cost until `stopExtra()`.
     *
     * @param string $orgId          The client organisation id.
     * @param string $extraCode      The product code, from `extraPrices()`.
     * @param string $orderReference Your own stable id for this order.
     * @param string $siteId         The client's site the product is for, or empty.
     * @return array<string,mixed> `{purchase_id, extra_code, status, amount_minor, currency, billed_to}`
     */
    public function orderExtra(string $orgId, string $extraCode, string $orderReference, string $siteId = ''): array
    {
        $body = self::extraOrderBody($extraCode, $orderReference, $siteId);
        return $this->post(
            '/v1/reseller/clients/' . rawurlencode($orgId) . '/extras',
            $body,
            'extra-' . $orgId . '-' . $body['order_reference']
        );
    }

    /**
     * Stop a product you ordered with `orderExtra()`; it leaves your next statement.
     *
     * @param string $orgId      The client organisation id.
     * @param string $purchaseId The `purchase_id` `orderExtra()` returned.
     * @return array<string,mixed>
     */
    public function stopExtra(string $orgId, string $purchaseId): array
    {
        return $this->delete('/v1/reseller/clients/' . rawurlencode($orgId) . '/extras/' . rawurlencode($purchaseId));
    }

    /**
     * P7-230: what one press of "move region" does, decided BEFORE any write.
     *
     * The product (package) names the region the site should run in; this compares it with
     * `GET /v1/sites/{id}/region-move` and answers one of:
     *   - `none`: no region on the product, or the site already runs there;
     *   - `refuse`: the platform blocks a move now, the city cannot take the site, or the move
     *     is PAID and the product does not allow paid moves (the message states the amount
     *     first, so a wholesale line is never added without the reseller having seen it);
     *   - `move`: start it; the message says whether it is free or what is added to the
     *     reseller's Zinn statement (the client is never charged by the platform).
     *
     * @param array<string,mixed> $state       `GET /v1/sites/{id}/region-move`.
     * @param string              $wanted      The product's region code ('' = any region).
     * @param bool                $paidAllowed The product allows paid moves.
     * @return array{action:string,region:string,message:string}
     */
    public static function regionMovePlan(array $state, string $wanted, bool $paidAllowed): array
    {
        $wanted = strtolower(trim($wanted));
        $current = strtolower(trim((string) ($state['current_region'] ?? '')));
        if ($wanted === '' || $wanted === $current) {
            return ['action' => 'none', 'region' => $wanted, 'message' => $wanted === ''
                ? 'This product names no region, so there is nothing to move.'
                : 'The site already runs in ' . $wanted . '.'];
        }
        $blocked = (string) ($state['blocked_reason'] ?? '');
        if ($blocked !== '') {
            $why = [
                'no_region_choice' => 'This kind of site runs where the platform places it and cannot choose a region.',
                'move_in_progress' => 'A move of this site is already running; wait for it to finish.',
                'not_offered' => 'Region moves are not offered on this account yet.',
            ];
            return ['action' => 'refuse', 'region' => $wanted, 'message' => $why[$blocked]
                ?? 'A move cannot start now (' . $blocked . ').'];
        }
        $targets = [];
        foreach ((array) ($state['regions'] ?? []) as $row) {
            $code = strtolower(trim((string) ($row['code'] ?? '')));
            if ($code !== '' && !empty($row['available'])) {
                $targets[] = $code;
            }
        }
        if (!in_array($wanted, $targets, true)) {
            return ['action' => 'refuse', 'region' => $wanted, 'message' => $wanted
                . ' cannot take this site now. It can move to: '
                . ($targets === [] ? 'no region at the moment' : implode(', ', $targets)) . '.'];
        }
        $fee = (array) ($state['fee'] ?? []);
        $route = 'Moving the site from ' . ($current !== '' ? $current : 'its current region') . ' to ' . $wanted;
        if (!empty($fee['free'])) {
            return ['action' => 'move', 'region' => $wanted, 'message' => $route
                . ' is free (the first move of this site in 12 months).'];
        }
        $amount = $fee['reseller_amount_minor'] ?? null;
        $currency = strtoupper((string) ($fee['reseller_currency'] ?? ''));
        $cost = is_int($amount) && $currency !== ''
            ? 'adds ' . self::minorAmount($amount, $currency) . ' to your Zinn statement'
            : 'adds the region move fee to your Zinn statement';
        if (!$paidAllowed) {
            return ['action' => 'refuse', 'region' => $wanted, 'message' => $route . ' ' . $cost
                . ' (your client is not charged). Nothing was moved: set the product option'
                . ' "Allow paid region moves" to yes, then try again.'];
        }
        return ['action' => 'move', 'region' => $wanted, 'message' => $route . ' ' . $cost
            . ' (your client is not charged).'];
    }

    /**
     * ⛔ Names the site, both cities and the hour: a double press (or a retried call) cannot
     * start or bill a second move; a deliberate move later is a new key.
     *
     * @param array<string,mixed> $state `GET /v1/sites/{id}/region-move`.
     */
    public static function regionMoveKey(string $panel, string $siteId, array $state, string $region): string
    {
        return $panel . '-region-move-' . $siteId . '-' . strtolower((string) ($state['current_region'] ?? ''))
            . '-' . strtolower(trim($region)) . '-' . gmdate('YmdH');
    }

    /**
     * P7-230: move a site to the product's region, or say plainly why not.
     *
     * @param string $panel       Idempotency-Key prefix naming the panel.
     * @param string $siteId      Zinn site id.
     * @param string $wanted      The product's region code.
     * @param bool   $paidAllowed The product allows paid moves.
     * @return array{action:string,region:string,message:string}
     */
    public function moveToRegion(string $panel, string $siteId, string $wanted, bool $paidAllowed): array
    {
        $path = '/v1/sites/' . rawurlencode($siteId) . '/region-move';
        $state = $this->get($path, []);
        $plan = self::regionMovePlan($state, $wanted, $paidAllowed);
        if ($plan['action'] === 'move') {
            $this->post($path, ['region' => $plan['region']], self::regionMoveKey($panel, $siteId, $state, $plan['region']));
        }
        return $plan;
    }

    /**
     * Integer minor units as "12.50 USD" (money is never a float).
     */
    public static function minorAmount(int $minor, string $currency): string
    {
        $zero = ['JPY', 'KRW', 'VND', 'CLP', 'ISK', 'HUF', 'TWD', 'UGX', 'XAF', 'XOF'];
        $currency = strtoupper($currency);
        if (in_array($currency, $zero, true)) {
            return $minor . ' ' . $currency;
        }
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);
        return $sign . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT) . ' ' . $currency;
    }

    /**
     * The bytes a JSON body is sent as.
     *
     * ⛔⛔ AN EMPTY PHP ARRAY IS A JSON **LIST**, AND THE PLATFORM REFUSES ONE (D18636).
     * `json_encode([])` is `[]`, not `{}`, so every call this module makes with no fields —
     * unsuspend, single sign-on, take backup, purge cache — sent a list where an object was
     * required and came back:
     *
     *     422 non_field_errors: Invalid data. Expected a dictionary, but got list.
     *
     * Measured through a real WHMCS on 2026-09-02: **Purge Cache had never worked**, from the
     * admin page or the client area, and neither had the other three. It is D17360's shape
     * exactly — a body the platform will not accept — and it survived because the suite
     * asserts the body as a PHP array, where `[]` and "an empty object" are the same value.
     * Only the wire tells them apart.
     *
     * ⭐ Fixed here rather than at the four call sites, and the difference matters: passing
     * `new stdClass()` at each one is an enumeration of the calls somebody remembered, and the
     * fifth would be wrong again (§2.24).
     *
     * @param array<string,mixed>|null $body The JSON body, or null for none.
     * @return string|null
     */
    public static function encodeBody(?array $body): ?string
    {
        if ($body === null) {
            return null;
        }
        // An empty array is the only ambiguous case: PHP cannot tell "no fields" from
        // "an empty list", and JSON must.
        return $body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR);
    }

    public static function idempotencyKeyFor(string $logicalKey, ?array $body): string
    {
        if ($logicalKey === '') {
            return '';
        }
        $encoded = $body === null ? '' : (string) json_encode($body);
        return $logicalKey . '-' . substr(sha1($encoded), 0, 10);
    }

    public function headers(bool $hasBody, string $idempotencyKey): array
    {
        $headers = [
            'Authorization: Bearer ' . $this->key,
            'Accept: application/json',
            'User-Agent: ClientSitePanel-HostBill/' . self::MODULE_VERSION,
        ];
        if ($hasBody) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($idempotencyKey !== '') {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        return $headers;
    }

    /**
     * Turn a status + raw body into decoded data, or throw with the API's own message.
     *
     * ⛔⛔ Public and pure for the same reason `headers()` is: this is the behaviour that
     * decides what a reseller's admin reads when something goes wrong, and it is the one
     * thing in this file worth a test. The platform's errors are written to be read by a
     * person — "It may already be suspended, still being set up, or held by our abuse team."
     * — and both panels render a module's message verbatim.
     *
     * @param int    $status HTTP status.
     * @param string $raw    Raw response body.
     * @return array<string,mixed>
     */
    public function interpret(int $status, string $raw): array
    {
        $decoded = json_decode($raw, true);
        if ($status >= 200 && $status < 300) {
            return is_array($decoded) ? $decoded : [];
        }
        $message = '';
        if (is_array($decoded) && isset($decoded['error']['message'])) {
            $message = (string) $decoded['error']['message'];
        }
        if ($message === '') {
            // ⛔⛔ A 5xx IS OUR FAULT AND THE OLD SENTENCE READ LIKE THE RESELLER'S (D18637).
            // "The hosting platform answered with status 500." names no cause and no next
            // step, so a reseller re-checks their key, their product and their plan — none of
            // which is wrong. Measured on 2026-09-02: three buttons answered 500 on a site
            // whose vendor account was missing, and the platform's own log carried a perfect
            // sentence saying exactly that, which the response body did not.
            $message = $status >= 500
                ? 'The hosting platform had a fault of its own (HTTP ' . $status . '), so '
                    . 'nothing here is wrong with your settings. It is safe to try again in a '
                    . 'few minutes; if it keeps happening, send Zinn support this service and '
                    . 'the time you pressed it.'
                : 'The hosting platform answered with status ' . $status . '.';
        }
        // ⛔⛔ THE `details` ARRAY IS THE HALF THAT SAYS WHAT TO DO, AND IT USED TO BE
        // DISCARDED. A validation failure's top-level message is deliberately generic —
        // "The request was well-formed but failed validation." — because the platform puts
        // the actionable half in `details`: which field, and why. Dropping it left a
        // reseller's admin staring at a sentence that names nothing, on the one screen
        // where they are trying to work out what to change (D17362).
        $message .= self::detailSuffix($decoded);
        // ⛔⛔ THE STATUS TRAVELS WITH THE MESSAGE, AND WITHOUT IT A TERMINATION DELETED
        // NOTHING (D18633). A caller that has to decide *"is this gone, or did I fail to
        // ask?"* cannot read a sentence — and reading every failure as "gone" is the
        // reassuring direction (§2.44). Measured live: a transient `502` on the pre-delete
        // lookup made WHMCS mark a service Terminated while the site kept running and the
        // reseller kept being invoiced for it.
        //
        // ⭐ Carried as the exception CODE rather than a new exception class: every existing
        // `catch (RuntimeException)` and every message assertion is unchanged, and a caller
        // that does not care never sees it. A transport failure keeps code 0 — deliberately
        // NOT a status, because "we never got an answer" is a different fact from any status.
        throw new RuntimeException($message, $status);
    }

    /**
     * The ` (field: reason)` tail appended to a refusal, or an empty string.
     *
     * ⛔ Deduplicated and capped. A bulk refusal can carry a `details` entry per row, and a
     * WHMCS module's returned string is rendered into an admin page — an unbounded paste of
     * fifty identical reasons is a message nobody reads, which is the same outcome as
     * having no message at all.
     *
     * ⭐ `code: "none"` entries carry a bare VALUE rather than a sentence — the platform
     * uses them to attach numbers to an error (`max_sites: 0`, `sites_in_use: 0` on
     * `PLAN_REQUIRED`) — so they are rendered as `field: value`, which is what they mean.
     *
     * @param mixed $decoded The decoded response body.
     * @return string
     */
    private static function detailSuffix($decoded): string
    {
        if (!is_array($decoded) || !isset($decoded['error']['details'])) {
            return '';
        }
        $details = $decoded['error']['details'];
        if (!is_array($details)) {
            return '';
        }
        $parts = [];
        foreach ($details as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $field = trim((string) ($entry['field'] ?? ''));
            $reason = trim((string) ($entry['message'] ?? ''));
            if ($field === '' && $reason === '') {
                continue;
            }
            $part = $field === '' ? $reason : $field . ': ' . $reason;
            if (!in_array($part, $parts, true)) {
                $parts[] = $part;
            }
            if (count($parts) === 5) {
                break;
            }
        }
        return $parts === [] ? '' : ' (' . implode('; ', $parts) . ')';
    }

    /**
     * Perform the call.
     *
     * @param string                   $method         HTTP method.
     * @param string                   $url            Absolute URL.
     * @param array<string,mixed>|null $body           JSON body, or null.
     * @param string                   $idempotencyKey Idempotency key, or an empty string.
     * @return array<string,mixed>
     */
    private function send(string $method, string $url, ?array $body, string $idempotencyKey): array
    {
        $idempotencyKey = self::idempotencyKeyFor($idempotencyKey, $body);
        self::requireCurl();
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $this->headers($body !== null, $idempotencyKey),
            CURLOPT_TIMEOUT => $idempotencyKey === '' ? self::TIMEOUT : self::PROVISION_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, self::encodeBody($body));
        }
        $raw = curl_exec($ch); // php-fn-guard-ok: requireCurl() above refuses unless canCall('curl_exec').
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $transportError = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch); // a no-op since PHP 8.0, deprecated in 8.5
        }

        if ($raw === false) {
            // ⛔ Distinguishable from a refusal on purpose. "We could not reach them" and
            // "they said no" need completely different actions from the reseller, and a
            // single "request failed" makes an outage look like a configuration error.
            // ⛔⛔ A KEYED WRITE THAT DID NOT ANSWER IS NOT A WRITE THAT DID NOT HAPPEN
            // (D18631). "Could not reach" reads as *nothing happened*, and the reseller's
            // natural response to that is to cancel an order whose hosting is already live.
            if ($idempotencyKey !== '') {
                throw new RuntimeException(
                    'The hosting platform did not answer in time (' . $transportError . '). '
                    . 'The operation may still have completed — wait a minute and press the '
                    . 'same button again. It carries an idempotency key, so a repeat returns '
                    . 'the same account rather than creating a second one.'
                );
            }
            throw new RuntimeException('Could not reach the hosting platform: ' . $transportError);
        }
        return $this->interpret($status, (string) $raw);
    }

    /**
     * Whether this server's PHP lets us call `$fn`: it exists AND it is not in the host's
     * `disable_functions`.
     *
     * ⛔⛔ On PHP 8 a disabled function is UNDEFINED, so calling it is a fatal error that `@`
     * does not stop (V1 ticket 13692, docs/72 D35246). A billing panel on a hardened host
     * would show the admin a blank page instead of a reason. PHP 7 keeps a disabled function
     * "existing", which is why the list is read as well.
     *
     * @param string $fn Function name.
     * @return bool
     */
    private static function canCall(string $fn): bool
    {
        if (!function_exists($fn)) {
            return false;
        }
        $off = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
        return !in_array(strtolower($fn), $off, true);
    }

    /**
     * Refuse, with the reason, when this server cannot make an HTTPS call at all. Nothing was
     * sent, so it is safe to fix the host and press the same button again.
     *
     * @return void
     */
    private static function requireCurl(): void
    {
        if (!self::canCall('curl_init') || !self::canCall('curl_exec')) {
            throw new RuntimeException(
                'This server\'s PHP cannot make HTTPS calls: the curl extension is missing or '
                . 'curl_init/curl_exec is listed in disable_functions, so the request was not sent. '
                . 'Ask your host to enable curl, then press the same button again.'
            );
        }
    }

    /**
     * P7-222: check that a webhook POST really came from Zinn Digital, and is fresh.
     *
     * Every delivery carries `X-Zinn-Signature: sha256=<hex HMAC-SHA256 over
     * "<X-Zinn-Timestamp>.<raw body>">`, `X-Zinn-Timestamp` (unix seconds), `X-Zinn-Delivery`
     * (`<subscription id>:<event id>`, the same on every retry) and `X-Zinn-Event`. The secret
     * is the one shown ONCE when the subscription was created. Pass the RAW body exactly as
     * received, never a re-encoded one. Same contract as `ZinnProvisioning::verifyWebhook`.
     *
     * @param string               $rawBody       The request body, byte for byte.
     * @param array<string,string> $headers       Request headers (any case).
     * @param string               $secret        The subscription's signing secret.
     * @param int                  $maxAgeSeconds Reject deliveries older (or further ahead) than this.
     * @param int|null             $now           Unix time to check against (tests only).
     */
    public static function verifyWebhook(
        string $rawBody,
        array $headers,
        string $secret,
        int $maxAgeSeconds = 300,
        ?int $now = null
    ): bool {
        if ($secret === '') {
            return false;
        }
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower((string) $name)] = is_array($value) ? (string) reset($value) : (string) $value;
        }
        $timestamp = $lower['x-zinn-timestamp'] ?? '';
        $signature = $lower['x-zinn-signature'] ?? '';
        if (!ctype_digit($timestamp)) {
            return false;
        }
        $now = $now ?? time();
        if (abs($now - (int) $timestamp) > $maxAgeSeconds) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        return hash_equals($expected, $signature);
    }

    /**
     * P7-222: the event inside one verified webhook body (D105310).
     *
     * Every POST is our envelope `{id, type, topic, org_id, subject, text, html, data}` and the
     * reseller event is its `data`: `{id, type, occurred_at, data: {service_id, status, ...}}`.
     * Read the service from `webhookEvent($body)['data']`, never from the envelope. A bare
     * event comes back as it is; the verify delivery (no inner `data`) keeps the envelope.
     *
     * @param array<string,mixed> $body The decoded body.
     * @return array<string,mixed>
     */
    public static function webhookEvent(array $body): array
    {
        $inner = $body['data'] ?? null;
        if (is_array($inner) && is_string($inner['type'] ?? null) && is_array($inner['data'] ?? null)) {
            return $inner;
        }
        return $body;
    }

    /**
     * P7-222: the panel status one event asks for, or null when it asks for no change.
     *
     * The payload's `status` decides; the event type is the fallback when it carries none.
     * A service in a locked status (a billing decision made in the panel: cancelled, fraud)
     * is never changed, and a service in the final status is never brought back.
     *
     * @param array<string,mixed>  $event         webhookEvent() of the body.
     * @param string               $currentStatus The panel service's status now.
     * @param array<string,string> $statusMap     Site status => panel status.
     * @param list<string>         $locked        Panel statuses a delivery never changes.
     * @param string               $final         The panel's terminal status.
     */
    public static function webhookPlan(
        array $event,
        string $currentStatus,
        array $statusMap,
        array $locked,
        string $final
    ): ?string {
        if (in_array($currentStatus, $locked, true)) {
            return null;
        }
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $site = is_string($data['status'] ?? null) ? $data['status'] : '';
        if (!isset($statusMap[$site])) {
            $byType = [
                'site.deployed' => 'active',
                'site.reactivated' => 'active',
                'site.provisioning_held' => 'pending',
                'site.suspended' => 'suspended',
                'site.restricted' => 'restricted',
                'site.quarantined' => 'quarantined',
                'site.deleted' => 'deleted',
            ];
            $site = $byType[is_string($event['type'] ?? null) ? $event['type'] : ''] ?? '';
        }
        if (!isset($statusMap[$site])) {
            return null;
        }
        $target = $statusMap[$site];
        if ($currentStatus === $final && $target !== $final) {
            return null;
        }
        return $target === $currentStatus ? null : $target;
    }

    /**
     * P7-222: whether an event is newer than the last one applied to the service.
     *
     * Deliveries can arrive out of order (a retry lands after a later event); an older one
     * must never undo a newer one. Compared to the microsecond, as the platform sends them.
     */
    public static function webhookIsNewer(string $occurredAt, ?string $lastApplied): bool
    {
        $new = self::webhookInstant($occurredAt);
        if ($new === null) {
            return false;
        }
        $old = self::webhookInstant((string) $lastApplied);
        return $old === null || $new > $old;
    }

    private static function webhookInstant(string $value): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * P7-222: handle one signed delivery end to end; the panel's own file only reads the
     * request and answers. The panel's database work sits behind $store, so the whole
     * decision (signature, verify ping, site lookup, ordering, plan, stamp) is tested here.
     *
     * @param string               $rawBody   The request body, byte for byte.
     * @param array<string,mixed>  $headers   Request headers (any case).
     * @param ZinnHostBillClientWebhookStore      $store     The panel's services.
     * @param array<string,string> $statusMap Site status => panel status.
     * @param list<string>         $locked    Panel statuses a delivery never changes.
     * @param string               $final     The panel's terminal status.
     * @return array{code:int, body:array<string,mixed>}
     */
    public static function receiveWebhook(
        string $rawBody,
        array $headers,
        ZinnHostBillClientWebhookStore $store,
        array $statusMap,
        array $locked,
        string $final,
        ?int $now = null
    ): array {
        $authentic = false;
        foreach ($store->secrets() as $secret) {
            if (self::verifyWebhook($rawBody, $headers, (string) $secret, 300, $now)) {
                $authentic = true;
                break;
            }
        }
        if (!$authentic) {
            return ['code' => 401, 'body' => ['error' => 'signature did not verify (or the delivery is older than 5 minutes)']];
        }
        $body = json_decode($rawBody, true);
        if (!is_array($body)) {
            return ['code' => 400, 'body' => ['error' => 'body is not JSON']];
        }
        $event = self::webhookEvent($body);
        $type = is_string($event['type'] ?? null) ? $event['type'] : '';
        if ($type === 'reseller.webhook_verify') {
            return ['code' => 200, 'body' => ['ok' => true, 'verified' => true]];
        }
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $siteId = is_string($data['service_id'] ?? null) ? $data['service_id'] : '';
        $occurred = is_string($event['occurred_at'] ?? null) ? $event['occurred_at'] : '';
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $siteId) !== 1) {
            return ['code' => 200, 'body' => ['ok' => true, 'applied' => false, 'why' => 'no service in this event']];
        }
        $service = $store->findService($siteId);
        if ($service === null) {
            return ['code' => 200, 'body' => ['ok' => true, 'applied' => false, 'why' => 'no panel service for this site']];
        }
        if (!self::webhookIsNewer($occurred, $store->lastApplied($service['id']))) {
            return ['code' => 200, 'body' => ['ok' => true, 'applied' => false, 'why' => 'already applied or older than the last event']];
        }
        $target = self::webhookPlan($event, $service['status'], $statusMap, $locked, $final);
        if ($target !== null) {
            $store->setStatus($service['id'], $target, $type);
        }
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower((string) $name)] = is_array($value) ? (string) reset($value) : (string) $value;
        }
        $store->remember($service['id'], $occurred, substr($lower['x-zinn-delivery'] ?? '', 0, 191));
        return ['code' => 200, 'body' => ['ok' => true, 'applied' => $target !== null, 'status' => $target]];
    }

    /**
     * P7-222 reconcile: correct one panel service from the platform's own read of it
     * (GET /v1/reseller/services/<site id>), for a delivery that never arrived. Stamps the
     * service with the read time so a delivery older than this read cannot undo it.
     *
     * @param array<string,mixed>            $view    The decoded service read.
     * @param array{id:string,status:string} $service The panel service.
     * @return string|null The status it was set to, or null when nothing changed.
     */
    public static function reconcileService(
        array $view,
        array $service,
        ZinnHostBillClientWebhookStore $store,
        array $statusMap,
        array $locked,
        string $final,
        string $readAt
    ): ?string {
        $status = is_string($view['status'] ?? null) ? $view['status'] : '';
        if ($status === '') {
            return null;
        }
        $event = ['type' => 'reseller.reconcile', 'data' => ['status' => $status]];
        $target = self::webhookPlan($event, $service['status'], $statusMap, $locked, $final);
        if ($target !== null) {
            $store->setStatus($service['id'], $target, 'reseller.reconcile');
        }
        $store->remember($service['id'], $readAt, 'reconcile');
        return $target;
    }

    /**
     * P7-222: site status => HostBill status, mirroring the WHMCS module's zinn_siteStatusMap().
     * HostBill account statuses: Cancelled and Fraud are a staff decision a delivery never overrides.
     *
     * @return array<string,string>
     */
    public static function statusMap(): array
    {
        return [
            'pending' => 'Pending',
            'provisioning' => 'Pending',
            'failed' => 'Pending',
            'active' => 'Active',
            'restricted' => 'Suspended',
            'suspended' => 'Suspended',
            'quarantined' => 'Suspended',
            'deleting' => 'Terminated',
            'deleted' => 'Terminated',
        ];
    }

    /** @return list<string> HostBill statuses a delivery or a reconcile never changes. */
    public static function lockedStatuses(): array
    {
        return ['Cancelled', 'Fraud'];
    }

    /** The HostBill terminal status: only another terminal event may land on it. */
    public static function finalStatus(): string
    {
        return 'Terminated';
    }

    /**
     * receiveWebhook() with HostBill's own maps: what the endpoint file calls.
     *
     * @param array<string,mixed> $headers
     * @return array{code:int, body:array<string,mixed>}
     */
    public static function receive(string $rawBody, array $headers, ZinnHostBillClientWebhookStore $store, ?int $now = null): array
    {
        return self::receiveWebhook(
            $rawBody,
            $headers,
            $store,
            self::statusMap(),
            self::lockedStatuses(),
            self::finalStatus(),
            $now
        );
    }

    /**
     * P7-222 reconcile cron: read every Zinn service from the platform
     * (GET /v1/reseller/services/<site id>, through $read) and correct the HostBill status of
     * any whose delivery never arrived. One unreadable service is counted and skipped, never
     * the end of the run, so every run reaches every service.
     *
     * @param iterable<array{id:string,status:string,site:string}> $services
     * @param callable(string):array<string,mixed>                 $read
     * @return array{checked:int, changed:int, failed:int}
     */
    public static function reconcileAll(iterable $services, callable $read, ZinnHostBillClientWebhookStore $store, string $readAt): array
    {
        $out = ['checked' => 0, 'changed' => 0, 'failed' => 0];
        foreach ($services as $service) {
            $out['checked']++;
            try {
                $view = $read($service['site']);
            } catch (\Throwable $e) {
                $out['failed']++;
                continue;
            }
            $set = self::reconcileService(
                $view,
                $service,
                $store,
                self::statusMap(),
                self::lockedStatuses(),
                self::finalStatus(),
                $readAt
            );
            if ($set !== null) {
                $out['changed']++;
            }
        }
        return $out;
    }
}

/**
 * P7-222: the panel's side of a webhook delivery (its database), so receiveWebhook() is
 * driven in memory by a test and by the real panel alike.
 */
interface ZinnHostBillClientWebhookStore
{
    /** @return list<string> Every signing secret configured for the Zinn module. */
    public function secrets(): array;

    /** @return array{id:string,status:string}|null The panel service holding this site id. */
    public function findService(string $siteId): ?array;

    public function lastApplied(string $serviceId): ?string;

    public function setStatus(string $serviceId, string $status, string $eventType): void;

    public function remember(string $serviceId, string $occurredAt, string $delivery): void;
}
