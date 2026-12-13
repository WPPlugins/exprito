=== Exprito – Domain & SSL Expiry Monitor ===
Tags: domain, ssl, tls, expiration
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.5
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Check domain registration and TLS certificate expiry from the WordPress dashboard.

== Description ==

Open Exprito in the WordPress admin menu and click Check now. Domain and certificate
results are retained in WordPress. The optional admin toolbar items calculate remaining days, hours or minutes
using the saved expiry dates. Each item can be displayed independently. The
compact toolbar links show the full status when hovered or focused.

Auto-check is off until an administrator chooses and saves an interval. You can
choose an interval next to Check now. The interval is saved automatically, and
the next check time appears in the page header. WordPress Cron may run later than the scheduled time if
there is no site traffic or no server cron runner.

Optional email and HTTPS webhook alerts use successful automatic checks. Set
days before expiry separately for Domain and SSL. Channels share those thresholds.
Expired dates trigger a separate alert. Email uses the WordPress mail setup and
can notify the site's admin, selected WordPress users, and additional addresses.
A test email verifies acceptance by WordPress; delivery still depends on the mail
service. Use the test buttons after saving notification destinations.

RDAP support depends on the domain extension and the records the provider publishes.
A registrar expiration is shown when present. Otherwise the date is identified as
the registry expiration. For a subdomain, Exprito identifies the registered domain before querying RDAP.
The bundled ICANN portion of the Public Suffix List (https://publicsuffix.org/list/)
is converted to ASCII and distributed under MPL-2.0.
Certificate checks use the HTTPS hostname configured in
WordPress and the certificate served to your WordPress host. A direct connection
requires a public IP and respects WordPress HTTP blocking and proxy settings.

== External services ==

* IANA RDAP bootstrap: On a manual or enabled scheduled check, Exprito uses the public RDAP service
  directory at https://data.iana.org/rdap/dns.json to find the relevant registry.
  IANA receives the usual request metadata from the WordPress server. The directory
  is cached for a day. See https://www.iana.org/assignments/rdap-dns and
  https://www.icann.org/privacy.
* Domain registry RDAP: The relevant public RDAP operator receives the domain
  registration name and the usual HTTP metadata, such as the WordPress server IP.
  The operator depends on the domain extension. Exprito requests public registration
  data and stores only the fields used on the settings screen.
* HTTPS certificate: Exprito connects from the WordPress server to the site's own
  public HTTPS hostname to read the public certificate. It does not upload monitoring
  results to an external service.

* Webhook: If explicitly enabled or tested by an administrator, Exprito posts
  a JSON event to the saved public HTTPS URL. Expiration events include the
  monitored hostname, check type, expiration date, days remaining, threshold
  and an event ID. Tests include a test event and ID. Use your destination
  provider's terms and privacy policy. The event ID stays the same on retries.

== Source and building ==

The plugin ships with readable PHP, CSS and JavaScript and runs as installed.
The bundled Public Suffix List snapshot is in `data/source/public_suffix_list.dat` under MPL-2.0.
To regenerate the ICANN table from the plugin root, run this command with PHP CLI
and the intl extension enabled:

`php data/source/build-icann-suffixes.php > data/icann-suffixes.php`

== Installation ==

Install the ZIP through Plugins > Add New Plugin > Upload Plugin and activate Exprito.

== Changelog ==

= 1.0.5 =
* Show the installed version and prevent the schedule button from flashing during page loads.

= 1.0.4 =
* Respect WordPress HTTP access and proxy policies for certificate checks.
* Avoid DNS validation when saving a disabled webhook, and confirm notification settings before showing a success message.
* Place the network disclosure beside the check controls.

= 1.0.3 =
* Run fallback certificate checks through the WordPress HTTP API.

= 1.0.2 =
* Bundle the Public Suffix List source snapshot and document how to regenerate the ICANN table.
= 1.0.1 =
* Place automatic checks beside Check now and save interval changes immediately.
* Show registration and certificate start dates directly in their cards.

= 1.0.0 =
* Stable release of domain and TLS expiry monitoring, scheduled checks and optional notifications.

= 0.1.7 =
* Align dashboard and toolbar icons independently of font metrics.

= 0.1.6 =
* Refine the dashboard, separate the check schedule, and expand notification channel settings on demand.

= 0.1.5 =
* Add optional email and HTTPS webhook notifications with individual retries and delivery status.
* Move the toolbar switches to their Domain and SSL cards.

= 0.1.4 =
* Add compact icon-based Domain and SSL toolbar links with full status tooltips.

= 0.1.3 =
* Add optional site-level scheduled checks and show the next scheduled time.
* Coordinate manual and scheduled refreshes using the same check and storage logic.

= 0.1.2 =
* Display hours and minutes near expiration.
* Control Domain and SSL toolbar visibility separately and show the check time once.
* Identify the registered domain before querying RDAP.

= 0.1.1 =
* Handle registry responses that reject subdomain queries and show the matched registration.
* Improve certificate checks on hosting environments with limited PHP DNS or TLS support.

= 0.1.0 =
* Added manual registration and certificate checks and the optional admin toolbar.
