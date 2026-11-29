<?php
/**
 * Mail settings for PCA visit notifications.
 *
 * THIS IS THE FILE YOU EDIT TO MAKE EMAILS SEND.
 *
 * PCA_SMTP_PASSWORD must be a Gmail APP PASSWORD, not your normal Google
 * password. To create one:
 *   1. Turn on 2-Step Verification on the Google account
 *      (https://myaccount.google.com/security)
 *   2. Go to https://myaccount.google.com/apppasswords
 *   3. Create a password named "PCA notifications" (16 characters, no spaces)
 *   4. Paste it below
 *
 * Use an app password only from an account that has 2-Step Verification on.
 *
 * If these environment variables are set they win over the values here, which
 * lets a deployment keep the real password out of the files entirely:
 *   PCA_SMTP_USERNAME, PCA_SMTP_PASSWORD, PCA_MAIL_FROM_ADDRESS
 */

/** The Gmail address that sends the notices and authenticates with Google. */
define('PCA_SMTP_USERNAME', 'keeann73@gmail.com');

/**
 * The 16-character Gmail app password. Leave empty to disable sending
 * entirely: notifications are then skipped and logged instead of failing.
 *
 * Gmail shows the app password in groups of four for readability. PHPMailer
 * needs it as one unbroken string, so the spaces below must stay removed.
 */
define('PCA_SMTP_PASSWORD', 'ntwsdgmnqvyvkeou');

/**
 * The address the notice appears to come from. Gmail rejects a From address
 * that is neither this account nor one of its aliases, so keep it equal to
 * PCA_SMTP_USERNAME unless you have set up an alias.
 */
define('PCA_MAIL_FROM_ADDRESS', PCA_SMTP_USERNAME);

/** Display name shown in the recipient's inbox. */
define('PCA_MAIL_FROM_NAME', 'Philippine Coconut Authority - Region VI');