# Brevo setup (form emails with photo attachments)

How it works: the website forms post to `send.php` on Hostinger. `send.php` checks the form and sends it to
admin@toiletcall.ca through the Brevo API, with the customer's photo attached. The API key stays on the server.

## 1. In Brevo
1. Create a free account at brevo.com.
2. **Senders, domains & dedicated IPs → Domains**: add `toiletcall.ca` and authenticate it. Brevo shows DNS records
   (a Brevo code record, DKIM and DMARC). Add them at Hostinger: hPanel → Domains → DNS / Nameservers → DNS records.
   Without this, emails may land in spam or be rejected.
3. **Senders**: add `admin@toiletcall.ca` as a sender (Brevo emails a confirmation link to that mailbox, so create the mailbox first).
4. **SMTP & API → API keys**: create a key and copy it (it is shown once).

## 2. On Hostinger
1. File Manager → `public_html`. Upload `send.php` (it is in the site zip).
2. Copy `send-config.sample.php` to a new file named `send-config.php` (same folder) and edit it:
   - `brevo_api_key`: paste the key
   - `sender_email`, `to_email`: admin@toiletcall.ca (sender must be verified in Brevo)
   - `allowed_hosts`: leave `toiletcall.ca` and `www.toiletcall.ca`
3. Do not upload `send-config.php` anywhere else, and never commit it to GitHub (it is in `.gitignore`).
   `.htaccess` blocks direct web access to it.

## 3. Test
Open https://toiletcall.ca/contact, submit a booking with a small photo, and check admin@toiletcall.ca.
If the form says "Sorry, that did not send", check: key pasted correctly, sender verified in Brevo,
Hostinger PHP version 8.0 or newer (hPanel → Advanced → PHP Configuration), and `curl` enabled (it normally is).
Errors are written to the PHP error log (hPanel → Advanced → Error logs).

## Limits and rules
- Photos are shrunk in the browser (max 1600 px) and `send.php` rejects files over 3 MB (Brevo's attachment limit is about 4 MB).
- Each visitor can send 5 submissions per 10 minutes; hidden spam-trap field; only same-site requests are accepted.
- The customer gets a short confirmation email if they gave an email address (`send_customer_copy` in `send-config.php`).
- Free-plan daily sending limits apply (check Brevo's current limit).
