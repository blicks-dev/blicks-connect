=== Blicks Connect ===
Contributors: blicks
Tags: mcp, ai, agents, abilities, permissions
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.5.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One MCP endpoint for your whole site. Connect an AI app and choose exactly what it may read and change.

== Description ==

**Blicks is not required.** Blicks Connect works on any WordPress 6.9+ site.

Blicks Connect gives AI apps (Claude, ChatGPT, Cursor and any other MCP client) one endpoint for your site, and gives you one screen to decide what each app may do.

* **Access areas per connection.** Content, Site design, Menus and Media, each off, read or write. Content can be limited to drafts only, to certain post types, or to a list of posts.
* **Never more than its account.** Every connection acts as a WordPress account you choose, and can never do more than that account can.
* **Never the dangerous parts.** Plugins, themes, users and file editing are not areas and cannot be given to any connection.
* **Expiry, pause and revoke.** Connections expire after 30 days by default. Pause one at any time, or revoke it and its password is deleted.
* **Audit log.** Every call a connection makes is recorded, allowed or refused, for 90 days. The log keeps what was called, never the content.

Built on WordPress's own Abilities API and the official MCP Adapter.

== Installation ==

1. Download blicks-connect.zip from https://github.com/blicks-dev/blicks-connect/releases/latest, then upload and activate it under Plugins → Add New → Upload Plugin. Later releases appear on the Plugins screen as updates.
2. Go to Settings → Blicks Connect and press Add connection.
3. Name it, choose the account it acts as and its access areas, and press Create connection.
4. Copy the MCP client config shown (the password is shown only once) into your AI app.

== Frequently Asked Questions ==

= Does it need Blicks? =

No. It works with any block theme, and content and media work with classic themes too. Templates, template parts and global styles need a block theme.

= How does an app sign in? =

Two ways. Paste the connection's password into the app's MCP config, or let an app that supports MCP sign-in (OAuth 2.1 with PKCE) ask for access: you approve it on your own site, choosing the account and access areas, and can revoke it like any other connection.

= Does it send my site's data anywhere? =

No. It answers the apps you connect, with what each connection may see. It makes two kinds of outgoing request, and neither sends your content:

* Update checks: about twice a day, WordPress asks GitHub (api.github.com) for the latest Blicks Connect release, and downloads it from github.com when you update. GitHub sees your site's IP address and the plugin version. GitHub's privacy statement: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement
* Media → upload from URL, when a connection with media upload access asks for an image: the site downloads that image from the address given. Addresses on private networks are refused.

= Can an app open the editor signed in? =

Not unless you allow it. Editor sign-in links are off by default; a developer can turn them on with the `blicks_connect_editor_links` filter. A link works once, within 60 seconds, for one post the connection can already edit as a draft.

= Will an app trying several versions of a page clutter my Pages screen? =

No. An app builds alternatives as variants: private copies of the page that never appear in Pages, Posts, search or menus. A variant previews inside the page itself, in the page's own template. Keeping one writes it to the page (saving a revision first, so it can be undone) and removes the rest. Variants left untouched for a day are removed automatically.

= Does an app change my header or footer straight away? =

Not when it uses a draft. WordPress keeps no draft of a header, footer or template, so an app builds on a variant of it instead. The variant previews on a real page of your site, in place of the original, and only the app's preview link shows it. Nothing changes for visitors until the app puts it live, which needs the connection's design area set to write. Making a draft needs design read and content drafts. Drafts left untouched for 30 days are removed.

= What is the script on a preview link? =

A preview link carries a small script, the block picker, so an app on your own computer that shows the preview in a frame can let you point at a block ("this heading") or try new wording in place. It does nothing unless the window framing the page is on the same computer (127.0.0.1, localhost or [::1]); it saves nothing and sends nothing anywhere else. No other page of your site gets it. A developer can turn it off with the `blicks_connect_preview_picker` filter.

= What if I open a page while an app is working on it? =

The block editor tells you which app is working on the page and pauses saving, so you cannot overwrite its changes by accident. Choose Edit anyway to save regardless. When the app finishes, the editor offers to reload. The app's mark lapses after three minutes if the app stops without lifting it.

= Can a connection use the rest of the REST API? =

No. A connection's password works only on the Blicks Connect endpoint. It is refused on every other REST route and on XML-RPC.

== Changelog ==

= 0.5.0 =
* Setting up a whole site: an app with Site design write access can set the Blicks colours and fonts (site-styles-get, site-styles-set) and the site name and tagline (site-identity-set). Choosing the front page also needs live content access. All three need an administrator account.
* content-update can change a post's slug.

= 0.4.2 =
* Apps can connect to sites whose REST API is closed to visitors by a security, maintenance or coming-soon plugin. Only Blicks Connect's own routes are opened; the rest of the REST API stays closed.

= 0.4.1 =
* Multisite: on a network where sites live in subfolders, an app approving one site now finds that site's sign-in, not the main site's.

= 0.4.0 =
* Settings → Blicks Connect and the app consent screen are redesigned. Each access area shows its levels side by side and says what the chosen one allows; Live is marked.
* The new password screen has a Copy button for each value and stays up until you leave it.
* Recent activity shows each call as allowed, refused or an error, and can be narrowed to one connection.

= 0.3.0 =
* Block picker: a draft preview link lets an app on your own computer point at a block or try new wording in place. It answers only a window on the same computer; the blicks_connect_preview_picker filter turns it off.

= 0.2.0 =
* Blicks tools: when Blicks is active, a connection also gets Blicks' block catalog, design system, validator and layout tools (blicks-*), held to its access areas and the posts it covers.
* Variants: build alternatives of a page privately, preview them in the page's own template, keep one.
* Drafts of headers, footers and templates: an app builds on a variant of the part, previews it on a real page in place of the original, and puts it live with design-update-part.
* Variants keep revisions, so each write to one can be undone.
* A page's preview can show draft headers and footers in place of the live ones.
* Post lock: an app can mark a post while it works on it; the block editor then shows a notice and pauses saving.
* Fix: a fatal error when another plugin asks for the current user while plugins load.
* Fix: no translation notice in responses when WP_DEBUG is on.
* Fix: a fatal error when listing only templates or only template parts.

= 0.1.0 =
* First version: connections, access areas, the MCP endpoint and the audit log.
* Updates from GitHub releases.
