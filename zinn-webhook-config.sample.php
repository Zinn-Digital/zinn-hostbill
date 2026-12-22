<?php
/**
 * P7-222: copy to zinn-webhook-config.php (keep it out of the web root's listing and of
 * version control) and fill in. Read by webhook.php and reconcile.php.
 */

return [
    // The signing secret(s) shown ONCE when you subscribed the webhook; two while you rotate.
    'secrets' => ['whsec_paste_yours_here'],
    // Your HostBill database (the one in its own configuration file).
    'db_dsn' => 'mysql:host=localhost;dbname=hostbill;charset=utf8mb4',
    'db_user' => '',
    'db_password' => '',
    // For reconcile.php: the same API address and key as the module.
    'api_address' => 'https://api.clientsitepanel.com',
    'api_key' => '',
    // How HostBill keeps a Zinn service. Change only if your schema differs.
    'find_sql' => "SELECT id, status, username FROM hb_accounts WHERE username = :site",
    'all_sql' => "SELECT id, status, username FROM hb_accounts WHERE username REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-'",
    'update_sql' => "UPDATE hb_accounts SET status = :status WHERE id = :id",
    // HostBill status name => the value stored in the status column.
    'status_values' => ['Pending' => 'Pending', 'Active' => 'Active', 'Suspended' => 'Suspended', 'Terminated' => 'Terminated', 'Cancelled' => 'Cancelled', 'Fraud' => 'Fraud'],
];
