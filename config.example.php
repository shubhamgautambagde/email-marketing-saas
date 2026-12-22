<?php
// Copy to config.php (outside public/) and fill in. Never commit real secrets.
return [
    'app_name' => 'MailDesk',                 // your brand
    'base_url' => 'https://example.com',      // public URL of public/ (for unsubscribe links)
    'db_driver' => 'mysql',                   // production: mysql | demo: sqlite
    'db_host' => 'localhost',
    'db_name' => 'your_db_name',
    'db_user' => 'your_db_user',
    'db_pass' => 'your_db_password',
    'sqlite_path' => __DIR__ . '/storage/demo.sqlite',
    // Email sending: set true ONLY after your server SMTP / mail transport and
    // verified sending domain (SPF/DKIM/DMARC) are configured. While false,
    // campaigns queue and are marked blocked — nothing is sent or faked.
    'mail_enabled' => false,
    // Long random secret your provider must send as X-Webhook-Secret header.
    'webhook_secret' => '',
    'currency' => 'INR',
];
