=== GetSendr ===
Contributors: getsendr
Tags: email, smtp, wp mail, transactional email, deliverability
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send all WordPress email through the GetSendr email API, so it reaches the inbox instead of spam. No SMTP settings needed.

== Description ==

WordPress normally sends email straight from your web server, so password resets, contact form messages and WooCommerce order emails often land in spam or never arrive.

GetSendr sends them through its email API instead, from your own verified domain with SPF, DKIM and DMARC set up.

* Works with every plugin that uses wp_mail(): contact forms, WooCommerce, membership plugins and WordPress itself.
* Uses HTTPS, so it works on hosts that block SMTP ports.
* Sends attachments, CC, BCC and Reply-To.
* Optionally sends everything from one verified address, while replies still go to the original sender.
* See every email, delivery, bounce and open in your GetSendr dashboard.
* Keep your API key out of the database by setting it in wp-config.php.

The free GetSendr plan sends up to 150 emails a day.

= External service =

This plugin sends your site's outgoing emails (recipients, subject, content and attachments) to the GetSendr API at https://api.getsendr.dev, which delivers them. It sends nothing until you add an API key.
GetSendr is run by Maverson Group Pty Ltd. [Terms of service](https://getsendr.dev/terms) · [Privacy policy](https://getsendr.dev/privacy)

== Installation ==

1. Sign up at https://getsendr.dev, add your domain under Domains and add the DNS records it shows.
2. Create an API key under API keys. A sending-only key is enough.
3. Install and activate this plugin, then open Settings > GetSendr.
4. Paste the API key, enter a From email at your verified domain and save.
5. Send yourself a test email from the same page.

To keep the key out of the database, add this to wp-config.php instead of pasting it:

`define('GETSENDR_API_KEY', 'sk_live_...');`

== Frequently Asked Questions ==

= Do I need WP Mail SMTP or another SMTP plugin? =

No. Deactivate other mail plugins so they don't compete for wp_mail().

= What happens before I add an API key? =

Nothing changes: WordPress keeps sending email the way it did before.

= What if a send fails? =

wp_mail() returns false and WordPress's wp_mail_failed action runs, so logging plugins record it. The settings page shows the last error.

= Can I change the email before it's sent? =

Use the getsendr_email filter. It receives the API request body and wp_mail()'s arguments.

== Changelog ==

= 1.0.0 =
* First release.
