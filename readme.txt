=== RowanWeb Agent Catalog ===
Contributors: ryabininvitaliy
Tags: catalog, mcp, datasets, ai, contact
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Expose approved public catalogue fields through MCP, with interactive cards and email requests for samples.

== Description ==

RowanWeb Agent Catalog lets a site owner explicitly approve which public catalogue records and fields an AI client may read.

* Multiple catalogues backed by public WordPress post types (including standard pages, posts, and custom post types, with multilingual query compatibility).
* Selected post IDs or all published records of an approved post type.
* Plain text titles, summaries (excerpt, scalar meta, or ACF table row), and up to twelve attributes per card.
* Scalar meta fields, selected ACF table rows, full ACF tables, ACF repeater rows/tables by label, and ACF Flexible Content blocks.
* Built-in read-only field inspector to sample a post and map fields in one click.
* Stateless Streamable HTTP MCP profile 2025-11-25, plus an MCP Apps card.
* Page links or a sample request with name, email and privacy consent; optional company and message.
* Email delivery using the administrator-selected recipient, configurable subject, and WordPress mail system.
* Signed short-lived request forms, atomic quotas and at-most-once processing per form token.

Nothing is published on activation. The MCP endpoint and real email delivery have separate switches, both off by default.
Review public visibility before enabling a catalogue, especially on sites with membership or access-control plugins.
Integrations can further restrict records using the rwac_item_is_public filter.

Real email delivery is blocked on non-production and common local domains (including DDEV) to prevent accidental sends from staging copies.
It does not change existing page URLs, robots.txt, sitemaps, SEO metadata or existing contact forms.

== Installation ==

1. Upload the `rowanweb-agent-catalog` directory to `/wp-content/plugins/`, or install the plugin ZIP through WordPress.
2. Activate RowanWeb Agent Catalog.
3. Open Settings > Agent Catalog. Add a catalogue, select approved records and fields, and review guest visibility.
4. Save and use Preview. The connection switch can stay off during administrator preview.
5. For an external AI client, use a reachable HTTPS endpoint and configure reverse-proxy request limits.

Network activation on multisite is not supported in this initial version; activate and configure on individual sites only.

== Frequently Asked Questions ==

= Does the plugin call an AI provider? =

No. The AI client connects to the site's MCP endpoint. There is no server-side AI API key, telemetry or AI subscription in the plugin.

= What is exposed? =

Only approved, published, publicly viewable, password-free records in an enabled catalogue.
Titles, summaries and mapped attribute values are converted to conservative plain text. Fields containing URLs or contact data are omitted.
The sample URL field cannot be used as a public attribute or summary.

= Does a successful email response prove delivery? =

No. WordPress wp_mail returning true means the mail system accepted the message for processing.
It does not prove inbox arrival or CRM lead creation. The sample is released only after that adapter acceptance.
On failure, no sample URL is returned. Identical retries of an accepted token return the same result without resending.

= Does hiding the sample URL protect the file itself? =

No. This plugin controls disclosure through its own channel. An existing public file URL remains publicly accessible outside the plugin.

= Is a form token proof of a human? =

No. The token, minimum form age, honeypot and quotas limit abuse but do not authenticate a person.
Before production exposure, assess traffic and add site-appropriate anti-spam and reverse-proxy protections.
Quota failures deny requests. The cloud client's IP is not treated as the visitor's identity.

= Do I need MCP Adapter, ACF or Contact Form 7? =

No. The plugin has a narrow standalone MCP endpoint. ACF is not needed for scalar meta or stored JSON/serialized-array table projection.
There is no generic WordPress abilities discovery endpoint.

== Privacy ==

The plugin does not store request names, email addresses or messages in its database table.
The mail system receives the submitted fields and configured recipient when real delivery is explicitly enabled.
Site mail/SMTP plugins and rwac_request_submitted callbacks may apply their own retention policies.
The site owner supplies the privacy policy URL and consent statement for each request-enabled catalogue.

The plugin-owned rwac_state table stores keyed hashes, counters, processing statuses and expiry timestamps.
Rate counters use windows of 1 minute, 1 hour or 1 day. Receipts expire 24 hours after the 15-minute form expiry.
Hourly cleanup removes expired state in bounded batches. Low-traffic sites may clean up later because WordPress cron needs traffic.
Deactivation removes the cleanup event but keeps settings/state; uninstall removes this plugin's settings and table.
No raw visitor IP, authorization token, request body or gated URL is logged by this plugin.

== External services ==

The plugin has no external data services, remote scripts or fonts. Freemius is the exception for optional opt-in, Pro licensing and updates, described below.
When the owner enables the public connection, the connecting AI client receives approved public data.
When the user confirms a sample request and the owner enabled delivery, WordPress sends the submitted contact fields to the configured email recipient through the site's mail transport.
AI-client account requirements, data handling and access policies are managed by the selected client and site owner.

= Freemius (optional opt-in, Pro licensing and updates) =

The plugin includes the Freemius SDK for its separate Pro version. On a free installation, the SDK presents an optional opt-in after activation. You can skip it. With opt-in, the SDK sends the consented installation information to `api.freemius.com`. Pro license activation and license/update checks also use `api.freemius.com` when an administrator activates or manages a license and when WordPress checks for plugin updates. The checkout opens at `checkout.freemius.com` only if an administrator follows a purchase link.

* What may be sent: site URL, WordPress and PHP versions, plugin version, site language, administrator name and email (when opting in), and the installation/license identifiers needed for licensing and updates. Freemius may also receive plugin activation, deactivation and uninstall events. Requests happen at opt-in, license actions and WordPress update checks; the plugin does not send catalogue records or sample requests to Freemius. Freemius handles retention under its own privacy policy.
* To avoid optional usage sharing, skip the opt-in. A Pro license can be deactivated from the plugin account screen; license-only features and updates then require a valid license again.
* Freemius [Terms of Service](https://freemius.com/terms/), [Privacy Policy](https://freemius.com/privacy/) and [details on what is collected](https://freemius.com/wordpress/usage-tracking/).

== Development source ==

Human-readable card sources and pinned dependency manifests are included in ui/.
To rebuild: cd ui, run npm ci, then npm run build. The generated resource and dependency licences are written to assets/mcp/.
Node.js is a build-time tool only. No Node.js service is needed on the WordPress host.
The card uses @modelcontextprotocol/ext-apps 2.0.4; dependency licence texts are in assets/mcp/THIRD-PARTY-NOTICES.txt.

== Support ==

Project information: https://rowan-web.ru/en/plugins/agent-catalog/

== Changelog ==

= 0.1.0 =
* Initial release: explicit catalogue mapping (posts, pages, CPTs), safe field inspector, scalar/table/repeater/flexible field projection, stateless MCP 2025-11-25 endpoint, interactive MCP Apps card, and signed email sample requests.
