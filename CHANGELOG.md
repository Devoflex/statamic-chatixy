# Changelog

All notable changes to `chatixy/statamic-chatixy` are documented here.

## 1.0.0 - 2026-07-30

Initial release.

- Injects the Chatixy loader `<script>` before the last `</body>` on every
  front-end page, via response middleware on the `statamic.web` group. No
  template edits and no theme cooperation required.
- Control Panel settings screen under **Tools -> Addons -> Chatixy AI Support
  Agent** (Statamic 6's native addon settings blueprint). Accepts the bare
  64-character widget key, `<key>.js`, or the whole `<script>` snippet.
- Works on the free **Core** tier as well as Pro; no licence machinery.
- The loader origin is pinned to `https://chatixy.com` and its subdomains. There
  is no settable host, and the allow-list pattern is anchored at both ends.
- Flushes Statamic's static page cache on settings save
  (`AddonSettingsSaved` -> `StaticCache::flush()`), so a rotated key takes effect
  on already-cached pages.
- Leaves non-HTML responses byte-for-byte untouched: JSON, RSS/Atom, XML
  sitemaps and any `content_type`-overridden view. Also skips the Control Panel,
  Live Preview, redirects, streamed and file responses, HTML with no `</body>`,
  and any page that already carries the loader.
