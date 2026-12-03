=== Altima Feedback Bubble ===
Contributors: altimaweb
Tags: feedback, bug report, screenshot, screen recording, website feedback
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A draggable feedback bubble with annotated screenshots and screen recording, plus an admin inbox to triage, reply, and hand fixes to an AI agent.

== Description ==

Altima Feedback Bubble puts a small blue feedback bubble on your website. Clients, testers and visitors click it to report a bug, ask for a feature or point out a typo, without leaving the page. Each report can carry an **annotated screenshot**, a **screen recording** with optional voice-over, and the exact **element** they mean. The page address, browser details and JavaScript console errors are attached automatically.

Reports land in a full **admin inbox** inside WordPress. Triage them, reply to the reporter, keep internal notes, assign them to a team member, and move them across a **board**. When you want help with the fix, **hand the task to an AI coding agent** with one click. The agent reads a ready-made brief, fixes the code, and posts what it changed back to the report for you to review.

= The bubble =

* Drag it anywhere on the page. Each person's position is remembered.
* Report types you choose: Bug, Feature request, Improvement, Design / layout, Content / typo, Question, or your own.
* **Automatic screenshot**: opening the bubble captures what the visitor is looking at, with no permission prompt and also on phones, ready to mark up with pen and box tools. Password fields are left blank. The visitor can remove it, and nothing is sent until they press Send.
* **Screen recording** (video) with an optional microphone track and a time limit you set.
* **Point at element**: the reporter clicks the broken part of the page and its CSS selector is attached.
* **Upload an image** as a fallback for phones and older browsers.
* Console errors, page URL, viewport, browser and time zone are captured automatically.
* Logged-in reporters see **My reports** with status updates and replies, and can answer back.
* Runs inside a Shadow DOM, so your theme's CSS cannot break it and it cannot break your theme.
* No jQuery and no external libraries. Nothing loads from third-party servers.

= The admin side =

* **Inbox** with status views, type and priority filters, search, sorting and bulk actions.
* **Report view** with the screenshot, video player, environment details, console log and a full conversation thread.
* **Replies** are emailed to the reporter. **Internal notes** stay private to your team and the AI agent.
* **Statuses**: New, Acknowledged, In progress, Queued for AI, AI working, Needs review, Resolved, Closed, Won't fix.
* **Board** (kanban): drag cards between columns.
* **Assign** reports to team members.
* Email notifications for new reports, replies and AI updates.
* A menu badge and admin-bar counter for new reports.

= AI hand-off =

* **Send to AI agent** from any report, from bulk actions, or by dropping a card on the "With AI" column.
* Every task comes with a **Markdown brief**: the report, page and element, browser, console errors, active theme and plugins, your notes and your standing instructions. Copy it or download it as a `.md` file.
* **Agent API** (pull): a REST API with its own revocable key. Coding agents such as Claude Code, Cursor or Copilot agents list queued tasks, claim one, and post results back.
* **Webhook** (push): tasks are POSTed as signed JSON (HMAC-SHA256) to n8n, Zapier, Make or your own server.
* **Start now**: if your agent runs on a schedule, add its "start a run" URL (a Claude Code routine trigger, a GitHub Actions or n8n webhook, your own server) and click **Send and start the agent now** instead of waiting for the next run. Or let every hand-off start the agent at once.
* **Auto-queue** new bug reports, or every report, for AI.
* **A human stays in charge**: the agent can only set "AI working" or "Needs review". You decide when something is resolved.

= Languages =

Included: English, Spanish (Español), German (Deutsch), French (Français), Portuguese – Brazil (Português), Italian (Italiano), Japanese (日本語) and Hungarian (Magyar). By default the plugin follows WordPress: the site language for the bubble and emails, and each user's profile language in wp-admin. Regional variants use the closest included language, for example Mexican Spanish uses Spanish and Portugal Portuguese uses Brazilian Portuguese. To use one language everywhere, pick it under **Settings → General → Language**. Translations from translate.wordpress.org are used automatically when available, and a .pot template is included for new languages.

= Crash reports from your apps =

Connect your mobile or desktop apps under **Feedback → Apps**. Each app gets its own key and sends crash reports (exception, stack trace, app version, device, what happened just before) and in-app feedback to the same inbox. Repeated crashes are grouped into one report with a count and the app versions affected, and a crash that comes back after you resolved it is reopened as a regression. Crash reports can be sent to your AI agent like any other report; the task brief includes the stack trace. A ready-made Android (Kotlin) snippet and a curl example are on the Apps screen.

= Spam protection =

For reports from visitors who are not logged in: a hidden trap field, a minimum time to fill in the form, short-term and daily limits per visitor, a maximum number of links, your WordPress Disallowed Comment Keys, an optional Akismet check, and an optional Cloudflare Turnstile security check. Suspected spam goes to a Spam view instead of the inbox: nobody is emailed and it is never sent to AI. Mark a report "Not spam" to move it back, or block a sender with one click.

= Who can report =

Choose everyone, any logged-in user, or only specific roles. Restricting it to roles lets you add a "Tester" account for a client during a build. Turn the bubble off entirely when the project is done.

== Installation ==

1. Install and activate the plugin.
2. Go to **Feedback → Settings**, tick **Show the feedback bubble**, and choose who can send feedback.
3. Visit your site. The blue bubble appears in the corner.
4. Optional: go to **Feedback → AI agent** to create an agent key or set up a webhook.

== Frequently Asked Questions ==

= Which browsers support screenshots and recordings? =

Current desktop Chrome, Edge, Firefox and Safari support the Screen Capture API. Each time, the browser asks the reporter what to share; they should choose the current tab. Mobile browsers usually do not support screen capture, so reporters on phones can upload an image instead.

= Where are screenshots and videos stored? =

In `wp-content/uploads/altima-feedback-bubble-private/`, not in the Media Library. The folder blocks direct access (on Apache; on Nginx the random file names keep them private) and files are served only to users with the `manage_feedback_bubble` capability, or through signed links that expire.

= Does anything get sent to an outside service? =

Only if you turn it on. Out of the box everything stays on your site. Data leaves the site only when you connect an AI agent (agent key) or a webhook, or when you turn on one of the optional spam checks: Akismet or Cloudflare Turnstile. All of these are off by default. See External services and Privacy below.

= How do I connect Claude Code (or another coding agent)? =

Go to **Feedback → AI agent**, create a key, and copy the ready-made instructions into your agent's project instructions (for example CLAUDE.md or AGENTS.md). Store the key as the `FEEDBACK_BUBBLE_AGENT_KEY` environment variable. The agent can then list tasks, read the brief, claim a task, and post its result.

= Can other roles manage feedback? =

Administrators get the `manage_feedback_bubble` capability on activation. Grant it to any other role with a role editor plugin.

= Can I add my own report types? =

Yes. Edit them under **Settings → General → Report types**, one per line as `key|Label`. Developers can also use the `feedback_bubble_types` filter.

= Is it translatable? =

Yes. All strings use the `altima-feedback-bubble` text domain. Seven translations are included (see Languages above), and `languages/altima-feedback-bubble.pot` is the template for other languages.

== External services ==

Altima Feedback Bubble does not connect to any external service by default. Nothing is sent anywhere unless the site administrator sets it up.

**Administrator-configured webhook (optional).** If an administrator enters a Webhook URL under Feedback → Settings → AI hand-off, the plugin sends an HTTP POST to that URL each time a report is sent to AI (manually, from the board, or by the optional auto-queue), and when the administrator clicks "Send test event". The request contains the report (type, title, description, priority, status, page URL and title), browser details (user agent, viewport, screen size, language, time zone), captured JavaScript console errors, the selected page element, the reporter's display name and role (never their email address), the conversation including internal notes, site information (site URL, WordPress and PHP versions, active theme and active plugins with versions), and signed links to the screenshot and recording that expire after 7 days. Each request is signed with an HMAC-SHA256 signature. The administrator chooses the receiving service, for example their own server, n8n, Zapier or Make, and that service's own terms of use and privacy policy apply to the data it receives. Altima Feedback Bubble has no service of its own and no account to sign up for.

**Administrator-configured "start now" URL (optional).** If an administrator enters a "Start now" URL under Feedback → Settings → AI hand-off, the plugin sends an HTTP POST to that URL when the administrator clicks "Send and start the agent now" on a report, or for every task sent to AI if "Always start the agent at once" is ticked. Depending on the "What to send" setting, the request contains either the same task data as the webhook above, or a text prompt with the task brief (the report, page, browser details, console errors, the reporter's display name and role but never their email address, notes, and site information). If an access token is set, it is sent in the Authorization header. The administrator chooses the receiving service (for example an AI coding agent's run trigger, GitHub Actions, n8n, Zapier or their own server), and that service's own terms of use and privacy policy apply.

**Akismet (optional, off by default; needs the Akismet plugin).** When "Check visitor reports with Akismet" is on (Settings → Spam protection) and Akismet is installed and connected, each report from a visitor who is not logged in is sent to Akismet's spam-check service through the Akismet plugin: the report text, the name and email the visitor typed, their IP address and browser user agent, and the page address. Akismet is provided by Automattic: [Terms of Service](https://akismet.com/tos/), [Privacy Policy](https://automattic.com/privacy/).

**Cloudflare Turnstile (optional, off by default).** If an administrator selects Cloudflare Turnstile as the security check and enters Turnstile keys, visitors who are not logged in load Cloudflare's Turnstile script (challenges.cloudflare.com) in the feedback form, and the site sends the resulting token and the visitor's IP address to Cloudflare to verify it. Cloudflare: [Turnstile Terms](https://www.cloudflare.com/website-terms/), [Privacy Policy](https://www.cloudflare.com/privacypolicy/).

Apart from these optional services, the plugin loads no scripts, styles, fonts or images from other sites.

== Privacy ==

Altima Feedback Bubble stores what reporters submit: their message, optional name and email (or their user account), the page URL, browser details (user agent, screen size, language, time zone), JavaScript console errors from the page, and any screenshot or recording they choose to attach. Screen capture only happens when the reporter clicks the button and approves the browser prompt. Visitor IP addresses are not stored: each report keeps a one-way keyed hash of the IP so an administrator can block a sender.

**External services:** Altima Feedback Bubble does not contact any external service on its own; the optional services below are off by default. If the site administrator:

* sets a **Webhook URL**, each task sent to AI (and each test event) is POSTed to that URL. The task includes the report, environment details, the reporter's name and role (never their email), internal notes, site information (WordPress, PHP, theme and active plugin versions) and signed links to attachments that expire after 7 days. What happens next is governed by the terms and privacy policy of the service the administrator chose.
* sets a **"Start now" URL**, a task is POSTed there when an administrator asks to start the agent at once (or for every hand-off, if chosen), with the same kind of task data and an optional access token.
* creates an **Agent key**, anyone holding the key can read tasks and post notes through the REST API at `/wp-json/altima-feedback-bubble/v1/agent/`. Revoke the key at any time.

All data is removed on uninstall if "Delete all data" is ticked under Settings → Advanced.

== Developers ==

Actions: `feedback_bubble_report_created( $id )`, `feedback_bubble_status_changed( $id, $old, $new )`, `feedback_bubble_message_added( $message_id, $report_id, $author_type, $row )`, `feedback_bubble_sent_to_ai( $id, $result )`, `feedback_bubble_report_deleted( $id )`.

Filters: `feedback_bubble_types`, `feedback_bubble_visitor_can_report`, `feedback_bubble_widget_config`, `feedback_bubble_new_report_data`, `feedback_bubble_ai_brief`, `feedback_bubble_agent_statuses`, `feedback_bubble_admin_recipients`, `feedback_bubble_rate_limit`.

Agent REST API (`/wp-json/altima-feedback-bubble/v1/agent`, header `Authorization: Bearer <key>` or `X-Feedback-Bubble-Key: <key>`):

* `GET /tasks?status=ai_queued` lists tasks
* `GET /tasks/{id}` returns a task with its `brief`, signed `screenshotUrl` and `videoUrl`, and site context
* `POST /tasks/{id}/claim` (`agent`) sets the status to AI working
* `POST /tasks/{id}/notes` (`message`, `status`, `agent`) posts progress or a result

== Third-party code ==

The automatic screenshot uses [modern-screenshot](https://github.com/qq15725/modern-screenshot) 4.7.0 by wxm, MIT licence, bundled in `assets/vendor/modern-screenshot/` with its readable source (`modern-screenshot.src.mjs`) and licence. It runs entirely in the visitor's browser and contacts no external service. It is only loaded when the bubble is opened.

== Screenshots ==

1. The feedback bubble and the report panel with report types.
2. Annotating a screenshot before sending.
3. The feedback inbox with status views and filters.
4. A report with screenshot, conversation and the AI hand-off box.
5. The board view.
6. The AI agent screen with key and setup instructions.

== Changelog ==

= 1.1.2 =
* Fix: the spam time trap's signed server time (new in 1.1.1) is now actually fetched; 1.1.1 requested a wrong address and fell back to the browser's own timer.

= 1.1.1 =
Security release.
* Reports are handed to AI coding agents as clearly marked untrusted data that the report text cannot break out of, and a report from a visitor, an ordinary user or an app no longer starts the agent automatically without a person (only reports from people who can manage feedback do).
* The Agent API key only reaches reports that were handed to the AI, and it can no longer reopen a report a person resolved, closed or rejected.
* A visitor's page link is kept only when it points to this site, and emails to a visitor's unverified address carry only your team's message, not the report's own text or links.
* Hardening: index files in every storage folder (for servers that ignore .htaccess), outbound requests to the webhook and "Start now" URL refuse internal network addresses, the webhook secret is masked on the settings page, and the spam time trap uses a signed server time.

= 1.1.0 =
* New: crash reports and in-app feedback from mobile and desktop apps (Feedback → Apps), with grouping by fingerprint, occurrence counts and regression detection.
* Crash details (stack trace, device, app versions, breadcrumbs) in the report view and in the AI task brief.
* New: the bubble takes a screenshot automatically when it is opened (no permission prompt, works on phones). Password fields are left blank.
* The bubble moves above cookie banners and other bars fixed to the bottom of the screen.
* Better emails: the team gets the full report (page, element, browser and device, console errors, crash details, recent conversation) with the screenshot attached; AI agent updates show the proposed solution with formatting and links, and say when a fix is ready for review. Reporters get the team's note when their report is resolved.
* New: "Send and start the agent now" — starts a scheduled AI agent at once through a "Start now" URL (JSON or text prompt, optional access token), with an option to always start right away. Claude Code routine URLs get the headers they need automatically.
* New: "Review the agent's work" on each report — Approve and merge, Ask the agent, or Reject — and a "Ready to ship" status the agent sets after merging an approved fix.
* The screenshot is shown inside the emails, and other plugins can add reports with feedback_bubble_add_report().

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.2 =
Small fix: the spam check's server-side timer now works as intended.

= 1.1.1 =
Security release: please update. Hardens the AI hand-off, the Agent API and the emails to visitors.

= 1.1.0 =
Crash and feedback reports from apps, automatic screenshots, richer emails, and starting and reviewing an AI agent from each report.

= 1.0.0 =
First release.
