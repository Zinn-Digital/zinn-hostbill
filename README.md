# HostBill module — Zinn Digital® hosting

A hosting module so a HostBill shop can sell Zinn® hosting.

It does exactly what the [WHMCS module](../whmcs/) does, through exactly the same endpoints:
create, suspend, unsuspend, terminate, single sign-on and a real connection test.

## Install

1. Copy both files into `includes/modules/Hosting/zinn/` in your HostBill root, so they land
   at `includes/modules/Hosting/zinn/class.zinn.php` and
   `includes/modules/Hosting/zinn/ZinnHostBillClient.php`.
2. In HostBill, go to **Settings → Modules → Hosting**, activate **Zinn Digital**, and add a
   connection:
   - **API address**: `https://api.clientsitepanel.com`
   - **API key**: your Zinn® API key (stored encrypted — it is a `password` field)
3. On the product, set:
   - **Product line** — what you are selling, e.g. `mainstream`. `GET /v1/reseller/lines`
     lists yours.
   - **Stack** — what gets built. Defaults to `wordpress`. ⛔ **Required by the platform**:
     an order that names no stack is refused, which is what this module did on every order
     until 2026-08-31 (D17360).
   - **Package** — REQUIRED: your package, what the client may use (`GET /v1/reseller/prices`
     lists yours). An order without one is refused with the fix; a client with no package can
     create nothing and is told "your provider has not set up a plan for you yet". Hosting is
     inside your flat reseller fee, so a package adds no wholesale hosting line and there is
     no billing interval to set (P7-211). Changing a package touches no card.
   - **Application** (optional) — only for the `one_click` and `headless_cms` stacks.
   - **PHP version** (optional) — e.g. `8.3`; empty takes the line's default.
   - **CDN network** / **DNS network** / **CDN tier** (optional, P7-231) — Footprint-Free only: the CDN and DNS network the site goes on (empty is chosen for you, never none: that line always has a CDN; `GET /v1/sites/provider-options` lists them by real name); on other lines an optional CDN tier (`off` or `premium`). P7-230: on other lines an optional region code (`region`, e.g. `eu-de`; empty is any region; `GET /v1/catalog/app/regions` lists the regions with room today). Footprint-Free has no region choice.
4. Press **Test connection**. It makes real calls and reports what the platform said: whether
   your reseller programme can sell (and why not), and every permission your key lacks.
   ⭐ **It tells you when you hold no reseller plan yet** (P7-212, `has_hosting_plan` on
   `GET /v1/reseller/program`), the case whose first order is refused with _"This organization
   has no hosting plan"_. It provisions nothing, so it checks your programme, plan and key, not
   the order itself.

## The API key

Exactly **eight** permissions, the module's own list in [`api-permissions.json`](api-permissions.json)
(every call it makes and what each needs; the WHMCS module needs ten because it also has the
cache and backup buttons):

| Permission           | Why                                                                        |
| -------------------- | -------------------------------------------------------------------------- |
| `org.create`         | **Create a client account on the first order.**                            |
| `sites.create`       | Provision a site; start a region move.                                     |
| `sites.view`         | Terminate, Change package (PHP, region) and Change password read the site. |
| `sites.delete`       | Terminate.                                                                 |
| `sites.panel_access` | Change password (the site's WordPress administrator).                      |
| `hosting.php.manage` | Change package moves the PHP version.                                      |
| `reseller.view`      | Test connection, the package read and the usage sync.                      |
| `reseller.provision` | Suspend, release, sign a client in, set and change their plan.             |

⛔ `org.create` is one of them and this page said "six" without it until 2026-08-31, then
"eleven" (copying WHMCS's list, with a permission that does not exist) until P7-206: without
`org.create`, the first order answers `403` (D17361); Test connection names any missing
permission (P7-212). ⛔ Do not grant
`reseller.manage` to an integration; `reseller.provision` is the key that exists so you do not
have to.

## What HostBill calls (module 1.1.0, P5-166)

HostBill calls a hosting module's `connect($connect)` first (the server entry: **Hostname** = API
address, **Password** = API key), then `Create`, `Suspend`, `Unsuspend`, `Terminate`,
`ChangePackage`, `ChangePassword($newpassword)`, `getSynchInfo` and `testConnection`. Module 1.0.0
named them `createAccount`, `suspendAccount` and so on, which HostBill never calls: upgrade to 1.1.0.

- **Change package** compares the product's Package and PHP version with what the site has now
  and moves only what differs (package first).
- **Region move** (P7-230): Change package also moves a running site to the product's **Region**,
  last, only when it differs. The first move of a site in 12 months is free; a later one adds the
  wholesale move fee to your Zinn statement (your client is not charged), and starts only when the
  product option **Allow paid region moves** is `yes`, otherwise Change package states the amount
  and moves nothing. A full city, a move already running or a Footprint-Free site is refused in
  plain words before any write. Your webhook receives `site.region_moved` (`region`,
  `previous_region`) once visitors are served from the new city.
- **Change password** sets the site's WordPress administrator password; a site with no WordPress
  administrator is refused by name (sign in with the hosting panel login instead).
- **Usage sync** (`getSynchInfo`, HostBill's account synchronisation) returns disk and bandwidth in
  MB and `suspended` from `GET /v1/reseller/services/{id}`.
- **Renewal** needs no call: Zinn® hosting is continuous, there is no remote term to extend.
- Each HostBill account is its own Zinn client account (stored on the account as _Zinn® client
  org_), so two accounts of one HostBill client can sit on different packages.

## Selling Zinn SEO and AI products (RS-4-03)

Make a HostBill product on the Zinn module and fill **SEO or AI product** with the product's code
(your Zinn dashboard, Reseller > Pricing > SEO and AI products, shows each code with your cost and
your list price). That product then sells the SEO or AI product instead of hosting:

- **Create** orders it for the client, **billed to you** at your cost (`POST
/v1/reseller/clients/{org}/extras`, `billed_to: reseller`); you charge your client in HostBill
  at your own price. The purchase id is stored on the account as _Zinn SEO purchase id_, and the
  HostBill account id is the order reference, so a retried activation never buys twice.
- **Terminate** stops it (`DELETE /v1/reseller/clients/{org}/extras/{purchase}`); it leaves your
  next statement. **Suspend**, **Unsuspend** and **Change package** never touch any hosting.
- A per-site product (SEO Autopilot) needs the site: put the hosting account's _Zinn client org_
  and _Zinn site id_ on the SEO account before you activate it. Without them the platform refuses
  the order by name and nothing is billed.

## Webhooks + reconcile (P7-222)

Zinn tells HostBill the moment a site changes (suspended, unsuspended, deleted, package changed),
so a hold placed on our side, or a suspend that finishes after the module call returned, reaches
HostBill without waiting for a poll. A cron job corrects anything a delivery missed.

1. Copy `zinn-webhook-config.sample.php` to `zinn-webhook-config.php` in `includes/modules/Hosting/zinn/` and fill in
   your database, the module's API address and key.
2. Subscribe your endpoint once with your reseller key:
   `POST https://api.clientsitepanel.com/v1/reseller/webhook-subscriptions` with
   `{"endpoint": "https://<your HostBill host>/includes/modules/Hosting/zinn/webhook.php"}`. The answer shows the signing secret
   ONCE: paste it into `secrets` (keep two there while you rotate). The platform sends a
   `reseller.webhook_verify` ping first; `webhook.php` answers it.
3. Every delivery is HMAC-SHA256 signed (`X-Zinn-Timestamp`, `X-Zinn-Signature`). A bad or
   older-than-5-minutes signature is refused with `401` and changes nothing; an event older than
   the last one applied to a service changes nothing.
4. Add the reconcile cron (it reads each Zinn service with
   `GET /v1/reseller/services/<site id>` and prints one line of counts):

   ```
   */15 * * * * php /path/to/hostbill/includes/modules/Hosting/zinn/reconcile.php
   ```

## Licence

GPL-2.0-or-later. Author: Neil Lock — CEO, Zinn Digital® Ltd — <https://zinndigital.com>
