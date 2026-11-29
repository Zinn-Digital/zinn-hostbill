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
   - **API address**: `https://api.zinndigital.com`
   - **API key**: your Zinn® API key (stored encrypted — it is a `password` field)
3. On the product, set:
   - **Product line** — what you are selling, e.g. `mainstream`. `GET /v1/reseller/lines`
     lists yours.
   - **Stack** — what gets built. Defaults to `wordpress`. ⛔ **Required by the platform**:
     an order that names no stack is refused, which is what this module did on every order
     until 2026-08-31 (D17360).
   - **Application** (optional) — only for the `one_click` and `headless_cms` stacks.
   - **PHP version** (optional) — e.g. `8.3`; empty takes the line's default.
4. Press **Test connection**. It makes real calls and reports what the platform said: whether
   your reseller programme can sell (and why not), and every permission your key lacks.
   ⭐ **It cannot tell you whether an order will succeed** — it reads your programme and
   provisions nothing. In particular it passes happily when your reseller plan has no site
   allowance, and the first order is then refused with _"This organization has no hosting
   plan"_.

## The API key

Exactly **six** permissions, the module's own list in [`api-permissions.json`](api-permissions.json)
(every call it makes and what each needs; the WHMCS module needs ten because it also has the
cache, backup, password and PHP buttons, and HostBill's module does not):

| Permission           | Why                                                    |
| -------------------- | ------------------------------------------------------ |
| `org.create`         | **Create a client account on the first order.**        |
| `sites.create`       | Provision a site.                                      |
| `sites.view`         | Checked by the terminate call, with `sites.delete`.    |
| `sites.delete`       | Terminate.                                             |
| `reseller.view`      | Test connection and read a service's usage.            |
| `reseller.provision` | Suspend, release, sign a client in and set their plan. |

⛔ `org.create` is one of them and this page said "six" without it until 2026-08-31, then
"eleven" (copying WHMCS's list, with a permission that does not exist) until P7-206: without
`org.create`, the first order answers `403` (D17361); Test connection names any missing
permission (P7-212). ⛔ Do not grant
`reseller.manage` to an integration; `reseller.provision` is the key that exists so you do not
have to.

## Licence

GPL-2.0-or-later. Author: Neil Lock — CEO, Zinn Digital® Ltd — <https://zinndigital.com>
