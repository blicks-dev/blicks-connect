=== Blicks Connect ===
Contributors: blicks
Tags: mcp, ai, agents, abilities, permissions
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One MCP endpoint for your whole site. Connect an AI app and choose exactly what it may read and change.

== Description ==

**Blicks is not required.** Blicks Connect works on any WordPress 6.9+ site.

Blicks Connect gives AI apps (Claude, ChatGPT, Cursor and any other MCP client) one endpoint for your site, and gives you one screen to decide what each app may do.

* **Access areas per connection.** Content, Site design, Menus, Media and Settings, each off, read or write. Content can be limited to drafts only, to certain post types, or to a list of posts.
* **Never more than its account.** Every connection acts as a WordPress account you choose, and can never do more than that account can.
* **Never the dangerous parts.** Plugins, themes, users and file editing are not areas and cannot be given to any connection.
* **Expiry, pause and revoke.** Connections expire after 30 days by default. Pause one at any time, or revoke it and its password is deleted.
* **Audit log.** Every call a connection makes is recorded, allowed or refused, for 90 days. The log keeps what was called, never the content.

Built on WordPress's own Abilities API and the official MCP Adapter.

== Installation ==

1. Install and activate the plugin.
2. Go to Settings → Blicks Connect and press Add connection.
3. Name it, choose the account it acts as and its access areas, and press Create connection.
4. Copy the MCP client config shown (the password is shown only once) into your AI app.

== Frequently Asked Questions ==

= Does it need Blicks? =

No. It works with any block theme. Blicks adds more design tools when it is installed.

= Can a connection use the rest of the REST API? =

No. A connection's password works only on the Blicks Connect endpoint. It is refused on every other REST route and on XML-RPC.

== Changelog ==

= 0.1.0 =
* First version: connections, access areas, the MCP endpoint and the audit log.
