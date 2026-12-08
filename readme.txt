=== Form Alert ===
Contributors: jimlaroche
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Stable tag: 2.2.35

Sends outgoing WordPress email through the Mailgun HTTP API, logs every send, reconciles delivery via Mailgun webhooks, and alerts on failure.

== Description ==

Form Alert replaces WP Mail SMTP (or any other SMTP plugin) as the mail transport, sending directly through Mailgun's HTTP API. Every send is logged and reconciled against Mailgun's webhook events (delivered vs. bounced vs. complained), and failures trigger alerts by email and SMS (Twilio). Sites without their own Mailgun domain yet send through a shared Mailgun SMTP fallback, with no delivery or open tracking. See README.md in the plugin folder for full setup and configuration details.

== Changelog ==

= 2.2.35 =
* Removed the "Why the dedicated domain matters" note from the setup checklist, and said instead under the Mailgun sending domain field that each site needed its own domain, because Mailgun's delivery and open webhooks were set per domain
* Said under the Webhook signing key field that the key covered the whole Mailgun account, so every site on that account used the same key

= 2.2.34 =
* Noted in the Track opens description that an email sent to several people counted as opened once any one of them opened it, and that no one was then alerted about it

= 2.2.33 =
* Booked an unopened check (wpel_check_unopened_due) for the moment the next watched email's alert fell due, so an email sent at 10:20 with a 1-hour setting was alerted on at 11:20 rather than at the next hourly check, up to 2 hours after sending; one check was booked at a time and each run booked the next, the hourly check stayed as a backstop, and like any WP-Cron event it ran on the first page load after that time
* Rebooked that check when the settings were saved and on update, so emails already waiting followed a changed setting
* Claimed each email for its alert with a single conditional database update, so two checks running at once couldn't alert the same email twice
* Cleared the booked check on deactivation

= 2.2.32 =
* Added a plain-text version to every HTML email, sent through the Mailgun API or the SMTP fallback, since spam filters scored HTML-only mail worse; it kept the same words as the HTML, showed a link's address in brackets when it differed from the link text, and left a plain-text version another plugin had already set alone

= 2.2.31 =
* Logged every open on the email's timeline with the recipient who opened it, the mail client, OS and device, the IP and rough location, how long after sending, and the user agent, so opens nobody made (a security scanner, or another recipient) could be traced
* Added the same details to opens Mailgun flagged as automatic, which still weren't counted
* Recorded each open in a single database update, so opens arriving at the same moment no longer dropped each other's timeline entries
* Added these details to the opens tools/simulate-webhook.php sends, with a check that they reach the timeline

= 2.2.30 =
* Added a WPEL_ALLOW_MINUTES constant for wp-config.php: set to true, it offered and applied the minutes option for the unopened alert time on any site, including production; set to false, it turned minutes off on local and development sites too

= 2.2.29 =
* Added a minutes option to the unopened alert time, for testing; it was offered and applied only on local and development sites, so a database copied to staging or production went back to hours
* Added an every-minute unopened check (wpel_check_unopened_minutely) that ran only while minutes were on, unscheduled itself once they no longer applied and was cleared on deactivation
* Skipped the backlog of delivered, unopened emails when switching to minutes, so they weren't all alerted at once

= 2.2.28 =
* Went back to the earlier Track opens description ("Shows in the Log whether each email was opened...") and moved "Sent by SMS and email (to the alert email)." from under the hour fields to the end of it

= 2.2.27 =
* Stopped counting opens that Mailgun's bot detection flagged as automatic (Apple Mail Privacy Protection, Gmail fetching images on delivery, firewall and antivirus scans), so an email nobody read could still be alerted as missed; they were noted on the email's timeline in the Log instead
* Renamed the Track opens checkbox to "Alert me when form submissions are missed" and rewrote its description to explain when a submission counted as missed and why an email read in Apple Mail could still be reported as missed
* Updated the open tracking notes in mailgun-email-monitor.php to match
* Added automatic-open checks to tools/simulate-webhook.php

= 2.2.26 =
* Added a second stuck-email count to the health report, counting only emails still at Sent that were sent after the newest one a Mailgun webhook confirmed, so the collector could stop flagging missing webhooks as soon as they worked again instead of a week later

= 2.2.25 =
* Pointed the update checker at the GitHub repo's new name, TrueMarket/form-alert (the old mailgun-watch address still redirected, so earlier versions kept updating)
* Rewrote README.md as a short overview with a map of the code and the release steps
* Moved the health report format notes from the README into includes/class-wpel-health.php, next to the code that built the report
* Changed the update checker comment to say a GitHub token was only needed while the repo was private

= 2.2.24 =
* Added hourly health reports, which posted a signed summary of the site's email pipeline (counts, settings flags and timestamps, no addresses or content) to a collector the True Market team ran, so the team heard about quiet failures such as webhooks no longer arriving, opens no longer being recorded, a switch to the SMTP fallback or a site that stopped reporting
* Added a Health reports section to the Alerting & Logging tab with a Report URL, a Report secret (masked once saved), the outcome of the last report and a Send report now button
* Added the WPEL_HEALTH_REPORT_URL and WPEL_HEALTH_REPORT_SECRET wp-config.php constants, used while the matching fields were blank
* Recorded when the last verified and rejected Mailgun webhooks arrived and when the hourly unopened check last ran, for the reports
* Cleared the health report schedule when the plugin was deactivated
* Documented health reports and the report format in README.md

= 2.2.23 =
* Added a Webhook signing key field to the Sending tab, masked once saved
* Changed the signing key lookup so a key saved in Settings won over WPEL_MAILGUN_SIGNING_KEY, with the wp-config.php constant only used while the field was blank, the same way the Twilio credentials worked
* Replaced the setup checklist's "Missing from wp-config.php" snippet with a Webhook signing key missing warning that explained what broke without it and pointed to the Sending tab
* Updated the simulate-webhook tool's missing-key error to point to the Sending tab
* Documented the above in README.md

= 2.2.22 =
* Added a Hide Wordfence alerts checkbox to the Email Log, which hid emails whose subject started with [Wordfence Alert], showed how many it hid, applied as soon as it was ticked and was remembered for each user
* Fixed out-of-order Mailgun events moving an email's status backwards, such as a late accepted event leaving a delivered email at Sent and out of the unopened check
* Changed unopened-email alerts to go by both email and text (to the alert phone numbers when Twilio was set up), whatever else was ticked, instead of by text only with SMS alerts on
* Renamed SMS alerts on the General tab to Delivery failure ("Text me when the forms fail to send an email") and moved it below Track opens
* Rewrote the General tab introduction and the wording of Submission texts and Track opens
* Made the setup checklist warn when alert phone numbers were saved without the Twilio settings, since unopened alerts now texted them
* Documented the above in README.md

= 2.2.21 =
* Added a Dismiss warning button to the Alert email recipient warning, which hid the form emails listed at the time and showed the warning again if another form email started going to the alert address
* Documented the alert email warning and its Dismiss warning button in README.md

= 2.2.20 =
* Made Submission texts work without SMS alerts turned on, and unticked them on update for sites that had them ticked with SMS alerts off, since they weren't being sent there
* Changed Send test SMS to work whichever texts were turned on, instead of only with SMS alerts on
* Moved Alert phone numbers above SMS alerts and stopped hiding it and Submission texts while SMS alerts were off
* Added a warning under Alert email recipient when a form email went only to the alert address or its domain, so the alert would likely bounce along with it
* Renamed "Watched emails" on the General tab to "Watched forms"
* Rewrote the descriptions for Alert email recipient, Alert phone numbers and SMS alerts in plain, client-facing wording

= 2.2.19 =
* Stopped double submissions from sending twice: a form email identical to one sent in the last two minutes was no longer sent, logged or texted, and was noted as duplicate_suppressed on the original (filterable via wpel_duplicate_window)
* Added a Submission texts setting, off by default, so watched emails were only texted as they were sent when it was ticked; previously every watched email was texted, even ones only ticked for unopened alerts
* Changed the Email Log's From column and View modal to show the visitor's address (from the Reply-To, or the From the form set), with the address it was sent as underneath
* Added the visitor's address to the Email Log search
* Fixed the "Submitted by" line missing from texts when a form put the visitor's email in the From header instead of Reply-To

= 2.2.18 =
* Added a Copy link button to the email viewer in the Email Log that copied a shareable link to the open email
* Added the open email's ID to the Email Log URL (?entry=), so shared or bookmarked links reopened that email
* Fixed bulk actions reopening a shared email after the page redirected

= 2.2.17 =
* Rewrote the SMS alerts in plain, client-facing wording
* Added the submitter's email (from the notification's Reply-To) to submission and unopened texts, and dropped the subject and log link from them
* Changed unopened alerts to send one text per form, listing every recipient and submitter, instead of one combined list
* Changed the send-failure text to name the form and page the email came from, rather than how it was being sent
* Renamed the outage text to "Possible email notification outage", with who to contact for website and email help

= 2.2.16 =
* Added a From column to the Email Log that showed the address each email went out from, with the full name and address on hover
* Added a search box to the Email Log that matched the recipient, subject, From address or Mailgun message ID, keeping the selected status tab and source filter
* Changed the default From email derived from the sending domain from wordpress@ to noreply@

= 2.2.15 =
* Added an XML-RPC source, so emails sent through xmlrpc.php were labelled "XML-RPC (xmlrpc.php)" instead of "Front-end page"
* Renamed the "Login / password reset" source to "Login page (wp-login.php)"

= 2.2.14 =
* Renamed the plugin from Mailgun Watch to Form Alert, including the admin menu, alert and test email subjects; failure alerts sent under the old name were still ignored by the webhook
* Added the Form Alert logo to the Settings and Email Log pages
* Added submission texts: with SMS alerts on, each watched email was texted to the alert numbers as soon as it was sent
* Merged the unopened-alert and submission lists into one "Watched emails" list, with forms on the General tab and other sources on Alerting & Logging; existing selections carried over
* Removed the per-page limit on watched emails
* Removed the unopened alerts "Send by" choice; they went by text with SMS alerts on, otherwise by email
* Simplified the General tab: alert phone numbers only showed with SMS alerts on, unopened settings moved under Track opens, and the overview was rewritten
* Updated the README to match

= 2.2.13 =
* Added a client-facing General tab for alert email, SMS alerts, alert phone numbers and open tracking; Twilio settings stayed on Alerting & Logging and were always shown
* Made unopened-email alerts run whenever open tracking was on, sent by text, email or both, with an optional secondary notice
* Limited unopened alerts to ticked sources only, and skipped older emails when alerts or the secondary notice were turned on

= 2.2.12 =
* Added HTML Forms support

= 2.2.11 =
* Added an "Unopened alerts cover" setting that could limit unopened-email alerts to selected sources, such as one Forminator notification, each optionally limited to one page; it was applied when the check ran, so changes also covered emails still waiting out the threshold
* Recorded the From address each email actually went out with (API, SMTP fallback or Mailgun event) and showed it, along with the source, in the Email Log's View modal

= 2.2.10 =
* Split Force from address into separate Force from name and Force from email settings, each shown under its own field, with existing sites keeping their previous value for both
* Grouped repeat failure alerts: failures with the same recipient and reason within an hour of an alert were logged but not alerted again, and the next alert said how many were held back
* Capped alert texts at 10 an hour (filterable via wpel_sms_max_per_hour), with notes when the limit was reached and how many texts were skipped; outage alarms still went through
* Tagged the plugin's own alert emails and ignored their webhook events, so a bouncing alert address could no longer cause an endless alert loop
* Changed the unopened-email check to send one summary text per run instead of one text per email
* Fixed time cutoffs that were off by the site's UTC offset in the unopened check, the matching of webhook events to log entries and log retention
* Added Delete and Resend bulk actions plus per-row Resend/Delete buttons to the Email Log, with confirmation prompts; resent emails were logged as new entries

= 2.2.9 =
* Added SMTP fallback sending through a shared Mailgun SMTP login for sites without their own Mailgun API key/domain (sent/failed logging only, masked password, no retry of failed API sends, webhook events from the shared domain ignored), and showed the active transport on the Settings page and in test email results
* Updated the Sending tab (renamed from Mailgun Sending): merged the From name/email into one setting for both transports, with a blank name using the Site Title, and made Force from address keep the overridden From as the Reply-To
* Added Twilio settings to the Alerting & Logging tab behind an Enable SMS alerts toggle, replacing the wp-config.php constants (still used as a fallback), with a masked auth token, E.164 validation of the phone number and a checklist warning when SMS setup is incomplete
* Saved every logged email's message and removed the store message body setting
* Added a View button to the Email Log that opened the message, headers and event timeline in a modal
* Updated the README and inline docs

= 2.2.8 =
* Updated Mailgun setup instructions

= 2.2.7 =
* Re-added the Mailgun API key field, so each site's key can be revoked on its own
* Added "Create a Mailgun API key" step to the setup checklist; Check Mailgun config now validates the per-site key

= 2.2.6 =
* Mailgun API key, webhook signing key and Twilio credentials now come from wp-config.php constants (WPEL_MAILGUN_API_KEY, WPEL_MAILGUN_SIGNING_KEY, WPEL_TWILIO_*) and are no longer shown in Settings
* Existing sites fall back to previously saved Settings values until the constants are defined
* Remove the Twilio / SMS tab; alert phone numbers and the Send test email button move to the Alerting & Logging tab
* Update setup checklist and README for shared credentials and dedicated per-site Mailgun domains

= 2.2.5 =
* Add Twilio/SMS settings tab
* Add SMS test button

= 2.2.4 =
* Add check Mailgun config button

= 2.2.3 =
* Fix alert phone numbers disappearing on save

= 2.2.2 =
* Fix Save Changes redirecting to options.php on the settings page

= 2.2.1 =
* Update plugin description

= 2.2.0 =
* Added automatic update checking against a private GitHub repository, via the Plugin Update Checker library.
