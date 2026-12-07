=== MarketTempo MCP – AI Site Editor ===
Contributors: markettempo
Tags: mcp, ai, claude, chatgpt, ai assistant
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.2.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Edit your WordPress site from Claude, ChatGPT and other AI assistants. Safety modes, revisions and an activity log keep you in control.

== Description ==

MarketTempo MCP turns your WordPress site into a Model Context Protocol (MCP) server, so you can ask an AI assistant to work on your site in plain language:

* "Draft an About page in the same style as our Services page."
* "Fix the typo in the second paragraph of the Pricing page."
* "Upload this image, add alt text and set it as the featured image."
* "Which pages still have no meta description or featured image?"

Install the plugin, copy the connector URL from **Settings → AI Site Editor**, and paste it into your AI app. You sign in with your normal WordPress login and approve the connection. No API keys or passwords are shared with the AI app.

= You stay in control =

* **Safety modes.** *Read only*: the AI can look but not touch. *Drafts only* (the default): the AI writes drafts; for published pages it works on a draft copy and a person clicks **Apply to original**. *Full edit*: the AI can also publish, schedule and trash content when you ask.
* **Your permissions.** The AI acts as the person who connected it, with that person's WordPress role and capabilities.
* **Choose what it can work on.** Turn tool groups on or off: content, media, menus, design, comments.
* **Undo.** Every content change is saved as a WordPress revision. Nothing is permanently deleted; trashed items stay in the trash.
* **Activity log.** See every change made by an AI app, with what changed and when.
* **Disconnect any time.** Revoke one app or all apps from the Connected apps screen.

= What the AI can do =

* Search and read pages, posts and custom content types, including block markup
* Create and update pages and posts, edit text in place, schedule and publish
* Make draft copies of published pages for review
* Upload images and PDFs and edit alt text, captions and titles
* Manage categories and tags
* Read navigation menus, block theme templates and global styles, so new content matches your site
* Browse block patterns and synced patterns to build pages in your site's style
* Review, moderate and reply to comments
* List and restore revisions

= What the AI cannot do =

While a connected app is working, it has Editor-level content permissions at most, even if you are an administrator, and never more than your own role allows. It cannot change settings, install or change plugins or themes, edit site design, manage users, update WordPress, import or export, or save scripts, styles or other unfiltered HTML. Everything it saves passes through WordPress's standard HTML filtering.

= Works with =

* **Claude** (claude.ai, Claude Desktop and mobile apps) via *Customize → Connectors → Add custom connector*; on Team and Enterprise plans an Owner adds it under *Organization settings → Connectors*
* **ChatGPT** via developer mode apps, where available on your plan
* Any MCP client that supports remote servers with OAuth, such as Claude Code, Cursor and VS Code

= How it works =

The plugin adds a Streamable HTTP MCP endpoint to your site's REST API and a standards-based OAuth 2.1 sign-in (dynamic client registration, client ID metadata documents, PKCE, refresh token rotation and revocation). Tokens are stored as salted hashes and expire automatically.

= Privacy and external services =

This plugin does not send data to MarketTempo or any third party on its own and contains no tracking.

When you connect an AI app, that app (for example Anthropic's Claude or OpenAI's ChatGPT) sends requests to your site and receives the content your requests ask for. What the AI app does with that data is governed by that provider's terms and privacy policy:

* Anthropic: https://www.anthropic.com/legal/privacy
* OpenAI: https://openai.com/policies/privacy-policy

When an AI app identifies itself with a client ID metadata document (a URL), the plugin downloads that small JSON document from the app's domain to verify its redirect addresses. When you ask the AI to add an image from a URL, the plugin downloads that file from the address the AI provides.

== Installation ==

1. Install and activate the plugin.
2. Go to **Settings → AI Site Editor** and check that the connection check shows all green ticks. Your site must use HTTPS.
3. Choose a safety mode under **Safety & settings** (Drafts only is the default).
4. Copy the connector URL.
5. In Claude: **Customize → Connectors → Add custom connector**, paste the URL (or the hosted connector https://mcp.markettempo.ai/mcp), leave the OAuth client ID and secret empty, click **Add**, then **Connect**, sign in to WordPress and click **Allow**. On Claude Team and Enterprise, an Owner adds the URL once under **Organization settings → Connectors** and each person then clicks **Connect**.
   In ChatGPT: turn on developer mode, create an app with the URL and OAuth, sign in to WordPress and click **Allow**.

== Frequently Asked Questions ==

= Is it safe to let an AI edit my site? =

Start with *Drafts only*. The AI can prepare drafts and draft copies of live pages, and nothing goes live until a person publishes or applies it. Every change is a revision you can roll back, and everything is logged.

= Does the AI get my password? =

No. You sign in on your own site and approve the connection. The AI app receives a revocable access token limited to this site, which expires after an hour and is refreshed automatically.

= Do I have to use my site's own connector URL? =

No. Your site's own URL (shown under *Settings → AI Site Editor → Connect*) works in any MCP app. You can also use the optional hosted MarketTempo MCP connector at https://mcp.markettempo.ai/mcp: you enter your site address once and sign in on your own site as usual. With the hosted connector, requests pass through MarketTempo's gateway; see https://www.markettempo.ai/legal/markettempo-mcp-privacy/ for what it stores. The plugin itself never contacts the gateway.

= Who can connect an AI app? =

By default anyone who can write posts. Change this under *Who can connect*. The AI never has more permissions than the person who connected it.

= The connection check says /.well-known is not reachable. =

Some servers do not pass `/.well-known/` requests to WordPress. Ask your host to route `/.well-known/oauth-authorization-server` and `/.well-known/oauth-protected-resource` to `index.php`. Most AI apps can still connect through the address in the sign-in challenge.

= The connection check says the Authorization header is removed. =

On Apache, add this line to `.htaccess` above the WordPress block: `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`

= Does it work with classic themes? =

Yes. Content, media and comments work with any theme; reading templates and global styles needs a block theme.

= Will AI edits break code I added to a page? =

No. If a page has code you added in the WordPress editor, such as structured data or an embed, the AI leaves it exactly as it is. If a change would make WordPress remove it, the change is refused and nothing is saved, so you can make that change in the editor.

= Can the AI change site settings, menus, templates or styles? =

No. Connected apps work on content, media and comments only. They can read menus, templates and styles so new pages match your design, but every AI request is limited to Editor-level content capabilities, so they cannot change settings, design, plugins, themes or users. The plugin has no setting or filter that raises this limit.

= Does it work on multisite? =

Each site in a network has its own connector URL and connections. Network-wide tools are not included.

== Screenshots ==

1. Copy your connector URL and follow the steps for Claude or ChatGPT.
2. Approve the connection on your own site.
3. Choose a safety mode.
4. Review every change in the activity log.

== Changelog ==

= 0.2.9 =
* AI edits never silently remove code that a person added to a page in the WordPress editor (for example JSON-LD structured data, an embed or a form). Code blocks already on the page are left exactly as they are, and a change that WordPress would strip them from is refused with an explanation, so the person can make it in the editor instead. This covers editing, replacing text, publishing, trashing, restoring revisions and draft copies.
* AI apps still cannot add or change scripts, styles or embeds.
* Plugin description now matches what connected apps can do.

= 0.2.8 =
* Connect screen and readme: current Claude steps (Customize → Connectors → Add custom connector, then Add and Connect), the Team and Enterprise Owner step, and turning the connector on from the chat's + menu. Removed a mention of a connector directory listing.

= 0.2.7 =
* Connected apps are limited to Editor-level content capabilities (posts, pages, media, comments, categories and tags, and public content types) for every request, whatever the connected user's role. Everything else is off, and the plugin has no filter or setting that raises the limit.
* Restoring templates, styles and menus is no longer offered to connected apps; use Appearance > Editor > Revisions.
* get_site_info no longer lists active plugins, and the activity log shows each person only their own entries.
* Reading templates, styles and menus needs only content access, since they are what visitors already see.
* Uninstalling keeps connections and settings when MarketTempo MCP Pro, which includes this plugin, is installed.

= 0.2.5 =
* Connected apps never have administrative capabilities, even when an administrator approved the connection: settings, design, plugins, themes, users, core updates, import/export and unfiltered HTML are all removed for the length of each AI request.
* Content, excerpts and titles saved by an AI app are always filtered with WordPress's HTML rules, so scripts, styles and event handlers are stripped.

= 0.2.4 =
* The AI now works on content, media and comments only; it can read but not change site settings, menus, templates and global styles.
* Admin and sign-in screen styles are loaded as enqueued stylesheets.
* The activity log only shows other users' changes to administrators, and never shows changes to content the connected user cannot read.
* Fixed the plugin homepage link.

= 0.2.3 =
* Connect screen shows the optional hosted MarketTempo MCP connector next to your site's own URL.
* Updated Claude connection steps (Customize → Connectors).

= 0.2.2 =
* Tool annotations mark "Add an image from a URL" as reaching the open web.

= 0.2.1 =
* Recognizes the hosted MarketTempo MCP connector on the approval screen.
* Readme: explains the optional hosted connector.

= 0.2.0 =
* Extension points for add-ons: tool groups and admin tabs.
* Connect screen links to MarketTempo MCP Pro.

= 0.1.1 =
* Tool list no longer depends on the safety mode, so mode changes apply immediately to apps that are already connected.

= 0.1.0 =
* First release: MCP endpoint, OAuth 2.1 sign-in, safety modes, draft copies, activity log and 34 tools for content, media, menus, design, settings and comments.
