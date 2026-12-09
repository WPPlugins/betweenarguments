=== BetweenArguments ===
Contributors: johninen
Tags: writing, comments, moderation, critical thinking, fallacies
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Check the reasoning of a post before you publish it, and give moderators a private reasoning and tone check for comments.

== Description ==

BetweenArguments checks a passage for the strength of its reasoning and for likely logical fallacies. This plugin brings that check into WordPress.

**For writers**

* A "Check reasoning" panel in the block editor sidebar and in the pre-publish checks, and a meta box in the classic editor.
* Check the whole post (the title is left out and the content is reduced to plain text), or only the selected blocks.
* The panel shows the length against your limit before you press the button. A post that is too long can be checked in its first part, cut at a sentence boundary, or continued on BetweenArguments.com.
* Results show the strength rating, the likely fallacies with a one-line definition and a link, tone highlights when your account has tone ratings, and a link to the full report.
* Optionally, the last result is remembered privately with the post and shown again when you reopen it, with a note when the text has changed since.

**For moderators**

* A "Check reasoning" row action and bulk action on the Comments screen.
* A private "Reasoning check" column with a compact badge (for example "Rude tone" or "Personal attack") and details on demand. Tone counts more than fallacy labels: a hasty generalization is no reason to moderate a comment, rudeness is.
* Filter the list by "Needs attention", "Rude tone", "Checked" and more, or sort it by the check.
* Checks wait between each other as the account requires, with a visible countdown. An API token removes the wait.
* Optional, off by default: check new comments automatically in the background with WP-Cron, so commenters never wait. Optional, off by default: hold a comment for moderation when its tone is rude.
* Nothing is ever shown publicly about someone else's comment.

**For commenters (optional, off by default)**

A "Check my reasoning" button below the comment field lets a visitor check their own comment before posting. The visitor's browser sends the text straight to BetweenArguments.com as a guest, so it does not use the site's connection or cost the site anything. The box says so before anything is sent, and the result is shown only to that visitor.

**Free to use, with optional accounts**

Every feature of the plugin is free. Without an account, authors' checks run as a guest from their own browser, with a short text limit and a wait between checks. Connecting a free BetweenArguments account allows longer texts with a shorter wait and saves reviews to the account. A paid Plus account adds longer texts, shorter waits, tone ratings and deep reviews. A Premium account adds more deep reviews a month, each written with the analysis method that fits the text; the panel follows such a review while it is written and links to it on the site. A separate API subscription allows high-volume checks without waits, which suits sites that check many comments. Accounts and payments are handled on BetweenArguments.com; the plugin never handles payment. Current limits and prices are shown by the service itself on the plugin's settings page.

== External services ==

This plugin relies on BetweenArguments (https://betweenarguments.com), an external service that analyzes the reasoning of a text. Without it the plugin does nothing.

What is sent, when, and from where:

* When an author or editor presses "Check reasoning" in the editor: the text being checked (the post content as plain text, or the selected blocks) and the kind of check (quick, tone or deep), and for tone and deep checks from the server a flag saying the plugin can collect a review written in the background. If the site or the author is connected to a BetweenArguments account, the request goes from the site's server with the account's token. If not, it goes from the author's browser without a token, and BetweenArguments sees the author's IP address as with any website.
* When a moderator checks comments, or when the optional automatic check runs: the text of each comment and the kind of check, from the site's server, with the site's token. The commenter's name, e-mail address, IP address and the page address are not sent. Comment checks need a connected account or API token.
* When a visitor presses the optional "Check my reasoning" button: the text the visitor wrote and the kind of check, sent from the visitor's browser to BetweenArguments, without a token.
* When the editor panel opens without a connection: a request from the author's browser for the guest limits, without any text.
* When an administrator connects or disconnects the site, or an author connects their own account: the name of the connection ("WordPress: " and the site title), and later the request to revoke the token.
* While a Premium review is written in the background: requests from the site's server, with the token, asking whether that review is ready. They carry no text.
* When someone chooses "Continue on BetweenArguments": the text (up to 90,000 characters) and kind of check, from their browser, to create a link that opens the text on the site.

Every request carries a header naming the plugin and its version. The plugin sends no page addresses, no analytics and no tracking, and loads no remote code.

BetweenArguments passes texts to an AI analysis provider of its own to rate them. Terms of use: https://betweenarguments.com/terms. Privacy policy: https://betweenarguments.com/privacy.

== Installation ==

1. Install the plugin from the Plugins screen, or upload the `betweenarguments` folder to `/wp-content/plugins/`, and activate it.
2. Open Settings, BetweenArguments. Choose "Connect to BetweenArguments", sign in or create a free account in the tab that opens, and approve the site. You can also paste a plugin token or an API token under "Advanced".
3. Choose who may run checks, and turn on the optional comment features you want.
4. Open a post and choose "Check reasoning" in the editor's sidebar.

== Frequently Asked Questions ==

= Do I need an account? =

No. Without one, authors can check posts as guests from their own browser. A free account allows longer texts and a shorter wait. Comment checks run from your server and need a connected account or API token, because guest checks from a server would be counted against the server's address and shared with every other site on the same host.

= Does the plugin show anything about comments on the public site? =

No. Results for comments are stored privately with the comment and shown only on the Comments screen to people who may moderate. The optional "hold for moderation when rudeness is high" setting is off by default and only moves a comment back to the pending list.

= Why is there a wait between checks? =

BetweenArguments limits how often an account can run fresh checks. The panel and the Comments screen show a countdown. An API token has no wait between checks.

= Can each author use their own account? =

Yes, unless you turn it off. Each author can connect their own account on their profile page. Their checks then use their own limits and saved reviews. Authors without a connection use the site's.

= Where is the token stored? =

On your server only: in the options table for the site, and in user meta for authors' own connections, encrypted with a key derived from the salts in wp-config.php when OpenSSL is available. It is never sent to the browser.

= Can I test against another server? =

Yes. Define `BETWEENARGUMENTS_BASE_URL` in wp-config.php, or use the `betweenarguments_base_url` filter. `BETWEENARGUMENTS_BROWSER_BASE_URL` sets the address that browsers call, if it differs.

= What happens to my data when I uninstall the plugin? =

Uninstalling deletes the settings, connections, cached limits and every stored result, and revokes the site's and authors' plugin tokens at BetweenArguments.

== Screenshots ==

1. The "Check reasoning" panel in the block editor with a result.
2. A post that is longer than the account's limit, with the offers to check the first part or continue on the site.
3. Locked modes stay visible, with the service's own suggestion.
4. The Comments screen with the private column, details and the queue countdown.
5. The settings page while connecting.
6. The optional "Check my reasoning" button on the comment form.

== Changelog ==

= 0.1.0 =
* First release: post checks in the block and classic editors, Premium deep reviews written in the background (collected without long requests, shown with their analysis method), comment checks for moderators with a queue, optional automatic checks, the optional public self-check button, device connect flow, per-author connections and privacy tools.

== Upgrade Notice ==

= 0.1.0 =
First release.
