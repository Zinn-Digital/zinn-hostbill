<?php
/**
 * Zinn Digital provisioning module for HostBill.
 *
 * The second billing-panel module, built after WHMCS at the owner's instruction (2026-08-22:
 * *"do 1 but then do hostibill and the generic webhook also for sure, we need to make this as
 * open and adatpable as possible"*).
 *
 * ⛔⛔ IT SHARES THE WHMCS MODULE'S ENTIRE CONTRACT — the same endpoints, the same
 * idempotency keys, the same "a hold you did not place cannot be released" refusal. That is
 * the point of building the API first: the second module is a different panel's calling
 * convention wrapped around calls that already existed, not a second integration with its own
 * ideas. If this file ever needs an endpoint the WHMCS one does not, something has gone
 * wrong in the API rather than in HostBill.
 *
 * Installation: copy to `includes/modules/Hosting/zinn/class.zinn.php` in the HostBill root.
 *
 * @package Zinn\HostBill
 * @license GPL-2.0-or-later
 * @author  Neil Lock — CEO, Zinn Digital® Ltd
 * @link    https://zinndigital.com
 */

declare(strict_types=1);

require_once __DIR__ . '/ZinnHostBillClient.php';

/**
 * HostBill hosting module for the Zinn Digital platform.
 *
 * HostBill loads a module class named for its directory and calls these methods; the base
 * class is provided by HostBill itself at runtime, which is why this file declares no parent
 * and why it cannot be unit-tested outside a HostBill install. Its LOGIC lives in
 * `ZinnHostBillClient` below, which is plain PHP and is exercised by
 * `integrations/tests/HostBillClientTest.php`.
 */
class zinn extends HostingModule
{
    /**
     * Module name in the HostBill UI.
     *
     * @var string
     */
    // ⚖️ docs/203 §8: the ® on every occurrence of the mark in customer-facing copy. A
    // reseller's HostBill module list is customer-facing, and `/kb/billing-panel-modules`
    // quotes this exact string as the entry to activate.
    protected $modname = "Zinn Digital\u{00AE}";

    /**
     * Module version.
     *
     * @var string
     */
    protected $version = '1.1.0';

    /**
     * Connection details HostBill collects on the server entry.
     *
     * ⛔ `password` type for the key, so HostBill stores it encrypted and masks it in the UI.
     * A hosting-destroying credential does not go in a plain-text field.
     *
     * @var array<string,array<string,mixed>>
     */
    protected $serverFields = [
        'hostname' => true, 'username' => false, 'password' => true, 'field1' => false, 'field2' => false,
        'ip' => false, 'maxaccounts' => false, 'status_url' => false, 'ssl' => false, 'nameservers' => false,
    ];

    /**
     * What each shown server field holds.
     *
     * @var array<string,string>
     */
    protected $serverFieldsDescription = [
        'hostname' => 'API address (https://api.clientsitepanel.com)',
        'password' => 'Zinn API key (Settings, API keys in your Zinn dashboard)',
    ];

    /**
     * Per-account values HostBill stores and hands back on every later call.
     *
     * ⛔ `username` holds the Zinn site id and `zinn_org` the Zinn client org the account was
     * created under. Each HostBill account is its own Zinn client org, so two accounts of one
     * HostBill client on different packages never share (or overwrite) one plan.
     *
     * @var array<string,array<string,mixed>>
     */
    protected $details = [
        'username' => ['name' => 'Zinn site id', 'value' => false, 'type' => 'input', 'default' => false],
        'zinn_org' => ['name' => 'Zinn client org', 'value' => false, 'type' => 'input', 'default' => false],
        'domain' => ['name' => 'domain', 'value' => false, 'type' => 'input', 'default' => false],
        'zinn_purchase' => ['name' => 'Zinn SEO purchase id', 'value' => false, 'type' => 'input', 'default' => false],
    ];

    /**
     * Connection values from connect().
     *
     * @var array{host:string,key:string}
     */
    private $zinnConnection = ['host' => '', 'key' => ''];

    /**
     * Per-product options.
     *
     * @var array<string,array<string,mixed>>
     */
    protected $options = [
        'product_line' => [
            'name' => 'Product line',
            'value' => 'mainstream',
            'type' => 'input',
        ],
        // ⛔⛔ MANDATORY AT THE PLATFORM. `POST /v1/sites` answers
        // `422 stack_type: "Required when blueprint_id is omitted."` without it, so this
        // module could not provision a single account until 2026-08-31 (D17360). Kept in
        // step with the engine's `OFFERED_STACK_TYPES` by a test that reads THIS file —
        // `engine/engine/hosting/tests/test_integration_stacks.py`, not by memory.
        'stack_type' => [
            'name' => 'Stack',
            'value' => 'wordpress',
            'type' => 'select',
            'options' => [
                'dotnet', 'headless_cms', 'nextcloud', 'node', 'one_click', 'owncloud',
                'php', 'php_app', 'python', 'ruby', 'static', 'woocommerce', 'wordpress',
            ],
        ],
        'application' => [
            'name' => 'Application',
            'value' => '',
            'type' => 'input',
        ],
        'php_version' => [
            'name' => 'PHP version',
            'value' => '',
            'type' => 'input',
        ],
        // ⛔⛔ REQUIRED. An order without it is refused rather than provisioned — see
        // `clientPlan()` for what a site with no plan costs (D17700).
        // ⚖️ P7-211 ([A206] [A241] [A267]): the reseller's own PACKAGE, i.e. what the client
        // may use. Hosting is in the reseller's flat fee, so the old billing interval option
        // priced nothing and is gone. The key stays `plan_code` so products keep their package.
        'plan_code' => [
            'name' => 'Package',
            'value' => '',
            'type' => 'input',
        ],
        // RS-4-03 (docs/1480 §8): a product with this set sells ONE Zinn SEO or AI product
        // (its code from your Zinn dashboard, Reseller > Pricing > SEO and AI products) instead
        // of hosting. Empty = a hosting product, exactly as before.
        'extra_code' => [
            'name' => 'SEO or AI product',
            'value' => '',
            'type' => 'input',
        ],
        // P7-231 (Q078, Q084, [A261], [A262]): the CDN and DNS network a Footprint-Free site
        // goes on (a network code; your Zinn dashboard lists them by real name). Empty is
        // "chosen for you", never "none". Sent only on footprint_free: a 422 elsewhere.
        'cdn_vendor' => [
            'name' => 'CDN network (Footprint-Free)',
            'value' => '',
            'type' => 'input',
        ],
        'dns_vendor' => [
            'name' => 'DNS network (Footprint-Free)',
            'value' => '',
            'type' => 'input',
        ],
        // Not on Footprint-Free, which always has its CDN: off or premium; empty = the default.
        'cdn_tier' => [
            'name' => 'CDN tier',
            'value' => '',
            'type' => 'input',
        ],
        // P7-230: not on Footprint-Free (no region choice there): a region code such as eu-de;
        // empty = any region. GET /v1/catalog/app/regions lists the regions with room today.
        'region' => [
            'name' => 'Region (not Footprint-Free)',
            'value' => '',
            'type' => 'input',
        ],
        // P7-230: Change package moves a running site to the product's Region. A paid move (the
        // second in 12 months) is added to YOUR statement at wholesale, so it starts only with
        // this on; otherwise Change package states the amount and moves nothing.
        'region_move_paid' => [
            'name' => 'Allow paid region moves (yes or no)',
            'value' => 'no',
            'type' => 'input',
        ],
    ];

    /**
     * The body `POST /v1/sites` is sent for one order.
     *
     * ⭐ Extracted so the request body is TESTABLE — the same reason as its WHMCS twin. An
     * inline body inside a `try`/`catch` that turns every failure into `addError` cannot be
     * asserted, which is how a missing required field survived a green suite.
     *
     * ⛔ Optional fields are OMITTED rather than sent empty: `php_version: ""` is a 422
     * naming the versions the line offers, and an `application` on a stack that does not ask
     * for one is a 422 too. An empty box on the product form means "use the default", and
     * sending it would mean "refuse the order".
     *
     * @param string $orgId  The client organisation id.
     * @param string $domain The hostname being provisioned.
     * @return array<string,mixed>
     */
    private function sitePayload(string $orgId, string $domain, string $subscriptionId = ''): array
    {
        $payload = [
            'org_id' => $orgId,
            'product_line' => trim((string) ($this->options['product_line']['value'] ?? '')) ?: 'mainstream',
            'primary_domain' => $domain,
            'name' => $domain,
            'stack_type' => trim((string) ($this->options['stack_type']['value'] ?? '')) ?: 'wordpress',
        ];
        // ⛔⛔ THE FIELD WHOSE ABSENCE COST THE WHOLE INVOICE (D17700). Without it the
        // platform falls back to the client organisation's governing subscription — and a
        // client this module has just created has none, because `governing_subscription`
        // resolves within one org and does not walk up to the reseller. The site then lands
        // with no plan at all: no line on the reseller's wholesale statement, no entitlements
        // for the client, and nothing an upgrade could change. Nothing reports it; the site
        // serves perfectly. `clientPlan()` is what makes this value exist.
        if ($subscriptionId !== '') {
            $payload['subscription_id'] = $subscriptionId;
        }
        $application = trim((string) ($this->options['application']['value'] ?? ''));
        if ($application !== '') {
            $payload['application'] = $application;
        }
        $phpVersion = trim((string) ($this->options['php_version']['value'] ?? ''));
        if ($phpVersion !== '') {
            $payload['php_version'] = $phpVersion;
        }
        // P7-231: a network choice only on Footprint-Free (a 422 on every other line), and
        // never a tier there: that line always has its CDN (Q084).
        $networkLine = $payload['product_line'] === 'footprint_free';
        // P7-230: a region only off Footprint-Free, which has no region choice (Q056); empty is
        // "any region". A region with no room today is refused at order, naming those that can.
        foreach ($networkLine ? ['cdn_vendor', 'dns_vendor'] : ['cdn_tier', 'region'] as $optional) {
            $value = trim((string) ($this->options[$optional]['value'] ?? ''));
            if ($value !== '') {
                $payload[$optional] = $optional !== 'cdn_vendor' && $optional !== 'dns_vendor' ? strtolower($value) : $value;
            }
        }
        return $payload;
    }

    /**
     * Provision hosting for a new account.
     *
     * @return bool
     */
    /**
     * Put the client organisation on the plan this product sells, and return its subscription.
     *
     * ⛔⛔ THE STEP WHOSE ABSENCE MEANT ZINN INVOICED THE RESELLER NOTHING (D17700, measured
     * on production 2026-09-01 with a control). A client organisation this module has just
     * created holds no subscription, and `POST /v1/sites` has no plan field — so every
     * account ordered through this module landed with no plan: no wholesale line, no
     * entitlements, no quota on the box, and nothing for an upgrade to move. All of it silent.
     *
     * ⚖️ Owner ruling 2026-09-01 on a client's SECOND service, enforced by the engine: the
     * same plan is a no-op (its own site allowance covers the extra site), a different plan
     * is refused rather than superseding — superseding would bill for one plan while the
     * client ran two services.
     *
     * ⛔ A missing plan code is refused here rather than defaulted. There is no safe default:
     * any guess provisions hosting on a plan the reseller did not choose and may not have
     * priced, and the wrong guess is invisible until a statement arrives.
     *
     * @param ZinnHostBillClient $client The API client.
     * @param string             $orgId  The client organisation id.
     * @return string The subscription id to record the account against.
     */
    private function clientPlan($client, string $orgId): string
    {
        $planCode = trim((string) ($this->options['plan_code']['value'] ?? ''));
        if ($planCode === '') {
            throw new RuntimeException(
                'This product has no Zinn package, so the order was not provisioned. Set '
                . '"Package" on the product to one of the packages from '
                . 'GET /v1/reseller/prices. A client with no package can create nothing: they '
                . 'would see "your provider has not set up a plan for you yet".'
            );
        }
        // ⚖️ P7-211 [A241]: no interval; hosting is in the reseller's flat fee.
        $plan = $client->post(
            '/v1/reseller/clients/' . rawurlencode($orgId) . '/plan',
            ['plan_code' => $planCode],
            'hostbill-plan-' . $orgId . '-' . $planCode
        );
        $subscriptionId = trim((string) ($plan['subscription_id'] ?? ''));
        if ($subscriptionId === '') {
            throw new RuntimeException(
                'The hosting platform did not return a subscription for plan "' . $planCode
                . '", so nothing was provisioned.'
            );
        }
        return $subscriptionId;
    }

    /**
     * HostBill calls this before any other method, with the server entry's values.
     *
     * @param array<string,mixed> $connect Server details from Settings, Apps.
     * @return void
     */
    public function connect($connect)
    {
        $this->zinnConnection = [
            'host' => trim((string) ($connect['host'] ?? $connect['hostname'] ?? '')),
            'key' => (string) ($connect['password'] ?? ''),
        ];
    }

    public function Create()
    {
        try {
            $client = $this->zinnClient();
            $accountId = (string) ($this->account_details['id'] ?? '');

            // ⛔ The SEO branch FIRST: an SEO account may carry the hosting site's id (so a
            // per-site product attaches to it), which the hosting path reads as "provisioned".
            if ($this->zinnExtraCode() !== '') {
                return $this->zinnOrderExtra($client, $accountId);
            }

            // ⛔ Already provisioned — never a second site. But ASK Zinn, never trust the
            // stored id alone: Terminate clears it outside Create, and HostBill only
            // documents that a $details change made in Create is stored (docs/1480). A dead
            // id kept by the panel would make a re-activated account report "provisioned"
            // with nothing behind it. 404 or a scheduled deletion = gone, provision again.
            $stored = $this->zinnSiteId();
            if ($stored !== '' && $this->zinnSiteIsLive($client, $stored, true)) {
                return true;
            }

            $orgId = $this->zinnClientOrg($client);
            $domain = strtolower(trim((string) ($this->details['domain']['value'] ?? $this->account_details['domain'] ?? '')));
            if ($domain === '') {
                $this->addError('This account has no domain, so there is nothing to provision.');
                return false;
            }

            // ⛔⛔ BEFORE the site, and a hard refusal when the product names no plan.
            // `POST /v1/sites` records whatever subscription exists at the moment it runs, so
            // a plan granted afterwards does not attach retrospectively — it would need a
            // second call nobody makes. Refusing is deliberately louder than provisioning:
            // an unbilled site works perfectly and is reported by nothing at either end.
            $subscriptionId = $this->clientPlan($client, $orgId);

            // ⛔ The idempotency key replays the SAME answer for 24 h, so a re-activation
            // soon after a termination would get the terminated site back. A site handed back
            // that is scheduled for deletion is that replay: ask again under a key that names
            // it, which stays retry-safe (the same chain of keys every time). Bounded.
            $payload = $this->sitePayload($orgId, $domain, $subscriptionId);
            $site = $client->post('/v1/sites', $payload, 'hostbill-site-' . $accountId);
            for ($i = 0; $i < 5 && !empty($site['id'])
                && !$this->zinnSiteIsLive($client, (string) $site['id'], false); $i++) {
                $site = $client->post(
                    '/v1/sites',
                    $payload,
                    'hostbill-site-' . $accountId . '-after-' . (string) $site['id']
                );
            }

            if (empty($site['id'])) {
                $this->addError('The hosting platform did not return a site.');
                return false;
            }
            $this->details['username']['value'] = (string) $site['id'];
            return true;
        } catch (Throwable $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    /**
     * Put the account on a non-payment hold.
     *
     * @return bool
     */
    public function Suspend()
    {
        if ($this->zinnExtraCode() !== '') {
            return true; // An SEO product never suspends the client's hosting.
        }
        return $this->zinnCall(
            '/v1/reseller/services/' . rawurlencode($this->zinnRequireSiteId()) . '/suspend',
            ['reason' => 'HostBill account #' . (string) ($this->account_details['id'] ?? '')]
        );
    }

    /**
     * Release a hold this reseller placed.
     *
     * ⛔ A refusal here is CORRECT and is shown, never swallowed: it means our abuse team
     * suspended the site, and no billing panel may release that.
     *
     * @return bool
     */
    public function Unsuspend()
    {
        if ($this->zinnExtraCode() !== '') {
            return true;
        }
        return $this->zinnCall(
            '/v1/reseller/services/' . rawurlencode($this->zinnRequireSiteId()) . '/unsuspend',
            []
        );
    }

    /**
     * Schedule the site's deletion.
     *
     * @return bool
     */
    public function Terminate()
    {
        if ($this->zinnExtraCode() !== '') {
            return $this->zinnStopExtra(); // Stops the SEO product, never deletes the site.
        }
        try {
            $site = $this->zinnRequireSiteId();
            $client = $this->zinnClient();
            try {
                $row = $client->get('/v1/reseller/services/' . rawurlencode($site), []);
            } catch (Throwable $e) {
                // ⛔⛔ ONLY A 404 MEANS GONE (D18633, measured in WHMCS on the same client
                // code). Catching everything here was right about a 404 and wrong about every
                // other answer: a transient 502 made the panel report a successful
                // termination while the site kept running and the wholesale line kept being
                // invoiced. "I could not ask" is not "there is nothing there", and a
                // cancellation is the one operation where guessing wrong costs money for ever.
                if ((int) $e->getCode() !== 404) {
                    $this->addError($e->getMessage());
                    return false;
                }
                // Gone already, or never ours — nothing left to terminate. Reporting failure
                // would leave a cancelled account stuck in the panel's queue for ever.
                $this->details['username']['value'] = '';
                return true;
            }
            $domain = trim((string) ($row['primary_domain'] ?? ''));
            if ($domain === '') {
                $this->addError(
                    'The hosting platform did not report this account\'s domain, so the '
                    . 'deletion could not be confirmed. Nothing has been changed.'
                );
                return false;
            }
            $client->delete('/v1/sites/' . rawurlencode($site), ['confirm_domain' => $domain]);
            // ⛔ The id goes with the site (D18632): the panel keeps the account row, so
            // re-activating a returning client presses Create on it — and a dead id left in
            // place makes create's own "already provisioned" guard fire and provision nothing.
            $this->details['username']['value'] = '';
            return true;
        } catch (Throwable $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    /**
     * Upgrade or downgrade: HostBill's "Change package" on an existing account.
     *
     * ⛔ Compared against the PLATFORM's current plan, read back first (the same rule as the
     * WHMCS module): HostBill hands the NEW product's options only, and a diff against
     * remembered state would re-apply a value support had changed by hand. The package moves
     * BEFORE the PHP version, so a refused downgrade never leaves a runtime the old plan lacks.
     * The reseller is not charged here: HostBill bills its client, we bill the reseller's
     * wholesale statement.
     *
     * @return bool
     */
    public function ChangePackage()
    {
        if ($this->zinnExtraCode() !== '') {
            return true;
        }
        try {
            $site = $this->zinnRequireSiteId();
            $client = $this->zinnClient();
            $planCode = trim((string) ($this->options['plan_code']['value'] ?? ''));
            if ($planCode !== '') {
                $current = $client->get('/v1/reseller/services/' . rawurlencode($site) . '/package', []);
                if (trim((string) ($current['current_plan_code'] ?? '')) !== $planCode) {
                    $client->post('/v1/reseller/services/' . rawurlencode($site) . '/package', ['plan_code' => $planCode], 'hostbill-package-' . $site . '-' . $planCode);
                }
            }
            $phpVersion = trim((string) ($this->options['php_version']['value'] ?? ''));
            if ($phpVersion !== '') {
                $phpPath = '/v1/sites/' . rawurlencode($site) . '/php-version';
                $live = $client->get($phpPath, []);
                if (trim((string) ($live['php_version'] ?? '')) !== $phpVersion) {
                    $client->put($phpPath, ['php_version' => $phpVersion]);
                }
            }
            // P7-230: the product's Region, LAST, so a refused move never undoes the plan or the
            // PHP version above. Already there or no region: nothing. A paid move the product
            // does not allow is refused with the amount, before any write.
            $region = trim((string) ($this->options['region']['value'] ?? ''));
            if ($region !== '') {
                $paid = strtolower(trim((string) ($this->options['region_move_paid']['value'] ?? ''))) === 'yes';
                $move = $client->moveToRegion('hostbill', $site, $region, $paid);
                if ($move['action'] === 'refuse') {
                    $this->addError($move['message']);
                    return false;
                }
                if ($move['action'] === 'move') {
                    $this->addInfo($move['message'] . ' The move has started; the site keeps serving visitors until it finishes.');
                }
            }
            return true;
        } catch (Throwable $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    /**
     * Set the WordPress administrator's password: HostBill's "Change password".
     *
     * ⛔ The administrator is resolved from the platform, never assumed to be user 1. A stack
     * with no application account (php, static) is refused by name: Zinn hosting is signed
     * into by single sign-on, there is no service password to change.
     *
     * @param string $newpassword The new password HostBill collected.
     * @return bool
     */
    public function ChangePassword($newpassword)
    {
        if ($this->zinnExtraCode() !== '') {
            return true; // An SEO account has no login; never the hosting site's password.
        }
        try {
            $password = (string) $newpassword;
            if ($password === '') {
                $this->addError('No new password was supplied, so nothing was changed.');
                return false;
            }
            $base = '/v1/sites/' . rawurlencode($this->zinnRequireSiteId());
            $client = $this->zinnClient();
            $users = $client->get($base . '/wordpress/users', []);
            foreach (($users['data'] ?? []) as $user) {
                $roles = $user['roles'] ?? [];
                if (is_array($roles) && in_array('administrator', $roles, true)) {
                    $client->put(
                        $base . '/wordpress/users/' . rawurlencode((string) $user['id']) . '/password',
                        ['password' => $password]
                    );
                    return true;
                }
            }
            $this->addError(
                'This account has no WordPress administrator, so there is no password to change. '
                . 'Zinn hosting is signed into with the hosting panel login instead.'
            );
            return false;
        } catch (Throwable $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    /**
     * Usage and status for HostBill's account synchronisation.
     *
     * Disk and bandwidth come back in MB (HostBill's unit), from the same service read the WHMCS
     * usage update uses. `suspended` follows the platform, so an account Zinn restricted shows
     * as suspended in HostBill too. An unreadable service returns [] with the reason as an error:
     * an empty sync never reads as "zero usage".
     *
     * @return array<string,int|bool>
     */
    public function getSynchInfo()
    {
        try {
            $row = $this->zinnClient()->get(
                '/v1/reseller/services/' . rawurlencode($this->zinnRequireSiteId()),
                []
            );
            return self::synchInfoFrom($row);
        } catch (Throwable $e) {
            $this->addError($e->getMessage());
            return [];
        }
    }

    /**
     * Pure mapping of one `GET /v1/reseller/services/{id}` row to HostBill's sync keys.
     *
     * @param array<string,mixed> $row Service row.
     * @return array<string,int|bool>
     */
    public static function synchInfoFrom(array $row): array
    {
        $out = [];
        foreach (['disk_used_bytes' => 'disk_usage', 'bandwidth_used_bytes' => 'bw_usage'] as $from => $to) {
            if (isset($row[$from]) && is_numeric($row[$from])) {
                $out[$to] = (int) round(((int) $row[$from]) / 1048576);
            }
        }
        $status = (string) ($row['status'] ?? '');
        if ($status !== '') {
            $out['suspended'] = in_array($status, ['suspended', 'restricted', 'quarantined'], true);
        }
        return $out;
    }

    /**
     * The billing client's own details for a sign-on (just-in-time sign-in, PLAN-P7B r108).
     *
     * The platform creates the client's account from this email the first time they open
     * their panel, when nobody is in the client account yet; it sends no email.
     *
     * @return array<string,string>
     */
    private function zinnSsoClientBody(): array
    {
        $data = is_array($this->client_data) ? $this->client_data : [];
        $email = trim((string) ($data['email'] ?? ''));
        if ($email === '') {
            return [];
        }
        $name = trim(((string) ($data['firstname'] ?? '')) . ' ' . ((string) ($data['lastname'] ?? '')));
        return ['client_email' => $email, 'client_name' => $name];
    }

    /**
     * Hand the client a one-time sign-in link into their panel.
     *
     * @return string|false
     */
    public function singleSignOn()
    {
        try {
            $response = $this->zinnClient()->post(
                '/v1/reseller/services/' . rawurlencode($this->zinnRequireSiteId()) . '/sso',
                $this->zinnSsoClientBody()
            );
            return empty($response['url']) ? false : (string) $response['url'];
        } catch (Throwable $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    /**
     * Test the connection with real calls (P7-212): will an order work (`can_sell`, with
     * the reason), and does the key hold every permission this module uses (its own
     * permissions from `GET /v1/api-keys/current` against `api-permissions.json`).
     *
     * @return bool
     */
    public function testConnection()
    {
        try {
            $program = $this->zinnClient()->get('/v1/reseller/program');
            $key = $this->zinnClient()->get('/v1/api-keys/current');
            $problem = self::connectionProblem($program, $key, self::neededPermissions());
            // P7-225: say when a newer module release is out, on success as well as failure.
            $notice = ZinnHostBillClient::updateNotice(
                ZinnHostBillClient::MODULE_VERSION,
                $this->zinnClient()->latestVersion()
            );
            if ($notice !== '' && method_exists($this, 'addInfo')) {
                $this->addInfo($notice);
            }
            if ($problem !== '') {
                $this->addError($problem);
                return false;
            }
            return true;
        } catch (Throwable $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    /**
     * The permissions this module uses, read from `api-permissions.json` (P7-206).
     *
     * @param string $file Path to the list; defaults to the copy beside this file.
     * @return list<string>|null Null when the list is missing or unreadable.
     */
    public static function neededPermissions(string $file = ''): ?array
    {
        $file = $file !== '' ? $file : __DIR__ . '/api-permissions.json';
        if (!is_file($file)) {
            return null;
        }
        $listing = json_decode((string) file_get_contents($file), true);
        if (!is_array($listing) || !isset($listing['calls']) || !is_array($listing['calls'])) {
            return null;
        }
        $needed = [];
        foreach ($listing['calls'] as $call) {
            foreach ((array) ($call['needs'] ?? []) as $permission) {
                $needed[(string) $permission] = true;
            }
        }
        $names = array_keys($needed);
        sort($names);
        return $names;
    }

    /**
     * What is wrong with the connection, in words the reseller can act on; '' when nothing.
     *
     * @param array<string,mixed> $program `GET /v1/reseller/program`.
     * @param array<string,mixed> $key     `GET /v1/api-keys/current`.
     * @param list<string>|null   $needed  The module's permission list, or null if missing.
     * @return string
     */
    public static function connectionProblem(array $program, array $key, ?array $needed): string
    {
        $problems = [];
        if (empty($program['can_sell'])) {
            $status = (string) ($program['status'] ?? '');
            $reason = (string) ($program['pending_reason'] ?? '');
            $why = [
                'email_unverified' => 'Confirm your e-mail address in your Zinn dashboard.',
                'org_inactive' => 'Your Zinn account is not active.',
                'not_top_level' => 'This key belongs to an account that sits under another reseller;'
                    . ' use a key from your own top-level account.',
            ];
            $text = 'Your reseller programme is "' . $status . '", so it cannot sell yet.';
            if (isset($why[$reason])) {
                $text .= ' ' . $why[$reason];
            } elseif ($status === 'suspended') {
                $text .= ' Contact Zinn support.';
            }
            $problems[] = $text;
        }
        // P7-212: an active programme with no reseller plan has `can_sell` true, and its first
        // order is refused "This organization has no hosting plan". Absent (older API): not judged.
        if (($program['has_hosting_plan'] ?? null) === false) {
            $problems[] = 'You have no reseller plan yet, so your first order will be refused'
                . ' ("This organization has no hosting plan"). Choose a reseller plan in your Zinn'
                . ' dashboard, then test again.';
        }
        if ($needed === null) {
            $problems[] = 'The module\'s permission list (api-permissions.json) is missing from its folder,'
                . ' so the key\'s permissions could not be checked. Re-upload the module.';
        } else {
            $have = array_map('strval', (array) ($key['scopes'] ?? []));
            $missing = array_values(array_diff($needed, $have));
            if ($missing !== []) {
                $problems[] = 'This API key is missing ' . count($missing) . ' permission'
                    . (count($missing) === 1 ? '' : 's') . ' the module uses: ' . implode(', ', $missing)
                    . '. Create a key that has them in your Zinn dashboard (Settings, API keys).';
            }
        }
        return $problems === [] ? '' : 'Connected, but orders will fail. ' . implode(' ', $problems);
    }

    /**
     * One POST, with the module's error handling.
     *
     * @param string              $path API path.
     * @param array<string,mixed> $body JSON body.
     * @return bool
     */
    /**
     * The SEO or AI product this account sells, or '' for a hosting account.
     *
     * @return string
     */
    private function zinnExtraCode(): string
    {
        return trim((string) ($this->options['extra_code']['value'] ?? ''));
    }

    /**
     * Order the account's SEO or AI product for the client, billed to YOU (the reseller).
     *
     * ⛔ `ZinnHostBillClient::extraOrderBody()` always sends `billed_to: reseller`: you charge
     * your client in HostBill at your price; the line lands on your Zinn statement at your
     * cost. The order reference is the HostBill account id, so a retried activation returns
     * the first purchase rather than a second one; Zinn decides that, not this module, so an
     * account terminated and later re-activated (Create again, same account id) gets a NEW
     * purchase in place of the stopped one. HostBill documents that a $details change made in
     * Create is stored, so the new purchase id replaces the old one on the account. For a per-site product, put the hosting
     * account's _Zinn client org_ and _Zinn site id_ on this account before activating it.
     *
     * @param ZinnHostBillClient $client    The API client.
     * @param string             $accountId The HostBill account id.
     * @return bool
     */
    private function zinnOrderExtra(ZinnHostBillClient $client, string $accountId): bool
    {
        $orgId = $this->zinnClientOrg($client);
        $purchase = $client->orderExtra(
            $orgId,
            $this->zinnExtraCode(),
            'hostbill-extra-' . $accountId,
            $this->zinnSiteId()
        );
        $purchaseId = (string) ($purchase['purchase_id'] ?? '');
        if ($purchaseId === '') {
            $this->addError('Zinn accepted the order but returned no purchase id. Check the client in your Zinn dashboard before retrying.');
            return false;
        }
        $this->details['zinn_purchase']['value'] = $purchaseId;
        return true;
    }

    /**
     * Stop the account's SEO or AI product. Nothing recorded = nothing ordered = success.
     *
     * @return bool
     */
    private function zinnStopExtra(): bool
    {
        $purchaseId = trim((string) ($this->details['zinn_purchase']['value'] ?? ''));
        $orgId = trim((string) ($this->details['zinn_org']['value'] ?? ''));
        if (!self::isSiteId($purchaseId) || !self::isSiteId($orgId)) {
            return true;
        }
        try {
            $this->zinnClient()->stopExtra($orgId, $purchaseId);
            return true;
        } catch (Throwable $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    private function zinnCall(string $path, array $body): bool
    {
        try {
            $this->zinnClient()->post($path, $body);
            return true;
        } catch (Throwable $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    /**
     * The API client for this server entry.
     *
     * @return ZinnHostBillClient
     */
    protected function zinnClient(): ZinnHostBillClient
    {
        return new ZinnHostBillClient(
            $this->zinnConnection['host'],
            $this->zinnConnection['key']
        );
    }

    /**
     * Whether Zinn still runs this site: not scheduled for deletion and (when asked) present.
     *
     * ⛔ Only a 404 means gone (D18633); any other failure is thrown, never read as "gone",
     * because "gone" leads to provisioning a second site. `$missingIsGone` is false for a
     * site Zinn has only just returned, so a read that lags the write never doubles it.
     *
     * @param ZinnHostBillClient $client        Platform client.
     * @param string             $siteId        Zinn site id.
     * @param bool               $missingIsGone Whether a 404 counts as gone.
     * @return bool
     */
    private function zinnSiteIsLive(ZinnHostBillClient $client, string $siteId, bool $missingIsGone): bool
    {
        try {
            $row = $client->get('/v1/reseller/services/' . rawurlencode($siteId), []);
        } catch (Throwable $e) {
            if ((int) $e->getCode() === 404 && $missingIsGone) {
                return false;
            }
            throw $e;
        }
        return trim((string) ($row['pending_deletion_at'] ?? '')) === '';
    }

    /**
     * The Zinn site id recorded against this account.
     *
     * ⛔⛔ A SHAPE TEST, NOT `!== ''`, AND THE REASON WAS MEASURED IN WHMCS RATHER THAN HERE
     * (D18630, 2026-09-02). WHMCS generates its own username into the service row *before*
     * dispatching create, so an emptiness test reads "already provisioned" on the very first
     * order, returns success without calling the platform, and the panel marks the account
     * active with no hosting behind it. HostBill generates account credentials the same way
     * and this module reads the same `details['username']`, so the identical hole is here —
     * fixed together because `ClientBehaviourTest` runs the same cases against both files and
     * a fix applied to one of them is a fix that diverges at the next edit.
     *
     * ⚠️ Stated as the WHMCS measurement plus a shared mechanism, NOT as a HostBill
     * measurement: this lane holds a WHMCS licence and no HostBill install, so the HostBill
     * half is reasoned, not observed. The fix is correct either way — a UUID test admits
     * exactly the values the platform issues — but the evidence is one panel, not two.
     *
     * @return string
     */
    private function zinnSiteId(): string
    {
        $value = trim((string) ($this->details['username']['value'] ?? ''));
        return self::isSiteId($value) ? $value : '';
    }

    /**
     * Whether a value is a Zinn site id rather than something the panel put there.
     *
     * @param string $value Candidate value.
     * @return bool
     */
    public static function isSiteId(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $value
        );
    }

    /**
     * The site id, or an exception naming what to do about it.
     *
     * @return string
     */
    private function zinnRequireSiteId(): string
    {
        $site = $this->zinnSiteId();
        if ($site === '') {
            throw new RuntimeException(
                'This account has no Zinn site recorded against it. Create the account first.'
            );
        }
        return $site;
    }

    /**
     * Resolve — or create — the client organisation.
     *
     * ⛔ Keyed on the HostBill CLIENT id, so a client's second order lands in the account
     * they already have rather than in a second one.
     *
     * @param ZinnHostBillClient $client The API client.
     * @return string
     */
    private function zinnClientOrg(ZinnHostBillClient $client): string
    {
        $existing = trim((string) ($this->details['zinn_org']['value'] ?? ''));
        if (self::isSiteId($existing)) {
            return $existing;
        }
        $accountId = (string) ($this->account_details['id'] ?? '');
        $data = is_array($this->client_data) ? $this->client_data : [];
        $name = trim((string) ($data['companyname'] ?? ''));
        if ($name === '') {
            $name = trim(($data['firstname'] ?? '') . ' ' . ($data['lastname'] ?? ''));
        }
        if ($name === '') {
            $name = (string) ($data['email'] ?? 'Client');
        }
        $org = $client->post('/v1/orgs', [
            'type' => 'customer',
            'name' => $name,
        ], 'hostbill-org-' . $accountId);
        if (empty($org['id'])) {
            throw new RuntimeException('The hosting platform did not return a client account.');
        }
        $this->details['zinn_org']['value'] = (string) $org['id'];
        return (string) $org['id'];
    }
}
