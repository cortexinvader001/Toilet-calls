<?php
/**
 * Copy this file to send-config.php on the server (Hostinger File Manager, same folder as send.php)
 * and fill it in. Never commit send-config.php to GitHub.
 */
return [
    'brevo_api_key' => '',                       // Brevo > SMTP & API > API keys
    'sender_email'  => 'admin@toiletcall.ca',    // must be a verified sender/domain in Brevo
    'sender_name'   => 'ToiletCall.ca',
    'to_email'      => 'admin@toiletcall.ca',    // where bookings arrive
    'to_name'       => 'ToiletCall',
    'phone'         => '(431) 340-5777',         // shown in the customer confirmation email
    'allowed_hosts' => ['toiletcall.ca', 'www.toiletcall.ca'],
    'send_customer_copy' => true,                // confirmation email to the customer
    'rate_limit'    => 5,                        // max submissions per visitor per 10 minutes
    'max_photo_bytes' => 3000000,                // 3 MB (the browser shrinks photos first)
    'debug' => false,                            // set true ONLY while testing: shows Brevo's error on the form. Set back to false after.
];
