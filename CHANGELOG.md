# Changelog

Every release is tagged `v<version>` on this repository and published at the same version in
the Zinn catalogue (`GET https://api.zinndigital.com/v1/plugins/zinn-hostbill`). The code reports its
own version in `MODULE_VERSION`, stamped from that tag at build time, and the connection test says when a newer release is available.

Newest first. Dates are UTC.

## 2026-12-25

- Open my control panel now signs your client straight in the first time, even before you have invited them: the module sends the billing client's email and the platform creates their account (owner of that client account only) on that first sign-on, with no email sent. Later sign-ons reuse it. An address that already belongs to another account is refused: invite that person from the dashboard instead.

## 2026-12-24

- Change package moves a running site to the product's Region (last, after plan and PHP). A paid move (after the free one in 12 months, added to your Zinn statement at wholesale) starts only with **Allow paid region moves** = `yes`; otherwise it states the amount and moves nothing.
- Region product option (not on Footprint-Free, which has no region choice): a region code such as `eu-de`; empty is any region.
- CDN network and DNS network options for Footprint-Free (empty is chosen for you) and an optional CDN tier on other lines.

## 2026-12-22

- The connection test says when a newer module release is available.
- Each release tags this repository `v<version>` with `MODULE_VERSION` stamped to match, and ships this changelog.
- Signed webhook endpoint (`webhook.php`) and `reconcile.php`, with a PDO store on the PHP 7.4 floor.

## 2026-12-19

- Sell Zinn SEO and AI products from a HostBill product; a re-activated account orders it again.
- A re-activated hosting account never gets its deleted site back.

## 2026-12-18

- The connection test names a missing reseller plan.
- The User-Agent carries the module release.

## 2026-12-17

- Change package, change password and usage sync.
