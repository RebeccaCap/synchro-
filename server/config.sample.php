<?php
// Copy of the server configuration, for reference only.
//
// Generate the real file with `npm run setup-admin`, which writes
// server/config.php (git-ignored). Upload it to:
//
//   public_html/synchro-private/config.php
//
// The .htaccess shipped in that folder blocks web access to it.

return [
    // Created by `npm run setup-admin`. Never store the plain password here.
    'admin_password_hash' => 'pbkdf2$sha256$210000$<salt hex>$<hash hex>',

    // Random 64-character hex string used to sign login cookies and hash
    // access codes. Changing it logs everyone out and invalidates all codes.
    'secret' => '<64 hex characters>',

    // Largest single file the admin may upload, in MB. PHP's own
    // upload_max_filesize / post_max_size limits also apply.
    'max_upload_mb' => 512,

    // Confirmation emails after registration, sent through a mailbox on the
    // domain (hPanel > Emails). Leave these out to switch the emails off.
    // 465 uses TLS straight away; any other port (e.g. 587) uses STARTTLS.
    'smtp_host' => 'smtp.hostinger.com',
    'smtp_port' => 465,
    'smtp_user' => 'events@example.com',
    'smtp_password' => '<mailbox password>',
    'mail_from' => 'events@example.com',
    'mail_from_name' => 'SynCHRO',
];
