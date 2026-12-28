# Clockwork Companion — Changelog

Versions track `CLOCKWORK_COMPANION_VERSION` in `clockwork-companion.php`. Earlier releases (1.0.0 → 1.16.8) predate this file; treat the git log as authoritative for those.

## [Unreleased]


## 1.48.0 — 2026-12-28

### Added
- **`CLOCKWORK_GATEKEEPER_SITE_ADMINS` constant (`Admin\Pages\GatekeeperPage`)**: set to `true` in `wp-config.php`, it shows **Clockwork → Gatekeeper** to that site's own administrators, not only agency users. They can see the status, active lockouts and lockout log, and unlock addresses. Changing the policy and clearing the log stay agency-only. Off by default, so other sites are unchanged.


## 1.47.1 — 2026-12-28

### Fixed
- **2FA page wrongly said Wordfence two-factor was gone (`TwoFactor\WflsMigrator`, `TwoFactorPage`)**: on sites running the full Wordfence plugin (seen on community.gadoe.org), Companion only looked for the standalone Wordfence Login Security plugin, so it told protected users their two-factor prompt had been removed and to migrate. The login security module inside the full plugin now counts as active, provided its two-factor setting is on.
  - Those users now see that Wordfence is protecting the account and that nothing is needed; moving to Clockwork is optional.
  - Team Status shows "Wordfence 2FA" for them instead of "gate is OFF, migrate now".
  - `GET /two-factor` and `/snapshot` now report `wfls_active: true` on these sites.

## 1.47.0 — 2026-12-28

### Added
- **Gatekeeper Lockout Log (`wp_clockwork_lockout_log`)**: persistent history of login lockouts right on **Clockwork → Gatekeeper** (similar to Limit Login Attempts Reloaded).
  - Records each lockout event with timestamp (UTC), client IP, attempted username, gateway (`wp-login`, `xmlrpc`, `rest`, `ajax`, `2fa`, `cli`), consecutive lockout number, and lockout duration.
  - Tracks extra blocked retry attempts on the active lockout row (`blocked_attempts` + `last_blocked_at`) so high-rate bot floods never bloat the log table.
  - Adds a 24h / 7d / 30d summary strip, search filter (IP, username, or gateway), pagination (25/page), and an agency-only **Clear log** button on the Gatekeeper admin screen.
  - Network-wide on multisite (schema `v3`) and auto-pruned to 30 days / 1,000 rows via lazy prune and the hourly `clockwork_gatekeeper_prune` cron.


## 1.46.5 — 2026-12-21

### Fixed
- **Available updates disappeared on sites with a persistent object cache (`TransientRefresher`)**: after the admin-ajax loopback refreshed the update lists, the refresher deleted `update_plugins` and `update_themes` from the `site-transient` cache group. With a Memcached or Redis drop-in (Pressable, for example) site transients live only in the object cache, so this deleted the lists it had just refreshed. `/plugins` and `/snapshot` then reported zero available updates, and each later refresh did the same, so Clockwork showed these sites as up to date. The same happened after updates run through `Runner` and `ThemeUpdateRoute`.
  - With a persistent object cache the refresher now re-reads both lists from the shared cache (`wp_cache_get(..., true)`) instead of deleting them, which also replaces any stale copy the current request is holding.
  - Without one, the cached copies are still dropped as before, so the next read comes from the database.


## 1.46.4 — 2026-12-16

### Fixed
- **Suspicious activity monitor flagged real users (`AbuseDetector\*`)**: on community.gadoe.org all 18 flags were false positives (13 from starting the BuddyBoss app, 5 from opening the block editor), and the site's own code deactivated those accounts.
  - Endpoints are now counted by registered route pattern, as documented. The old code read a field WordPress never sets and fell back to the URL, so every profile or group opened counted as a new endpoint.
  - Only requests the client sends are counted, including each item of a batch. Block editor preloads, internal `rest_do_request()` calls and `_embed` lookups no longer are.
  - The error signal counts distinct failing URLs, so one broken widget retrying the same URL cannot flag anyone. Requests to routes that don't exist are now counted; they were missed before.
  - Default `route_breadth_threshold` raised from 12 to 60 (stored settings are not changed). Both thresholds are capped at 200, the most that is stored per user.

### Added
- `clockwork_companion_user_flagged_abusive` passes `error_paths`. Code that restricts accounts should require `error_rate` in `reasons`; `route_breadth` alone is only worth a look.


## 1.46.3 — 2026-12-14

### Fixed
- **Login broken for 2FA users on sites where Wordfence Login Security intercepts the login form** (seen on gacss.org once Wordfence passkeys were enabled). Wordfence first sends the username and password to `admin-ajax.php?action=wordfence_ls_authenticate` and expects JSON back. That request runs the `authenticate` chain, so Companion's 2FA gate printed its code page and exited inside it, and Wordfence showed "An error was encountered while trying to authenticate" to every enrolled user. `LoginInterceptor` now skips the challenge for that preflight only (`isWordfencePreflight()`). The preflight never sets an auth cookie, and the form's real POST to `wp-login.php` is still challenged. Locked-out accounts are still refused during the preflight. Sites that got the temporary `clockwork-wfls-ajax-2fa-hotfix.php` mu-plugin can delete it after updating; it already stands down on 1.46.3+.

## 1.46.2 — 2026-12-10

### Changed
- Renamed the Security page card from "REST abuse detector" to **"Suspicious activity monitor"** — friendlier, less alarming label for the same feature. No behavior change; internal names (classes, options, hooks, REST routes) are unchanged.

## 1.46.1 — 2026-12-10

### Fixed
- **Abuse detector settings now autoload**: this option is read on every authenticated REST request, but was cached non-autoloaded, which left it vulnerable to WordPress's "notoptions" negative-cache getting stuck on a stale "doesn't exist" state under some object-cache setups — observed on community.gadoe.org, where the Security page kept showing the detector as off even after it was enabled. Autoloading it loads it as part of the single preloaded options blob instead, sidestepping that cache path entirely.

## 1.46.0 — 2026-12-10

### Added
- **REST abuse detector card on the Security page**: shows on/off state, the current policy summary, and any currently-flagged users with a "Clear flag" button per user. Clearing a flag resets Companion's own detection state only — it does not restore the account's role, which stays a deliberate site-specific decision.

## 1.45.0 — 2026-12-10

### Added
- **REST abuse detector (`AbuseDetector\*`, `/abuse-detector-settings`, `/abuse-flags`)**: flags a logged-in user whose REST activity in a sliding window crosses either of two thresholds — an error rate (401/403/404 responses) or endpoint breadth (distinct route patterns hit) — and fires `clockwork_companion_user_flagged_abusive` for site-specific code to act on (Companion itself takes no action against the account). Logged to the Activity log as `user_flagged_abusive`. Disabled by default; `/abuse-detector-settings` pushes policy (thresholds, window, exempt roles/user IDs), `/abuse-flags` lists and clears flags. Prompted by a scripted account that registered through an open signup form and then scraped member/group/newsletter REST endpoints.

## 1.44.1 — 2026-11-12

### Changed
- **Companion updates itself automatically (`Updates\SelfUpdater`)**: Companion opts into WordPress's background plugin auto-updates (`auto_update_plugin`), so once a release is published on GitHub every site installs it within about a day (WordPress runs the check twice daily; the release lookup is cached for 6 hours), not only the care-plan sites Clockwork Control's nightly update run reaches. Turn it off per site with `define('CLOCKWORK_COMPANION_DISABLE_AUTO_UPDATE', true)` or the `clockwork_companion_auto_update_enabled` filter; `CLOCKWORK_COMPANION_DISABLE_SELF_UPDATE` turns off both. Sites that disable WordPress automatic updates altogether (`AUTOMATIC_UPDATER_DISABLED`) are not affected.

### Fixed
- **Eliminate false-positive uploads malware findings (`SecurityScans\MalwareScanner`)**:
  - `php_handler_in_uploads`: Parse `.htaccess` and `.user.ini` directives instead of matching bare keywords so plugin hardening blocks that *disable* script execution (`SetHandler none`, `SetHandler default-handler`, `AddHandler cgi-script` paired with `Options -ExecCGI`, static `ForceType text/plain` / `application/octet-stream`, `auto_prepend_file = none`, `engine = Off`, and `#`/`;` comments) are no longer reported, while executable handlers (`application/x-httpd-php*`, `proxy:fcgi:...`, `cgi-script` without `-ExecCGI`, `server-parsed`, `Action`, non-empty `auto_prepend_file` / `auto_append_file`, and `engine = On`) remain flagged.
  - `php_in_uploads`: Raise `STUB_MAX_BYTES` from 512 B to 4 KB for comment-only directory-protection stubs, accept small plain-text guard stubs containing zero PHP open tags (`<?`, `<%`, `<script`), allow static HTTP status `header(...)` / `http_response_code(...)` stubs (including `$_SERVER['SERVER_PROTOCOL']` 404 stubs), and exempt `<?php die(); ?>`-prefixed plain-text log files when no subsequent PHP open tag appears after the opening guard.


## 1.44.0 — 2026-11-12

### Security
- **Gatekeeper behind Cloudflare (`Gatekeeper\ClientIp`)**: with no trusted proxies configured, a request arriving from one of Cloudflare's published addresses is attributed to the visitor in `CF-Connecting-IP` (validated), so one lockout no longer blocks everyone sharing a Cloudflare edge on sites whose web server does not restore the real IP. Other peers' forwarding headers stay untrusted. Set Trusted Proxies to `none` to turn this off.
- **Gatekeeper login lockouts restored (`Gatekeeper\*`, `GatekeeperSettingsRoute`)**: Gatekeeper shipped in 1.39.1 from a branch that was never merged, so every release after it (through 1.43.2) dropped it. Sites that had been moved off Limit Login Attempts Reloaded onto Gatekeeper lost all login-attempt limiting, and Clockwork skipped them silently because they stopped advertising the `gatekeeper` capability. This release brings back the current, hardened engine under the same names 1.39.1 used (`clockwork_gatekeeper_settings` option, `{prefix}clockwork_lockouts` table, hourly `clockwork_gatekeeper_prune` cron event), advertises `gatekeeper` on `/health` again and restores `POST /gatekeeper-settings`. **Upgrade note:** sites that had Gatekeeper enabled keep their stored policy and resume enforcing as soon as they upgrade; nothing needs to be pushed from Control. Changes against the 1.39.1 engine:
  - attempts are reserved atomically before the password check and handed back when the credentials are valid, so parallel requests cannot exceed the threshold; a successful login no longer clears an address's earlier failures;
  - IPv6 addresses are counted per /64; consecutive lockouts are forgotten after `consecutive_reset_seconds` (default 24 h);
  - on multisite the lockout table and the policy are network-wide (schema version 2 folds per-site tables into the network table);
  - the REST exemption only matches a dispatched `clockwork/v1` route, not a URL that mentions it;
  - an address Gatekeeper has locked can no longer keep guessing 2FA codes, and a bad code is counted once, through `wp_login_failed`;
  - `CLOCKWORK_GATEKEEPER_DISABLE` in `wp-config.php` switches enforcement off on that server (rescue switch).
- **Trusted proxies for client addresses (`Gatekeeper\ClientIp`, `HmacVerifier`)**: `CF-Connecting-IP` / `X-Forwarded-For` are honoured only from a peer listed in Gatekeeper's Trusted Proxies setting, the new `CLOCKWORK_COMPANION_TRUSTED_PROXIES` constant (comma-separated IPs, CIDRs, or the keywords `cloudflare` and `private`) or the `clockwork_companion_trusted_proxies` filter; `X-Forwarded-For` is read from the right past trusted hops. The same rules now resolve the caller's address for the signed-request rate limiter and the auth-failure / remote-action audit rows, so a caller can no longer pick its own rate-limit bucket or the IP written to the audit log. Cloudflare's ranges can be replaced with the `clockwork_companion_cloudflare_ranges` filter.
- **REST nonce check bypass (`WpForceLoginCompat`, new `Support\RestRequest`)**: The wp-force-login compatibility filter approved REST authentication whenever the request URL merely *contained* the plugin's REST namespace, including inside a query string. Returning `true` from `rest_authentication_errors` also skips core's cookie-nonce (CSRF) check, so a link followed by a logged-in administrator could run any cookie-authenticated REST write, such as creating another administrator. The filter now acts only when the route WordPress has actually parsed is one of the plugin's own signature-gated routes, and serves it as an anonymous user.
- **Signed requests verified once per dispatch (`HmacVerifier`)**: WordPress re-runs a route's `permission_callback` after dispatch to build the `Allow` header. For a mutating request the repeat was recorded as a `replayed_request` failure against Control's own IP and counted towards the rate limit. The outcome is now remembered per request object; a different request carrying the same signature is still refused as a replay.
- **Valid signatures are never rate-limited (`HmacVerifier`)**: The per-IP failure limit was checked before the signature, so 30 unsigned requests a minute from (or spoofed as) Control's address made every correctly signed request return 429. The signature is now checked first and the limit applies only to failures; once an IP is over the limit its failures get a bare 429 with no transient or audit writes (one `rate_limited` row marks when the limit engages).
- **Replay markers outlive future-stamped signatures; form bodies refused (`HmacVerifier`)**: The replay marker expired at receipt time + 300 s while a signature is accepted until its own timestamp + 300 s, so with the caller's clock ahead a captured mutating request could be replayed later; markers now expire at `max(now, timestamp)` + window. A signed request with an empty raw body that arrives with form or file fields is refused (`unsigned_body`, 401), so unsigned multipart values can no longer be read from a captured empty-body request.
- **Two-phase secret rotation (`Auth\Secret`, `SecretRotateRoute`)**: Rotation replaced the secret immediately and ignored whether the write succeeded, so a lost or garbled response desynced the site from Control until a reinstall. The new secret is now stored as pending while the current one stays in force; the verifier accepts either, and the first request signed with the pending secret promotes it. A repeat rotation replaces an unpromoted pending secret, and the route returns a secret only once it is stored (`500 rotate_failed` otherwise). An empty `CLOCKWORK_COMPANION_SECRET` constant now counts as "not pinned" instead of making every request fatal.
- **Privileged remote actions recorded on the site (new `Auth\RemoteActionAudit`)**: Remote code snippets left no trace on the site (the logging call targeted a method that did not exist), and SSO link mint/redeem, connection-key rotation and plugin install/delete/toggle were not logged locally. Each is now written to the site's action log (actor `remote`, caller IP in details). Code snippets are recorded before they run, by SHA-256 hash, never the code; secrets and SSO nonces are never logged. The Activity page labels the new action types.
- **Signed REST responses are never cached (`Rest\NoStoreHeaders`)**: WordPress sends no-cache headers only for logged-in users, so a page cache or CDN that stores `/wp-json/*` could keep `/snapshot`, `/admins`, `/two-factor`, `/debug-log` and similar responses and serve them to unsigned callers. Every response in the `clockwork/v1` namespace, success or error, now carries `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private` (plus `Pragma` / `Expires`), and `DONOTCACHEPAGE` is defined for those requests.
- **2FA code guessing capped per account (`TwoFactor\LoginInterceptor`)**: The 5-attempt cap lived on the pending-login token and every correct password issued a new token, so a password holder could guess codes without limit. Ten bad codes within 15 minutes now lock that account's second step for 15 minutes (`clockwork_companion_2fa_max_failures` filter); a good code clears the counter and no new challenge is issued while locked. A bad code fires `wp_login_failed`, so login limiters count it, a completed challenge fires `wp_login`, and failures are logged with the proxy-aware client IP.
- **No password-only XML-RPC or REST login for 2FA users (`TwoFactor\LoginInterceptor`)**: XML-RPC and REST requests were waved through unchallenged, so a password alone opened `xmlrpc.php` for an enrolled administrator. For users with 2FA enabled a plain password is now refused there; application passwords still work.
- **Changing an active second factor needs a current code (`TwoFactorActions`, Login Security page)**: Disabling 2FA, regenerating backup codes and confirming a new secret over an active one needed only a nonce and a session, so a hijacked session could remove or swap the second factor. These now require a current authenticator or backup code, checked through the same per-account lockout as the login challenge. Each change, and each refused attempt, is written to the action log.
- **Self-update verifies the release checksum (`Updates\SelfUpdater`)**: When a GitHub release publishes a `.zip.sha256` asset (the release workflow does), the update package is downloaded by the plugin and refused unless its SHA-256 matches (`clockwork_checksum_mismatch`); a release that lists a checksum it cannot serve is refused too. Releases without one are left to core as before.
- **Reported lockouts and blocks are sanity-filtered (`LockoutsRoute`, `WordfenceBlocksRoute`, new `Rest\ReportedBlocks`)**: Control turns `/lockouts` and `/wordfence-blocks` into IP bans, but the rows were only shape-checked. Private, loopback, link-local, reserved and CGNAT addresses are now dropped, each list is capped at 500 rows (the response gains `truncated`), and the Wordfence `reason` is stripped of control characters, scrubbed of invalid UTF-8 and cut to 200 characters. The Wordfence table is read under the network's base prefix on multisite.
- **Connection key and secret revealed on demand, to agency users only (`ConnectionPage`)**: The Connection page printed the HMAC secret and connection key into the HTML for every `manage_options` user. The page now renders a masked field; the credentials come from a nonce-protected admin-ajax action that also requires an agency user, and other administrators see a "restricted" notice. The connection key keeps its `{url, secret}` format.
- **Unguessable backup work files, outside the web root when possible (`Backup\Paths`, `BackupRestoreRoute`)**: Partial restore downloads were named from an MD5 of the archive key (built from the domain and date) next to the uploads directory, protected only by an `.htaccess` deny that nginx ignores. Downloads and staged restores now get random 128-bit names, and work files go to a per-site directory beside the WordPress root when that is outside the document root and writable (or to `CLOCKWORK_BACKUP_DIR` / the `clockwork_backup_staging_dir` filter), otherwise to uploads with deny rules for Apache 2.2/2.4 and IIS plus index stubs. Leftovers are swept on every backup create, stage, status and apply call (unfinished backup files after 1 h, restore files after 24 h), and a run that dies removes its own temp files on shutdown.
- **Malware probe coverage (`SecurityScans\MalwareScanner`, `MalwareScanRoute`)**: Directory-protection stubs are recognised by tokenising the file (open tag, comments, whitespace and at most one bare `exit` / `die` / `return`) instead of a text test that tiny files with live code after `?>` could pass. The uploads walk and the signature walk each get their own file and time budget and report whether they completed (`phases`); nothing under uploads is pruned and directories named `cache` are no longer skipped; PHP extensions are matched case-insensitively (`php`, `php3`–`php8`, `pht`, `phtml`, `phar`); `.htaccess` / `.user.ini` files under uploads that map extensions to PHP or prepend a file are reported; files over 2 MB are listed in `skipped_files`; `wp-content` outside the WordPress root is scanned too.
- **Unexpected files in `wp-admin` and `wp-includes` reported (`SecurityScans\ChecksumsRunner`)**: The pure-PHP checksum path only walked the wordpress.org manifest, so a backdoor dropped as a new file was never reported. Both directories are now walked and files missing from the manifest that PHP or the web server act on (PHP extensions, `.htaccess`, `.user.ini`) are reported as `should_not_exist`, with a version-aware allowance for what WordPress 7.0+ ships outside the manifest.

### Fixed
- **Database backups corrupted every `%` (`DatabaseDumper`, `SqlImporter`)**: Values were escaped with `esc_sql()` and written straight to the dump file. `esc_sql()` replaces each `%` with a per-request placeholder token that only `$wpdb->query()` reverses, so permalink structures, URL-encoded content, and serialized options containing a `%` were archived — and restored — as a 66-character token. The dumper now removes the placeholder before writing and stamps the dump with a format marker. Dumps without the marker (every archive taken before this release) are repaired during import, so existing backups restore correctly.
- **Maintenance mode never took effect (`MaintenanceGuard`)**: The guard hooked `plugins_loaded` at priority 2 from inside the plugin's own priority-5 `plugins_loaded` callback, a priority WordPress had already passed, so the 503 page was never served and restores ran against a live site. It now hooks after boot. **Upgrade note:** a site whose stored maintenance flag is still `enabled` will start serving the 503 page as soon as this version is active — check `GET /maintenance-mode` across the fleet before deploying.
- **Maintenance bypass rules (`MaintenanceGuard`)**: The Clockwork API, `wp-admin` and `wp-login.php` exemptions matched substrings of the URL. They now use the parsed REST route (honouring a custom REST prefix and plain `?rest_route=` permalinks) and the real admin and login paths, and the 503 response is sent with no-cache headers. `admin-post.php` is now bypassed only for signed-in users, so anonymous `admin_post_nopriv_*` handlers (form plugins, sign-ups) get the maintenance page; WP-CLI is always let through; `wp-cron.php` and `xmlrpc.php` keep getting the 503.
- **Consistent, verified database dumps (`DatabaseDumper`, `SqlImporter`)**: Tables are read inside one consistent-snapshot transaction (best effort; non-InnoDB tables and a refused snapshot are reported under `warnings`) and paged by primary/unique key instead of `LIMIT` offset, so concurrent writes neither skip nor repeat rows. Every write and query error is checked and the file is read back against its byte count and footer; a short dump is deleted and reported as a failure. Views are skipped, and single-use login nonces, consumed-signature markers and the plugin's own transients are left out. The importer pre-scans the whole dump and runs nothing unless it ends with the completion footer and matches the table prefix; older dumps from this plugin are replayed with `INSERT IGNORE`.
- **Restore keeps the plugin's own state (`Backup\PluginState`, `BackupRestoreRoute`)**: Importing a dump that recreates the options table rolled the HMAC secret back to its value at backup time (locking Control out after a rotation), left `/backup/restore/status` stale, switched maintenance mode back off mid-restore and dropped the operation lock and replay markers. These are now captured after maintenance mode is enabled and written back right after the import, on success and on failure. Every database file is verified before maintenance mode is enabled or any statement runs; a bad dump fails with 422 and leaves the site untouched.
- **Backup exclusions anchored to `wp-content` (`BackupArchiver`, `FileApplier`)**: Default exclusions matched a bare directory name at any depth, so any directory called `cache`, `updraft` or `node_modules` (for example a plugin's bundled `vendor/psr/cache`) was left out of the backup, and on restore anything called `upgrade` or `debug.log` was skipped at any depth. Defaults are now paths relative to `wp-content`; only `.git` still matches at any depth. Caller-supplied `paths_to_exclude` entries without a slash keep their any-depth meaning; entries with a slash are anchored.
- **Active plugin updates run under maintenance mode and are load-checked (`Updates\Runner`)**: In a REST request an active plugin was swapped with neither core's maintenance mode nor deactivation, so a concurrent request could load a half-removed plugin, and an update that fatals on load was reported as successful. For a plugin that was active, core maintenance mode is now entered once the package is unpacked and always left afterwards, and before leaving the home page is loaded through core's fatal-error check. A reported fatal restores core's temporary backup (WordPress 6.6+) or deactivates the plugin, and the call returns `ok=false` with `load_failed: …`. A blocked loopback does not fail the update; the result carries `load_verified=false`.
- **Branding push no longer wipes unsent settings (`BrandingRoute`)**: `POST /branding` rebuilt the whole option from a fixed key list, so every push dropped keys the payload did not carry, including `agency_email_domains` (which hides the plugin's menu and tools from client administrators), `menu_icon_url` and `hide_version`. Only the keys sent are updated now, and the route accepts `agency_email_domains`, normalised to a list of hostnames.
- **Core updates prefer the current branch (`CoreUpdateRoute`)**: The offer loop took the first offer, so a site on an older branch could stop at `major_not_confirmed` and never get its minor security release, and "major" compared only the first number (6.8 → 6.9 ran without `confirm_major`). Without `confirm_major` the newest offer on the site's current X.Y branch is installed; any X.Y change is a major.
- **Stale "X → X" update entries ignored (`ThemesRoute`, `ThemeUpdateRoute`, `Updates\Runner`)**: `/themes` reported an update whenever the transient had an entry, and theme and plugin updates could re-inject a stale entry and reinstall the installed version. The offered version is now compared with the installed one in each place.
- **Failing update-refresh loopback remembered (`TransientRefresher`)**: The blocking 30 s admin-ajax loopback that refreshes premium-plugin update data was retried on every `/plugins`, `/themes` and `/snapshot` call, pushing them past Control's timeout on hosts that block loopbacks. A failure is now remembered for 15 minutes and the loopback skipped meanwhile. The loopback also no longer deletes the GitHub release cache on every run.
- **SSO login-link lookups bypass the options cache (`Sso\Interceptor`)**: Each well-formed but unknown `?clockwork_sso=` value was recorded in the always-loaded `notoptions` cache entry, so a flood of random values grew it without bound on sites with a persistent object cache. The link is now read with a direct query and consumed with a `DELETE`, which also stops two simultaneous redemptions of one link from both succeeding.
- **Self-update never deletes the running copy (`Updates\SelfUpdater`)**: The legacy mu-plugin cleanup compared directories as raw strings, so with a symlinked `mu-plugins` directory or a custom `WPMU_PLUGIN_DIR` a copy running from mu-plugins could delete itself. Paths are now resolved before comparing, and the cleanup only runs from inside `WP_PLUGIN_DIR`. Keeping the plugin active now reinserts it at its previous position instead of re-sorting `active_plugins`.
- **WFLS migration keeps the old secret until the new one is stored (`TwoFactor\WflsMigrator`, `TwoFactorMigrateRoute`)**: A failed write left a migrated user with no second factor at all; the Wordfence Login Security row is now deleted only after the new 2FA state is confirmed. Remote migrations no longer generate backup codes nobody sees: `/two-factor/migrate` returns `backup_codes_need_regenerating` and `/two-factor` reports it per user until codes are generated.
- **Contact-form lab mode leaves no trace (`ContactForm\Tester`, strategies, new `HookSilencer`)**: Lab mode only suppressed `wp_mail`, so the synthetic lead still reached Flamingo and CF7 mail integrations, Gravity Forms stored an entry and ran every feed, and SMTP plugins that replace `wp_mail()` sent real mail. In lab mode each strategy's integration hooks are detached for the submission and restored afterwards, the Gravity Forms entry is deleted and no feeds or post creation run, WPForms entry storage is off, and lab mode is refused before submitting when `wp_mail()` is not core's. WPForms confirmations are forced to "message" in every mode, so a redirect confirmation no longer kills the REST response.
- **2FA flash messages (`TwoFactorActions`, `EnrollmentNudge`)**: A display name containing `&` or `#` corrupted the confirmation message; flash arguments are now URL-encoded.
- **ElementorCacheGuard log noise (`Compat\ElementorCacheGuard`)**: Failures are logged only when `WP_DEBUG_LOG` is on, instead of on every Elementor save.
- **`/health` and code snippets (`HealthRoute`)**: The `code-snippets` capability is no longer advertised when `CLOCKWORK_COMPANION_DISABLE_CODE_SNIPPETS` is set.
- **Lockouts on multisite (`LockoutsRoute`)**: `GET /lockouts` read only the current blog while `DELETE` cleared every blog and the network option; `GET` now reads the same places `DELETE` clears.

### Added
- **Clockwork → Gatekeeper page (`Admin\Pages\GatekeeperPage`)**: Shows whether lockouts are on, the thresholds and the active lockouts (per-IP and bulk unlock), and holds the policy form, including Trusted Proxies, the one setting Control does not push. It warns when the admin's own request resolves to a private address (no one can be locked out) or arrives unproxied from Cloudflare (everyone on that edge shares one counter). Agency users only, on top of `manage_options`: client administrators get no menu entry, and the page and its actions refuse them.
- **`GET /lockouts` includes Gatekeeper**: Gatekeeper lockouts are listed ahead of Limit Login Attempts Reloaded's, and `DELETE /lockouts` clears both.
- **New `wp-config.php` constants and filters**: `CLOCKWORK_COMPANION_TRUSTED_PROXIES`, `CLOCKWORK_GATEKEEPER_DISABLE`, `CLOCKWORK_BACKUP_DIR`; filters `clockwork_companion_trusted_proxies`, `clockwork_companion_cloudflare_ranges`, `clockwork_companion_2fa_max_failures`, `clockwork_backup_staging_dir`.

### Changed
- **Enabling Gatekeeper no longer deactivates Limit Login Attempts Reloaded**: 1.39.1 switched LLAR off whenever a policy with `enabled` was saved. Control's rollout now retires LLAR itself, site by site, after confirming Gatekeeper is enforcing there; running both meanwhile is harmless. Known limitation: with Companion and Clockwork Renegade both active on one site, each failed login is counted twice.
- **`CLOCKWORK_COMPANION_TRUST_PROXY` now means "trust Cloudflare and private peers"**: It used to make forwarding headers authoritative from any peer. When no trusted-proxy list is configured it now trusts Cloudflare's published ranges and private networks only. **Behaviour change:** a site using this constant behind a public-IP proxy that is not Cloudflare must list that proxy in Gatekeeper's Trusted Proxies or in `CLOCKWORK_COMPANION_TRUSTED_PROXIES`, or every request will be rate-limited and audited under the proxy's address.
- **"Remind me tomorrow" is capped after the 2FA grace deadline (`EnrollmentNudge`)**: A user for whom 2FA is required could postpone the wp-admin lock forever. At most three one-day postponements are allowed after the deadline (the banner shows how many remain), then wp-admin locks to the Login Security page. The count resets whenever the user's deadline is set or cleared.
- **Lockouts reported to Control are IPv6 /64 networks**: Gatekeeper counts and locks IPv6 per /64 and reports the network address; a Control ban of that literal address does not cover the whole /64.
- **Fewer queries per request (new `Updates\InstallState`)**: Front-end requests read the connection secret and several schema-version options (all not autoloaded) on every page view. One autoloaded install record now replaces those reads while it matches; the old checks run only after an install, update or schema bump. The last-contact timestamp is written at most once a minute instead of on every signed request.
- **Backup archives are written in one pass (`BackupArchiver`)**: The zip was closed and reopened every 300 files, which rewrote the whole archive each time and needed up to twice its size in free disk. The PclZip fallback now builds the archive with a single `create()`. The `manifest.json` inside the archive carries `archive_size_bytes: 0`; the manifest returned to Control is unchanged.


## 1.43.2 — 2026-11-11

### Security
- **HMAC V2 Query Signing & Atomic Replay Protection (`HmacVerifier`)**: Enforced `X-Clockwork-Signature-V2` verification whenever signed requests carry non-empty query parameters and replaced transient replay checks with atomic `INSERT IGNORE` locks in `wp_options`.
- **Backup Archive & Restore Path Hardening (`ArchiveExtractor`, `FileApplier`, `ArchiveDownloader`, `S3DirectUploader`)**: Rejected TAR/ZIP symlink and hardlink entries, traversal paths, and symlinked staging targets; enforced `WP_CONTENT_DIR` `realpath()` containment; and required `https://`, `wp_http_validate_url()`, zero redirects, and S3-compatible host suffixes on remote transfers.
- **Self-Updater, SSO, Proxy Trust, & Endpoint Hardening (`SelfUpdater`, `SsoRoute`, `MaintenanceGuard`, `ClientNotifications`, `DebugLogRoute`, `DatabaseRoute`, `MalwareScanner`)**: Restricted self-update package hosts to `api.github.com` / `github.com` / `objects.githubusercontent.com`, switched SSO redirects to `wp_safe_redirect()` with `Referrer-Policy: no-referrer`, ignored `X-Forwarded-For` / `CF-Connecting-IP` unless `REMOTE_ADDR` is a trusted proxy, stripped CR/LF from email `From` headers, bounded `debug.log` tail reads via `fseek()`, escaped `LIKE` wildcards in table prefix queries, and skipped symlinked directories during malware scans.

### Fixed
- **Commercial Plugin & Theme Update Transients (`Runner`, `ThemeUpdateRoute`, `TransientRefresher`)**: Preserved prior update transient entries when REST-context `wp_update_plugins()` / `wp_update_themes()` drops `WP_ADMIN`-only commercial updaters, added `TransientRefresher::forceRefresh()` with object-cache invalidation, and surfaced `WP_Upgrader_Skin` error messages on failed upgrades.
- **Comment Cleanup Action Validation (`CommentsActionRoute`)**: Accepted `cleanup` in the REST route `action` enum validation so bulk spam/trash cleanup requests reach the handler cleanly.


## 1.43.1 — 2026-11-04

### Fixed
- **Active Plugin Preservation During Updates (`Runner` & `PostUpdateVerifyRoute`)**: Removed `Plugin_Upgrader::deactivate_plugin_before_upgrade` during single-plugin updates, added a `pre_update_option_active_plugins` guard, flushed Redis `alloptions` + `active_plugins` caches around updates, and preserved plugin load order (including trailing `nextgen-gallery/*` entries) so concurrent frontend shutdown hooks cannot overwrite `active_plugins` with a stale array.
- **WPForms Contact Form Health Checks (`WpFormsStrategy`)**: Pass the inner `$_POST['wpforms']` entry payload to `wpforms()->process->process()`, bypass WPForms `ajax_submit` / time-limit anti-spam filters during synthetic health-check runs, and populate `first-last` name sub-fields and choice labels when `show_values` is disabled.


## 1.43.0 — 2026-11-02

### Added
- **GitHub Releases Self-Updater (`SelfUpdater`)**: Clockwork Companion now supports running as a standard protected plugin in `wp-content/plugins/clockwork-companion/` and receives updates directly from GitHub Releases (`Clockwork-Web-Dev-LLC/clockwork-companion`) via WordPress's native `Update URI` pipeline (`update_plugins_github.com` and `plugins_api`).
- **Tamper & Deactivation Guards**: Hides Deactivate/Delete action links on the WP Admin Plugins screen and keeps `clockwork-companion/clockwork-companion.php` active in `active_plugins` unless `WP_CLI` is running or `CLOCKWORK_COMPANION_ALLOW_DEACTIVATE` is defined.
- **Seamless `mu-plugins` Migration Guard**: Prevents duplicate class redeclaration if both `mu-plugins/clockwork-companion.php` and `plugins/clockwork-companion/clockwork-companion.php` exist simultaneously, and automatically cleans up legacy `mu-plugins` files once running from `wp-content/plugins/`.

### Fixed
- **Malware Scanner Host Quarantine Prevention**: Split webshell and obfuscation signature literals in `MalwareScanner` so host-level scanners (SiteGround, Imunify360) do not quarantine `MalwareScanner.php`.


## 1.42.0 — 2026-10-28

### Added
- **Backup Manifests**: Backups now collect detailed table sizes, row counts, uploads, themes, and plugins into a standardized `manifest.json` embedded in the backup archive.
- **WP Admin Backup Breakdown**: Backups history table now renders an expandable manifest summary pill and modal breakdown.

## 1.41.0 — 2026-10-28

### Added
- **Care Plan report recipients**: Clockwork → Notifications now lets site administrators manage who receives Care Plan & Maintenance Reports (recipients, frequency, on/off). New HMAC-signed `GET`/`POST /client-notifications` endpoint syncs these settings with Clockwork Control, and `/snapshot` includes them under `client_notifications`.

## 1.40.2 — 2026-10-22

### Changed
- **2FA enforcement is now strictly opt-in by default**: Previously, any administrator without 2FA was automatically placed on an unintended 30-day grace countdown leading to `wp-admin` redirect lockout once expired. 2FA is now purely opt-in: users are only required to enroll if an administrator explicitly clicks "Require 2FA" on their row in **Login Security → Team status** (or if `CLOCKWORK_2FA_REQUIRE_ALL` / `clockwork_companion_2fa_require_all` is explicitly set). Users who already have 2FA enabled remain fully protected and challenged at login as usual.

## 1.40.1 — 2026-10-21

### Fixed
- **2FA grace-period expiry redirect loop**: When an admin or editor's grace period expired (0 days left), `maybeEnforceGrace()` unconditionally redirected every `wp-admin` request to the Login Security page with no self-service way to dismiss or defer, causing a redirect lock that could only be cleared if another admin clicked "Reset" in Team Status. Users can now dismiss the expired prompt for 24 hours via "Remind me tomorrow" (on both the admin notice and the Login Security card) to continue using `wp-admin` normally.
- **REST, AJAX, and logout exemptions**: `maybeEnforceGrace()` now explicitly exempts REST API requests (`REST_REQUEST` and `wp_is_rest_endpoint()`), logout actions (`$_GET['action'] === 'logout'` and `wp-login.php`), and media uploads (`async-upload.php`).
- **Editor 2FA page access**: Non-administrators (like Editors) whose 2FA was required could trigger a 403 or redirect loop when accessing the 2FA page because its parent menu (`clockwork`) requires `manage_options`. `Menu::addMenu()` now registers the page with parent `null` for users lacking `manage_options`, making it directly accessible under the `read` capability.
- **Flash notice double-encoded apostrophe**: Resetting or updating a grace period generated flash notices with HTML entity `&rsquo;` and ran through duplicate `rawurlencode()` calls before `add_query_arg()`, causing URLs to contain `%26rsquo%3Bs` and displaying raw entity text. Changed to standard apostrophes and removed redundant URL-encoding.

## 1.40.0 — 2026-10-14

### Security
- **Query strings are now signed**: `HmacVerifier` signed only method, route, timestamp and body, so the query string of a captured request could be altered or extended. Any request carrying query params (other than `rest_route`) must now send `X-Clockwork-Signature-V2`, an HMAC over the path plus the canonical query (sorted by key, RFC 3986). Requests without query params verify exactly as before. **Deploy the Clockwork app change that sends V2 before rolling this out**, or `/resource-report` pulls will return 401 on updated sites.
- **Replay protection is atomic**: a signed POST/PUT/PATCH/DELETE is now marked used with one `INSERT IGNORE` into `wp_options` (option `clockwork_hmac_used_*`, expired rows purged on the way in) instead of a `get_transient()`/`set_transient()` pair, so two copies of one request arriving together can no longer both run.

## 1.39.1 — 2026-10-13

### Fixed
- **Dashboard widget**: a stray `?>` in `DashboardWidget::renderWidget()` printed the support-URL lookup as literal text under the status grid and triggered an "Undefined variable $supportUrl" warning. The support button also showed when no support URL was set or help links were hidden. Introduced in 1.39.0.

## 1.39.0 — 2026-09-23

### Removed
- **In-plugin support form**: the "Get Support" modal, its admin-ajax proxy to the Gravity Forms REST API (`clockwork_support_submit`), `assets/support-form.js`, and the `CLOCKWORK_SUPPORT_SITE_URL` / `CLOCKWORK_SUPPORT_GF_KEY` / `CLOCKWORK_SUPPORT_GF_SECRET` constants are gone. Any of those constants still in a site's `wp-config.php` are now unused and can be deleted.

### Changed
- **Support links now go to Clockwork's support page**: the header "Get Support" button, the Dashboard widget button, and every "Talk to Clockwork Web Dev" / "Reach out" / "contact us" link across the Activity, Backups, Performance, Security, Traffic and Uptime pages open `https://clockworkwd.com/support/` in a new tab on unbranded sites. White-labeled sites keep using their own support URL, then their support email; with neither set, the header button is hidden and the links render as plain text, so they never point at Clockwork.
- **Dashboard widget** moved from `Admin\Support\SupportForm` to `Admin\DashboardWidget`. The status grid is unchanged.
- **Activity page icons for 2FA admin actions**: `2fa_required`, `2fa_unrequired`, and `2fa_disabled_by_admin` (written by the Login Security page's Require / Unrequire / Disable controls) now get lock/unlock icons and proper labels ("2FA required", "2FA requirement dropped", "2FA turned off") instead of the generic circle and an auto-titlecased "2fa Required".
- **Activity page icons for the remaining action types**: `translations_update`, `site_deactivated`, `site_reactivated`, `site.archive`, `site.unarchive`, `site.email-vuln-report`, `uptime_ignored`, `uptime_unignored`, `wp_core_repaired`, `companion_secret_rotated`, `plugin_update.lock_cleared` (mirrored in from the monitoring app), and `2fa_wfls_migration` / `2fa_wfls_removed` (written by `WflsMigrator`) now get an icon and label.

### Fixed
- **Auto-update changes showed a generic icon**: the Activity page's lookup table keyed this action as `auto_updates_configured`, but the monitoring app records it as `auto_updates_toggled`, so it never matched. Renamed the key.

## 1.38.4 — 2026-09-23

### Changed
- **"Require 2FA" now grants a grace period instead of locking immediately**: pressing Require on a Team Status row used to drop that user's grace deadline straight to 0 (redirect-locked to the Login Security page on their very next wp-admin request). It now starts the same default grace window as the automatic agency-domain path (`EnrollmentNudge::defaultGraceDays()`, 30 days, filterable via `clockwork_companion_2fa_grace_days` / `CLOCKWORK_2FA_GRACE_DAYS`) — the required user gets a dismissible nag banner linking to setup for the length of the window, then the redirect-lock if it lapses unenrolled. An admin who wants a specific account locked out sooner can still zero out that row's grace from the grace-period cell right after requiring it.

## 1.38.3 — 2026-09-18

### Fixed
- **Legacy `clockworkwp.com` logins locked out of agency-only tools**: sites with `agency_email_domains` explicitly configured (typically pushed fleet-wide from Clockwork Control after the clockworkwd.com rebrand) only ever listed the current domain, so any operator whose own login was never migrated off the old `@clockworkwp.com` address was silently denied the Unlock Hub, the cross-user 2FA admin controls (Require/Disable for another user), and the 2FA enrollment nudge — on any site with domain gating turned on, updated or not. `@clockworkwp.com` is now always recognized as an agency domain in `Menu::currentUserIsAgency()`, the same way the configured support-email domain already is, so this self-lockout can't recur regardless of which of the two domains a given login uses.

## 1.38.2 — 2026-09-18

### Fixed
- **Sidebar menu icon**: the bundled logo mark's two embedded raster layers (the colored circle backdrop and accent spike) declared an invalid data-URI MIME type (`img/png` instead of `image/png`), which browsers silently refused to decode — only the bare white "C" glyph rendered in the admin sidebar. Corrected both occurrences in `assets/clockwork-logo-mark.svg` and bumped the asset's cache-busting query param so browsers/CDNs that cached the broken file refetch it.

### Changed
- **Activity page icons**: `cache_purged`, `comments_cleanup`, `wfls_plugin_removed`, and `site.provider_migrated` — action types mirrored in from Clockwork's own ops tool via `ActionLogAppendRoute` rather than generated by this plugin — now get a proper icon and label in the monthly summary tiles and the activity table, instead of falling through to the generic circle and an auto-titlecased label.

## 1.38.1 — 2026-09-18

### Added
- **Dynamic CLOCKWORK_UNLOCK_HUB detection via White Labeling**:
  - The Limit Login Attempts Reloaded (LLAR) Unlock Hub (`Clockwork → Unlock` / `UnlockPage`) is now dynamically detected using the configured `unlock_hub_domain` pushed from Clockwork Control's White Label settings (defaulting to `clockworkwd.com`), removing the need to manually define `CLOCKWORK_UNLOCK_HUB` in `wp-config.php`.
  - Dynamic detection compares `home_url()` against the configured primary agency domain (`WhiteLabel::getUnlockHubDomain()`) with automatic `www.` normalization.
  - Gated to authenticated administrators whose email address matches the agency domain (`*@<hub_domain>`, configured `agency_email_domains`, or `support_email`).
  - Client sites and non-agency administrators are strictly isolated: the Unlock menu item and tab are suppressed, and direct calls to `renderBody()` or `ajaxUnlock()` fail closed with HTTP 403 Forbidden.
  - Preserved full backwards compatibility for sites with `define('CLOCKWORK_UNLOCK_HUB', true);` in `wp-config.php`.
- **White Label sync for unlock_hub_domain**: `BrandingRoute` accepts and stores `unlock_hub_domain` from HMAC-signed configuration payloads pushed from Clockwork Control.

### Changed
- **Public admin menu visibility**: Removed the agency-email domain hiding hook on `admin_menu`. The Clockwork Companion admin menu is now publicly visible to all administrators with `manage_options` across all sites, while sensitive tools (such as Unlock) remain strictly gated to agency staff on the primary domain.

## 1.38.0 — 2026-09-17

### Added

- **Admin control of other users' two-factor** (Clockwork → Login Security → Team Status). Each administrator/editor row gains a **Manage** column with one applicable action:
  - **Require 2FA** — flags the user as required and drops their grace period to zero, so their next wp-admin request is redirect-locked to the Login Security page until they enroll. This is deliberately *not* enrollment-on-behalf: the target still scans their own QR code, and the acting admin never sees their secret or backup codes. A second factor a second person holds isn't a second factor.
  - **Stop requiring** — drops the requirement and restores a full default grace window.
  - **Turn off 2FA** — the lockout-recovery path for someone who lost both their phone and their backup codes. Deletes their secret, backup codes and pending enrollment; they re-enroll from scratch.
- Requiring reaches accounts the automatic nudge never covered (client-domain administrators, editors) but stays strictly **per user** — requiring one client admin does not start nagging their colleagues.
- All three operations write an action-log row (`2fa_required`, `2fa_unrequired`, `2fa_disabled_by_admin`) naming both the target and the acting admin. Removing another administrator's second factor is exactly the move a compromised admin account would make, so it is never silent.
- `GET /two-factor` now reports a per-user `required` boolean, letting the monitoring app distinguish "nobody has chased this account" from "already chased, still not enrolled".

### Changed

- **Login Security is now reachable below `manage_options`** (`TwoFactorPage::SELF_CAPABILITY = 'read'`). It is the only Clockwork page registered below the menu's own capability, because it is where a user sets up their own second factor and where grace enforcement redirect-locks them. Without this, requiring 2FA of an editor would have locked their wp-admin to a page they'd get a 403 on. The page gates Team Status and the Wordfence-removal button on `canManageOthers()` (`manage_options` + agency domain), so a user below that bar sees only their own enrollment card, and the tab strip collapses to the one tab they can open. The parent menu is still `manage_options`, so nobody gains a sidebar entry they didn't have.
- `TwoFactorActions` (the current-user-only enroll/confirm/disable/regenerate/migrate handler) now gates on "is logged in" rather than `manage_options` — every op there mutates only the caller's own meta, and a required editor has to be able to finish enrolling. Its one site-wide op, `remove_wfls`, keeps the full `manage_options` + agency-domain gate.
- Grace enforcement never redirect-locks a user who cannot load the page it redirects to; such a user gets the non-dismissible banner instead of a bounce loop.
- Team Status shows a **"Required — not yet enrolled"** state, and the roll-call's role list is now a single shared constant (`UserSettings::TEAM_ROLES`) used by the table, the HMAC status route, and the admin action guard, so the rows rendered and the rows actionable cannot drift apart.

## 1.37.3 — 2026-09-15

### Security & Hardening

- **Lock down white-label branding**: Removed the in-admin "Branding" customizer submenu and top tab from wp-admin. White-label branding is managed centrally from Clockwork Control and pushed to sites via HMAC-signed REST endpoint (`/wp-json/clockwork/v1/branding`). Direct URL access to `admin.php?page=clockwork-branding` and local POST save requests are now hard-blocked with HTTP 403.

## 1.37.2 — 2026-09-15

### Fixed

- **wp-admin fatal on filtered footer text**: `WhiteLabel::filterAdminFooterText()` declared a strict `string` parameter, so any earlier `admin_footer_text` callback returning `null` fataled every wp-admin page footer (seen live on a client site running WP 7.1). The callback now accepts `?string` and coerces to `''`.
- **Same hardening applied to every other typed filter callback** — `login_message` (2FA expired notice, SSO error), `all_plugins`, and `plugin_row_meta` now tolerate `null` from earlier callbacks instead of fataling. Filters receive whatever the previous callback returned; never trust the type.

## 1.37.1 — 2026-09-12

### Security
- **Restore download SSRF**: archive GETs are HTTPS-only, refuse private/reserved IPs, do not follow redirects, and verify TLS hostnames. File apply skips zip-slip paths even if extraction missed one.
- **Backup upload SSRF**: `POST /backup/create` rejects non-public `upload_url` values before dumping the site, and the S3 uploader refuses CR/LF header injection, private HTTPS targets, and redirects.

### Documentation
- README now documents HMAC replay consume / rate limit and the public-HTTPS rules for backup create and restore URLs.

## 1.37.0 — 2026-09-11

### Added

- **Backup Restore Endpoints** (capability `backup-restore`):
  - `POST /backup/restore/stage`: downloads an off-site archive via presigned HTTPS URL, verifies SHA-256 integrity hash, unpacks archive (ZipArchive or one-shot PclZip for hosts without php-zip), pre-scans database dump and wp-content, and prepares staging state.
  - `GET /backup/restore/status`: non-mutating status polling endpoint (does not burn HMAC replay guard) returning live restore progress and staging sanity checks.
  - `POST /backup/restore/apply`: flips maintenance mode in-process, imports database dump with strict `$wpdb->prefix` statement scoping (fails closed on prefix mismatch, leaving maintenance mode enabled), copies `wp-content/` files over live directory while excluding caches/staging, flushes origin caches, lifts maintenance mode on full success, and unlinks staging files.

### Changed

- **PHP 8.0 – 8.5 support**: minimum PHP lowered to 8.0 (`composer.json` `php: >=8.0`, plugin header `Requires PHP: 8.0`); the two 8.1-only constructs in the codebase (a `readonly` promoted constructor, one `array_is_list()` call) were rewritten, and the source was audited clean of 8.1+/8.2+ syntax.
- Updated test bootstrap to dynamically read `CLOCKWORK_COMPANION_VERSION` from `clockwork-companion.php`.

### Fixed (post-review hardening of the restore endpoints)

- **Apply no longer reports success on a missing staging area**: before touching maintenance mode, apply verifies the staged directory, database dump, and `wp-content/` payload still exist; otherwise it returns 409 `staging_missing` without enabling maintenance.
- **Resumable downloads**: interrupted archive downloads keep a partial file keyed to the archive and resume with an HTTP `Range` request on the next stage call (restarting cleanly if the server ignores Range); download failures now record the HTTP status (e.g. `HTTP 403`) for diagnosability.
- **SQL import is whitelist-only**: only `SET`, and prefix-scoped `DROP TABLE`/`CREATE TABLE`/`INSERT INTO`, ever execute; any other statement (e.g. a foreign dump's `LOCK TABLES`/`ALTER`) is skipped and counted (`skipped_statements`), and dumps with single lines over 64KB no longer split mid-statement.
- **File apply corrections**: theme/plugin `index.php` files are restored again (the old exclude filtered them tree-wide), `wp-config.php` is never copied even if present inside the archive's `wp-content`, and the Companion self-preservation match no longer catches sibling directories.
- **Zip-slip guard**: archive entries are validated on both extraction engines (ZipArchive and PclZip); any `../`, absolute, or drive-prefixed entry aborts the restore as `unsafe_archive`.
- **Apply identity check**: apply accepts the expected `archive_key` and 409s (`archive_mismatch`) if it doesn't match the staged state, preventing a stale stage from being applied as the wrong archive.
- Download-progress writes to `wp_options` are throttled (≥5MB or ≥3s between persists); all `database/*.sql*` files in an archive are imported, not just the first; a `.gz` dump on a host without zlib fails with a clear `zlib_missing` error instead of being parsed as binary.

## 1.36.0 — 2026-09-11

### Added

- **`POST /backup/create`** (capability `backup-create`). Takes a full site backup — pure-PHP database dump via `$wpdb` (500-row chunks, streamed to `.sql.gz`, no `mysqldump`/`exec`) plus a zip of `wp-content/` and `wp-config.php` (caches, logs, other backup plugins' folders, and `.git` excluded) — and streams it directly to a presigned S3 PUT URL (`x-amz-storage-class: GLACIER_IR`) with zero local RAM buffering. Temp files cleaned in `finally`. Powers Clockwork's per-site off-site backups for unhosted/custom sites.
- **Connection screen** (`Tools → Clockwork → Connection`, capability `connection-key`): live connection status, copyable base64 Connection Key, and manual domain+secret fallback — the ManageWP-style pairing flow for sites Clockwork doesn't host.
- **Dual loader**: the plugin now resolves its own directory correctly whether installed as a regular plugin (`wp-content/plugins/`) or an mu-plugin (`wp-content/mu-plugins/`).

### Fixed

- **PHP 8.1 compatibility**: `HmacVerifier::verify()` used a PHP 8.2-only `true|\WP_Error` return type, fataling every signed REST call on 8.1 hosts. Now `bool|\WP_Error`.
- **`plugins.php` white screen**: `WhiteLabel` hooked `show_advanced_plugins` as though it received a plugin list; WordPress passes a boolean. Hook removed.
- **Missing header logo on regular-plugin installs**: assets were always resolved via `WPMU_PLUGIN_URL` (defined even when unused), 404ing on non-mu installs. New `WhiteLabel::bundledAssetUrl()` resolves against the actual install location.
- **Backup zip on hosts without php-zip**: `BackupArchiver` falls back to a one-shot PclZip create (per-file `add()` was O(n²) and 504'd behind ~60s gateways).
- **Backups page copy**: the off-site archive card no longer promises the host-copy pipeline's "copied twice a week" wording on sites where this plugin itself takes the backup directly (`source=clockwork-companion`); history table renders combined Date · Type · Size rows for full archives.

## 1.35.0 — 2026-09-10

### Added

- **`POST /cache/flush`** (capability `cache-flush`). Flushes the WordPress object cache, Spinup page cache helpers when present, and WP Engine varnish/memcached helpers when present. Clockwork calls this once per site when an update batch for that site finishes.

## 1.34.0 — 2026-09-06

### Added

- **Agency email domains are now a setting instead of a hard-coded list.** Menu visibility used to be gated on two compiled-in email domains, so any other operator installing Companion got an invisible admin menu with no way to fix it short of editing the source. The domains now come from a new **Agency Email Domains** field under Branding, the `CLOCKWORK_AGENCY_EMAIL_DOMAINS` constant (for deploying one value across a fleet from `wp-config.php`), or the `clockwork_companion_agency_email_domains` filter — in that order of precedence. Entries may be written with or without the leading `@`, as full addresses, or separated by commas, spaces, or newlines. **Leaving the field empty means no gating at all**, so a fresh install shows the menu to every administrator; that is the new default. Gating is deliberately independent of the white-label on/off switch, since it is an access-control decision rather than a cosmetic one, and the configured support address always counts as an agency domain so an operator can't lock themselves out.

### Changed

- **Client-facing copy and support links follow the active branding.** The Performance, Security, Traffic, Backups, Activity, Uptime, Forms, and Notifications pages previously hard-coded one agency's name and `https://…/support/` and `/contact/` URLs, so a white-labelled install still showed — and linked clients to — a third party. Every one of those now resolves through `WhiteLabel::getAuthorName()` and the new `WhiteLabel::supportLink()` helper, which renders a link when a support destination is configured and plain text when it isn't.
- **Contact-form health checks no longer submit from a hard-coded address.** The synthetic submission now uses the configured support address, falling back to a no-reply on the site's own domain, so a white-labelled site's test mail never reaches someone else's inbox.
- **`CLOCKWORK_SUPPORT_SITE_URL` now defaults to empty** rather than to one specific agency's site. Set it in `wp-config.php` to enable the in-plugin support form; left unset, the form reports that support isn't configured instead of posting to a stranger's endpoint.

### Internal

- Added a PHPUnit harness (`phpunit.xml`, `require-dev`, `autoload-dev`). The `tests/` directory already existed but nothing could run it, so it had gone unverified. The WordPress function stubs in `tests/bootstrap.php` gained `apply_filters`, `is_email`, `home_url`, and `esc_js`.

## 1.33.0 — 2026-09-05

### Added

- **White Label & Agency Branding Customizer with real-time live preview.** Agencies can now completely rebrand the Clockwork Companion plugin from a dedicated `Branding` admin tab (`admin.php?page=clockwork-branding`). Allows customizing the plugin name, author name, author URL, plugin URL, description, sidebar menu label, brand subtitle, custom logo image, and admin color palette. Includes 6 curated 1-click theme presets (Clockwork Classic, Emerald Forest, Royal Indigo, Ocean Midnight, Crimson Amber, Monochrome), synchronized hex/color pickers, WordPress Media Library integration (`wp.media`) for logo uploads, and real-time live preview of the header, tabs, and simulated `plugins.php` table row. White-label metadata filters apply to both standard plugins (`all_plugins`) and must-use plugins (`show_advanced_plugins`).
- **Annual Support & Contribution Callout.** An open, non-blocking annual reminder encouraging agencies to support continued open-source development via PayPal. Clicking "I Donated! ❤️" records a verified contribution timestamp and snoozes the reminder for 365 days (1 full year); a dismiss option snoozes for 90 days. All white-labeling features remain 100% free, unrestricted, and open.

## 1.32.1 — 2026-09-04

### Added

- **Backups page now shows the 90-day off-host Glacier archive, for Pressable care-plan sites.** A new standalone project archives these sites' backups to S3 Glacier Instant Retrieval twice a week, independent of the on-host backups shown above it. Renders as an informational notice ("Also archived off-host for 90 days") plus, when a currently-valid link exists, real "Download latest filesystem/database backup" buttons — direct links straight to S3, no proxying through this plugin or the agency's monitoring app. Absent entirely for any site not enrolled (no false promise). New `offsite_archive` field on the existing `/backups-report` payload, loosely validated like everything else on that endpoint.

## 1.32.0 — 2026-09-04

### Added

- **Two-factor enrollment nudge with a 30-day grace period, manually adjustable per person.** Agency-visible admins (`TwoFactor\EnrollmentNudge` — same visibility gate as the Clockwork menu itself: agency-domain email + `manage_options`) who haven't set up 2FA now see a dismissible admin notice with a day countdown, starting a per-user grace period (stored as an absolute deadline, not a fixed countdown) the first time they're observed without 2FA. Default length is 30 days, filterable (`clockwork_companion_2fa_grace_days`) or overridable via the `CLOCKWORK_2FA_GRACE_DAYS` wp-config constant, mirroring the existing `CLOCKWORK_2FA_DISABLE` rescue hatch. Once the grace period elapses, the notice becomes non-dismissible and wp-admin is redirect-locked to the Login Security page until enrollment completes. The Login Security page's Team Status table gains a "Grace period" column for every eligible teammate — any agency admin can set a specific person's remaining days directly (extend someone who's out, or cut it short) or reset to the default; a per-target nonce keeps one person's form from being replayed against another's account, and the endpoint independently re-checks the *acting* user's own agency + manage_options standing (`EnrollmentNudge::handleSetGrace()` — deliberately separate from `TwoFactorActions`, which only ever acts on the current user). Deliberately scoped to client-invisible accounts only — client admins get 2FA available but not pushed, since the feature isn't even in their sidebar. Does not touch the wp-login.php flow (that stays LoginInterceptor's job for already-enrolled users) — enrollment needs the interactive QR/confirm flow, which only exists inside an authenticated wp-admin session.

## 1.31.11 — 2026-08-29

### Changed

- **Removed the Defensive Mode status line from the Security page.** It only ever showed status (on/off), with no way for anyone — client or ops — to actually act on it; that read as more confusing than useful. The underlying data is still pushed by `clockwork:pressable-security-summary-report` (harmless, kept for a future ops-side trigger), just not rendered. The vulnerability-alerts card on the same page is unaffected.

## 1.31.10 — 2026-08-29

### Fixed

- **Backup history depth and sizes were wrong — Pressable exposes much more than we were pulling.** The endpoint used until now (`/sites/{id}/backups`) only returns a short recent-pairing window; two separate, dedicated endpoints (`/backups/fs`, `/backups/db`) return the real depth (confirmed live on an established site: daily filesystem backups tapering to weekly, going back months) with a real size embedded in each entry. Filesystem and database backups run on independent cadences (daily vs. hourly) — the History section is now two separate tables (Filesystem backups, Database backups) with real per-entry sizes, instead of one merged table forcing them into the same row and showing permanently-empty size columns. SpinupWP sites are unaffected — unchanged single-table rendering.

## 1.31.9 — 2026-08-29

### Fixed

- **Backup history's Database/Files columns always showed "—" on Pressable sites, reading as a failure.** Pressable's `/backups` endpoint has no byte-size data at all, but each row does tell us whether that specific backup point captured a database snapshot and/or a files snapshot (via presence of the two backup IDs) — real signal we were discarding. `history_scope: 'available'` rows now show an "Included" pill per component instead of a permanently-empty size column that looked identical to "this part of the backup failed." SpinupWP sites are unaffected — they still show real byte sizes.

## 1.31.8 — 2026-08-29

### Fixed

- **Backups page misrepresented Pressable's real backup state.** Two issues, both on sites with `history_scope: 'available'` (Pressable): "Next scheduled run" showed "Not scheduled" — flatly contradicting a history table right below it full of real, hourly backups, because Pressable's API has no schedule-config endpoint to report a future run time from. Replaced with "Last backup," computed from the newest history row (a fact we actually have, not a guess). Separately, every history row's Type column showed "Scheduled" — reads as future-tense ("this will happen") next to something that already happened; relabeled to "Automatic" at the source. Also softened the page's top description away from "on a schedule" framing for the same reason. SpinupWP sites are unaffected — this only branches on `history_scope`.

## 1.31.7 — 2026-08-29

### Fixed

- **Traffic page's period-summary view (Pressable) still said "sourced from your server's access logs."** Leftover copy from the daily-chart path — wrong for Pressable, which has no access logs involved at all. Page header, the bottom caption, and the "Visits = unique IPs/day" methodology line (meaningless for host-reported page views) now all branch correctly for the period-summary case. Also added "Last month" as a 5th stat box — Pressable's stats API already returns it, it just wasn't being surfaced.

## 1.31.6 — 2026-08-29

### Added

- **Security page shows Pressable-only vulnerability alerts + Defensive Mode status.** Two signals Pressable's own API exposes with no SpinupWP equivalent: known plugin/theme CVEs (Pressable's own vulnerability feed) and Defensive Mode's current on/off state (an aggressive edge-cache mitigation for traffic spikes/bot attacks). Status-only for Defensive Mode by design — this is an ops-triggered mitigation, not a client-facing toggle; clients see whether it's active, not a switch to flip it themselves. New `/security-summary-report` endpoint, renders nothing on SpinupWP sites (the option is simply never populated there). Also fixed a real pre-existing gap found while building this: `.clockwork-notice--ok`/`--warn` were used on the Backups page but never defined in CSS — added both, matching the existing pill color tokens.

## 1.31.5 — 2026-08-29

### Fixed

- **Backups page no longer overpromises retention for Pressable sites.** Pressable's `/backups` endpoint has no pagination and returns whatever window it returns — observed ~36-38 hours across both pilot sites, nowhere near the 30/90-day figures the care-plan messaging assumed (that framing only ever applied to SpinupWP, where we control the retention window ourselves via Spaces). `BackupsReportRoute` now accepts a `history_scope` field; when it's `"available"` (Pressable), the History card shows "All available history" and a neutral note instead of a day-count promise or a care-plan upsell that Pressable's own API can't back up.

## 1.31.4 — 2026-08-29

### Added

- **Traffic page now handles period-totals-only hosts (Pressable).** SpinupWP sites source Traffic from an SSH-tailed nginx access-log rollup, which Pressable sites structurally cannot provide (no SSH access at all). Pressable's own stats API exposes period totals instead (today/yesterday/this-month/last-12-months), not a daily breakdown. `TrafficReportRoute` now accepts an optional `period_summary` alongside (in place of) `daily`, and `TrafficPage` renders a simplified stat-grid view for it instead of stretching sparse data into a chart that needs day-by-day granularity it doesn't have. SpinupWP sites are unaffected — this only activates when `daily` is empty and `period_summary` is present.

## 1.31.3 — 2026-08-28


## 1.31.2 — 2026-08-28

### Fix

- **`Runner::run()` reported a plugin update as successful even when re-activation failed, letting broken updates through as "complete."** Investigated after reports of random plugin disables across the fleet (WFLS/Contact Form 7 left deactivated on one site, The Events Calendar left with missing files on another). Root cause: `Plugin_Upgrader::upgrade()` succeeding does not mean the plugin is usable afterward — Runner re-activates it separately, and if that `activate_plugin()` call fails (corrupted/incomplete file swap, a fatal on activation, a genuinely missing plugin file), the failure was only appended to `messages`; `ok` stayed `true`. Since `AbstractRunUpdate` in the monitoring app trusts `ok` to decide `STATUS_COMPLETE` vs `STATUS_FAILED`, these updates sailed through nightly runs as successful — no Mattermost alert, no retry, no visibility — while `post-update-verify`'s `verifyPlugins()` explicitly skips slugs no longer in `get_plugins()`, so a fully-missing plugin file could never self-heal either. `Runner::run()` now returns `ok: false` (with a descriptive `error`) whenever a plugin that was active before the upgrade fails to re-activate after it, while still reporting `upgrade_completed: true` so the orchestrator's post-update-verify pass still runs and can repair collateral damage to *other* plugins. Companion-side half of a two-part fix; see the clockwork-monitoring-app changelog for the orchestrator-side defense-in-depth for sites still running older Companion versions.

## 1.31.1 — 2026-08-14

### Fixed

- Notifications page card header now uses the correct `.clockwork-card__head` class, restoring the expected `14px 20px` padding around the "Slack" heading.

## 1.31.0 — 2026-08-14

### Added

- **Client Slack notifications.** A new Notifications page (Clockwork admin → Notifications) lets Clockwork configure a Slack incoming webhook URL per site. When saved, the monitoring app reads the URL from the `/snapshot` endpoint and sends plain-English alerts directly to the client's Slack workspace when a contact form fails or the site goes down. Messages are intentionally generic and direct the client to contact Clockwork for a fix. Clients who have not configured a webhook receive no change in behavior.

## 1.30.4 — 2026-08-13

### Security

- **Support form now requires `manage_options`.** `SupportForm::handleSubmit()` verified a nonce but performed no capability check, and the nonce was localized onto every admin page for every logged-in user. A low-privilege user (e.g. subscriber) could lift the nonce and drive the handler, which proxies to the agency's Gravity Forms endpoint using the shared GF API credentials — an authenticated abuse/spam vector. The handler now rejects non-admins with 403, and the asset/nonce enqueue, dashboard widget, and footer modal are all gated on `current_user_can('manage_options')` so nothing is emitted to lower-privilege users.
- **Unlock hub secrets encrypted at rest.** `UnlockPage` stored every managed site's Companion HMAC secret in plaintext in `wp_options['cw_unlock_sites']` — a single DB dump of the ops hub would leak the whole fleet's secrets. Secrets are now sealed with `sodium_crypto_secretbox` under a key derived from wp-config material (`CLOCKWORK_UNLOCK_KEY` if defined, else the site's `AUTH_KEY`/`SECURE_AUTH_KEY` salts), which lives outside the database. Existing plaintext rows are read transparently and upgraded to ciphertext on the next save. Note: a change to the key material (salt rotation) makes existing ciphertext unreadable — re-import the affected sites (secrets are held authoritatively in Clockwork).
- **Unlock hub rejects non-public target hosts.** Domains are validated at store time (add + import) and again before the signed `DELETE /lockouts` request fires, blocking the proxy from being pointed at `localhost`, link-local, or private-range hosts (bare IPs, `*.local`, `*.internal`, single-label names).
- **2FA enrollment code is now burned.** `UserSettings::confirmEnrollment()` recorded no replay step, so the TOTP code used to confirm enrollment stayed valid for its full window and could be replayed as the first login factor. It now records the winning step (RFC 6238 §5.2). The WFLS migration path (`activateWithSecret()`) also clears stale replay state to avoid locking out a re-enrolling user.

## 1.30.3 — 2026-08-12

`PluginsRoute`: only set `update_available=true` when the transient's `new_version` is strictly greater than the installed version. Stale transients could keep a slug in `response[]` after it was already updated, producing false "1.x → 1.x" entries in the updates queue that would run as no-ops.

## 1.30.2 — 2026-08-12

Merge of 1.29.x 2FA branch (1.29.1–1.29.6) with 1.30.x Elementor branch (1.30.0–1.30.1). No new logic beyond resolving the divergence; both lines of development are fully included.

## 1.29.6 — 2026-07-31

### Added

- **`POST /wp-json/clockwork/v1/two-factor/migrate`** — HMAC-authenticated endpoint that triggers a WFLS → Companion migration for a given `user_id` without requiring the user to click through the admin UI. Intended for monitoring-app-driven fleet migrations.

## 1.29.5 — 2026-07-22

### Change

- **Migrate button shows a loading spinner.** Clicking "Migrate my two-factor setup" now immediately disables the button, shows a spinning circle, and changes the label to "Migrating…" so the page doesn't appear frozen while the migration POST processes.

## 1.29.4 — 2026-07-22

### Security

- **TOTP replay prevention.** `Totp::verify()` now returns `int|false` — the winning step counter on success, false on failure. `LoginInterceptor` records the last accepted step in `_clockwork_2fa_last_step` user meta and passes it as `$minStep` on every subsequent verify call. Any code at or below the already-used step is rejected, closing the 90-second reuse window (RFC 6238 §5.2).
- **Lock out after 5th bad code (not 6th).** After the 5th wrong TOTP or backup code the transient is immediately deleted and the user is bounced back to the login page with the "verification window expired" notice, instead of rendering the challenge form one more time with "0 attempts left." The existing `> MAX_ATTEMPTS` guard (which would have caught request 6) is now defense-in-depth for concurrent races only.

### Change

- **Attempt counter non-atomicity documented.** Added a comment explaining that the get-transient → increment → set-transient sequence is not atomic under Redis/Memcached, and why it's acceptable here (races allow at most ~2× the attempt cap, which is well within brute-force infeasibility for a 6-digit TOTP).

## 1.29.3 — 2026-07-22

### Change

- **Rename "Login Security" tab to "2FA"** to keep the nav compact.

## 1.29.2 — 2026-07-22

### Fix

- **Login Security page cards unstyled.** All four cards were using `cwk-card` (an undefined class), leaving content with no padding, shadow, or radius — most visibly the backup-codes alert card had no spacing between the red left border and the text, and no background tint. Switched to `clockwork-card` + `clockwork-card__body` throughout. Backup codes card gets a `#fef2f2` red tint; WFLS removal card gets a `#f0fdf4` green tint.

## 1.29.1 — 2026-07-22

### Fix

- **Login broken for users migrated from WFLS to Companion 2FA.** Migration was leaving the user's row in `wfls_2fa_secrets` for rollback purposes, but WFLS is still active on the site. WFLS's `authenticate` hook (priority 25) would see that row, try to issue its own 2FA challenge, and produce "An error was encountered while trying to authenticate" — Companion's gate at `PHP_INT_MAX` never ran. Fix: `migrate()` now deletes the user's WFLS row immediately after the secret is safely written to Companion user meta. The underlying binary key is identical in both systems, so the user's authenticator-app entry keeps producing valid codes.

## 1.30.1 — 2026-07-23

### Fix

- **`ElementorCacheGuard` could hang PHP-FPM (504 Gateway Timeout) editing a brand-new Elementor document.** Reproduced live on AEX: opening a never-saved JetEngine listing item (posts 1928/1918) in the Elementor editor times out. Elementor's `get_elements_data()` bootstraps an empty document via `convert_to_elementor()` → `save([])`, which fires `elementor/document/after_save` — the hook our 1.30.0 fix listens on. Rebuilding CSS for that empty document calls `get_elements_data()` again, sees the document still empty (the bootstrap save never persists real `_elementor_data`), and re-enters `convert_to_elementor()` → `save([])` → `after_save` → us again: infinite recursion, confirmed via a captured backtrace. Fixed by skipping the hook entirely when `_elementor_data` is empty (nothing to rebuild CSS for anyway), plus a re-entrancy lock as a second line of defense. Verified against the exact hang, plus a regression check that the original fix still rebuilds CSS and re-purges correctly for real saves.

## 1.30.0 — 2026-07-22

### Added

- **Elementor cache-race fix (`ElementorCacheGuard`).** Elementor deletes a post's compiled CSS mid-save but only regenerates it lazily on the next page load; hosts purge their page cache earlier in that same save request (SpinupWP on `transition_post_status`, WP Engine on `save_post`), so whichever request lands in the gap can get an unstyled page baked into the cache — a years-old upstream Elementor defect (GitHub #27735), not host-specific. Hooking `elementor/document/after_save`, Companion now forces the CSS rebuild synchronously in the save request, then re-purges the page cache (SpinupWP or WP Engine Varnish, whichever is present) only once the CSS is confirmed back on disk. No-op on non-Elementor sites; the callback is additionally guarded with class/method checks and a try/catch against future Elementor internals changes. Replaces the per-site `elementor-cache-race-fix.php` mu-plugin piloted on AEX and xqstaging.
## 1.29.0 — 2026-07-22

### Added

- **"Wordfence Login Security can now be removed" card.** Appears on the Login Security page the moment no existing user's 2FA depends on WFLS anymore (all roles counted, not just admins/editors — deactivating WFLS kills the gate for everyone on it). One click deactivates and deletes the plugin, running its uninstall cleanup; if file deletion fails the plugin is still left safely deactivated. `removeWfls()` refuses while anyone remains unmigrated. While accounts remain, the Team Status card shows how many are left instead. `/two-factor` (and the snapshot block) gain `wfls_unmigrated_total` and `wfls_ready_to_remove` so the monitoring app can show "migrated — remove WFLS" fleet-wide.

## 1.28.0 — 2026-07-22

### Added

- **Login Security admin page (Clockwork → Login Security).** Self-service 2FA enrollment: scan a QR code (rendered locally by a bundled MIT qrcode.js — the secret never leaves the page), confirm with a live code, get one-time backup codes. Enrolled users can regenerate codes or disable. A Team Status card lists every admin/editor and whether they're on Clockwork 2FA, still on Wordfence Login Security, or unprotected. When WFLS is detected, the enrollment card becomes a migration banner — one click ports the existing authenticator-app secret; urgent red styling when WFLS's data is present but the plugin is inactive (those users' gate is already off). Backup codes hand off from the action handler to the page via a 60-second single-read transient, never a URL.
- **`/two-factor` REST endpoint + `two_factor` snapshot block + `two-factor` capability.** Per-admin/editor enrollment state (`clockwork` / `wfls` / `none`), site-level WFLS presence/activity, and the gate-disabled hatch flag — embedded in `/snapshot` so Clockwork's nightly fleet refresh picks it up with zero extra round trips. Feeds the monitoring app's "Two-factor at risk" issue section.

## 1.27.0 — 2026-07-22

### Added

- **Two-factor authentication (TOTP), replacing Wordfence Login Security.** Wordfence is discontinuing the standalone WFLS plugin; Companion now carries the same core capability: RFC 6238 authenticator-app codes (Google Authenticator / Authy / 1Password), hashed single-use backup codes, and a login gate that withholds the auth cookie until a valid code is entered (never a set-then-destroy window). Enrollment is two-phase — the secret only activates after the user proves their app produces a valid code — so self-lockout via an unscanned QR is impossible. Challenge attempts cap at 5 per pending login and failures land in the auth-failures audit table. Fleet rescue hatch: `wp config set CLOCKWORK_2FA_DISABLE true --raw` turns the gate off instantly over SSH. XML-RPC/REST requests bypass the challenge (application passwords keep working; xmlrpc stays blocked at the edge as before).
- **Wordfence Login Security migrator.** Detects WFLS installs (including deactivated-but-data-present ones) and copies a user's TOTP secret into Companion 2FA — the same authenticator-app entry keeps working, no re-scan needed. Schema verified against a live WFLS 1.1.16 install: the secret is a raw 20-byte binary tinyblob, and enrollment-state is row-existence in `wfls_2fa_secrets`. WFLS rows are left untouched for rollback; fresh hashed backup codes are issued instead of porting WFLS's unhashed recovery blob. No admin UI yet — this release is the engine + gate + migrator, deployed to a canary for soak testing; enrollment/migration UI follows.

## 1.26.10 — 2026-07-21

### Fix

- **Activity page "Uptime" tile showed a plain circle instead of an icon.** The tile grid's `typeConfig()` only mapped the `uptime_check` action type, but `UptimePage::ACTION_TYPE` actually logs rows as `uptime_transition`, so those rows fell through to the generic circle icon and an ungainly "Uptime Transition" label. Added the `uptime_transition` mapping (label "Uptime checks", same `pulse` icon) and swapped the `pulse` icon itself for a cleaner heartbeat/waveform glyph.

## 1.26.9 — 2026-07-21

### Changed

- **Admin chrome design pass, per design-team review.** The page background dropped its pale-purple tint in favor of white, and the 4px lime-green rule under the header is gone. The header logo shrunk from 36px to 24px tall. The Activity page's "You're on a care plan" banner switched from a green success card to a light-purple one with a purple icon and dark-grey title text. The month-filter buttons on the Activity page now use the actual brand purple (`--cwk-primary` / `--cwk-primary-dark`) instead of a mismatched indigo, and their hover state is a legible light-purple fill instead of a low-contrast blue tint. The Activity page's stat-count pills and "Run automatically" note also moved from green to purple, matching the icon tiles already on that card.

## 1.26.8 — 2026-07-15

### Changed

- **Traffic page now distinguishes visits from requests.** The hero stat trio (Today / 7d / 30d) and the chart below measure different things — visitors vs total HTTP requests — but nothing said so, and on bot-heavy sites the chart's request bars dwarf the visitor numbers, reading as a contradiction (e.g. one client site: ~2,400 visits/30d vs ~500k requests). The hero card now carries a "Visitors" heading and a one-line definition (de-duplicated by IP, bots and static files excluded), the "Today" box labels its number as visits, and the chart body opens with a note that it counts every request — page views, assets, API calls, and crawlers — so it measures server workload, not people.

## 1.26.7 — 2026-07-15

### Fix

- **Traffic chart date labels past x=1000 no longer jump to the far left.** The SVG `<text>` x-coordinate for date labels was formatted with `number_format($colCenter, 2)`, whose default thousands separator turned `x="1014.80"` into `x="1,014.80"` — which SVG parses as `x="1"`, slamming the label to the left edge. On every 30-day chart the last two date labels (centers ~1015 and ~1165) were affected, so e.g. `07-11` and the final day rendered stacked at the far left instead of on the right. Both the date-label x and the y-tick y now format with an explicit empty thousands separator. (Bar rects were already fine — they used `printf('%.2f')`.) Surfaced on one high-traffic client site, but it affected all sites' charts.

## 1.26.6 — 2026-07-15

### Fix

- **Traffic chart y-axis labels no longer clip on high-traffic sites.** Labels were drawn 6px inside a 32px left gutter, so six-figure ticks ("100.0k", "300.0k" — one high-traffic client site serves ~200k/week) ran off the left edge of the SVG viewBox and rendered as "00.0k". The gutter is now 56px (right gutter narrowed to 16px to compensate, keeping the plot width about the same), and `shortNumber()` drops the trailing ".0" on round values so ticks read "300k" / "1.5M" instead of "300.0k" / "1.5M" — narrower and cleaner. The dashboard-widget 30-day total uses the same helper, so it benefits too.

## 1.26.5 — 2026-07-15

### Fix

- **`php_in_uploads` accepts comment-only guard stubs.** Following the die()/exit() fix in 1.26.4, a `<?php // Nothing to show here` stub (dropped by the debug-log-manager plugin, seen on a client site) still flagged. `isHarmlessIndexStub()` now also accepts an opening tag followed solely by a single line (`//`, `#`) or block (`/* */`) comment — inert by definition, still under the 60-byte cap, and any statement after the comment still flags.

## 1.26.4 — 2026-07-15

### Fix

- **Malware scanner no longer self-flags stray copies of the Companion.** The signature-scan exclusion matched only `/wp-content/mu-plugins/clockwork-companion/`, so a botched historical install left at `wp-content/plugins/clockwork-companion/` (one client site — flat files with literal backslashes in the names, from a pre-fix tarball) produced 8 shell/eval "findings" that were the scanner reading its own signature list. The exclusion now matches any `/clockwork-companion/` path segment; the `php_in_uploads` check intentionally keeps no such exclusion, so PHP hidden in a same-named uploads directory still flags.
- **`php_in_uploads` accepts bare die()/exit() guard stubs.** `isHarmlessIndexStub()` only recognized empty files and "Silence is golden" comments; a 15-byte `<?php die(); ?>` guard (one client site's `uploads/index.php`) was flagged as "never legitimate". A whole-file-anchored regex now accepts an opening tag followed only by die/exit (optional short string message), still under the 60-byte cap — trailing code of any kind keeps flagging.

## 1.26.3 — 2026-07-14

### Fix

- **Failed GTmetrix scans no longer render on the Performance page.** 1.26.2's engine filter matched failed rows too, so a site whose scan errored (blocked test agent, Lighthouse timeout) showed a client-visible "Failed" hero card — worse than the empty state. `latestPerformanceScanFromEngine()` now requires `ok = 1` and the history filter drops failed rows. Scan failures are Clockwork's ops signal (visible in the monitoring app), not a client-facing result.

## 1.26.2 — 2026-07-14

### Changed

- **Performance page shows GTmetrix scans only.** PSI fallback rows (and pre-cutover PSI-era rows) score under throttled mobile emulation — 30-60 on sites that grade 90+ on GTmetrix desktop — and made healthy sites look broken next to GTmetrix rows. The hero card, dashboard-widget summary, and scan history now filter to `engine=gtmetrix` (new `Repository::latestPerformanceScanFromEngine()`, matching on the details JSON, plus a PHP-side history filter). Sites with no GTmetrix row yet show the "first scan pending" empty state until their weekly rotation night. Raw PSI rows remain in the local table and the monitoring app's database — nothing is deleted. The mixed-engine history footnote (added in 1.26.0) is gone; it's unreachable now.
- **Dropped the page-header intro paragraph** ("Weekly Lighthouse scan via GTmetrix — …"). The care-plan banner right below carries the same message.

## 1.26.1 — 2026-07-14

### Changed

- **Performance page copy says "weekly" instead of "daily at 03:30 UTC".** The monitoring app moved to a weekly-per-site rotation on 2026-07-14 (nightly run at 04:45 UTC scans 1/7th of the fleet) so every scan lands on GTmetrix instead of exhausting the 10-credit daily API budget and falling back to PSI. Header, care-plan banner, upsell banner, and empty-state copy updated to match.

## 1.26.0 — 2026-07-14

### Changed

- **Performance page shows a single "Latest Scan" card instead of the Mobile/Desktop pair.** Only one scan runs per night since the 2026-06-27 GTmetrix cutover, so the Desktop card had been frozen at its last pre-cutover result (weeks stale) while the Mobile card updated daily — reading as two current-but-wildly-different scores. The single card is keyed off the latest `performance_scan` row regardless of target, and its subtitle now names the engine and test conditions (`GTmetrix (desktop Chrome, pinned location)` vs `Google PageSpeed (simulated mobile phone)`), because the monitoring app silently falls back to PSI when GTmetrix fails and the two engines score very differently. The dashboard-widget `summary()` follows the same latest-row lookup instead of latest-mobile.
- **Scan History "Strategy" column replaced with "Engine".** The stored strategy label no longer describes the test (GTmetrix runs desktop Chrome regardless of the strategy the scheduler passes); the engine is what actually determines the score's meaning. Rows without an `engine` key (pre-cutover) render as PageSpeed with their historical strategy. When the visible history mixes engines, a footnote warns that scores are only comparable within one engine.

## 1.25.2 — 2026-07-10

### Fix

- **Backups page now shows the correct care-plan retention banner.** `BackupsReportRoute` stored only a whitelisted subset of the pushed report (`source`, `fetched_at`, `config`, `history`) and dropped `care_plan_enabled` + `retention_days` — so `BackupsPage` rendered the off-plan "30 days, talk to us about a care plan" upsell on every site, including care-plan sites whose history was already filtered to 90 days. The route now stores both fields (plus `schedules`, which Clockwork already pushes, for forward-compat). Requires a fresh `/backups-report` push after upgrading — the banner stays wrong until the next daily 06:30 UTC push or a manual `clockwork:push-companion-backups --site=X`.

## 1.25.1 — 2026-06-30

### Fix

- **Performance page copy updated to credit GTmetrix instead of Google PageSpeed Insights.** The data pipeline became engine-agnostic when the monitoring app cut over to GTmetrix as the primary performance-scan engine on 2026-06-27, but two intro strings on `PerformancePage` still named PSI. Clients reading the page now see accurate attribution + a brief explanation of why pinned-location testing produces less day-over-day noise than the previous PSI-driven scans. The intro also dropped the "mobile + desktop are both shown" line since the scheduler now runs a single nightly scan (GTmetrix doesn't expose mobile device emulation on the current paid tier; if it does later, the line can come back). No data-shape changes — `PerformancePage` was already reading engine-neutral fields out of `wp_clockwork_action_log.details` (performance_score, lcp_ms, fcp_ms, tbt_ms, cls_x1000, page_weight_bytes, si_ms, strategy), so existing rows render unchanged.

## 1.25.0 — 2026-06-30

### Added

- **Dashboard widget stats grid.** The wp-admin "Clockwork Web Dev" dashboard widget now shows a 6-tile grid — uptime, security, backups, performance, traffic, and tasks done this month — instead of just the support button, so a glance at wp-admin shows the site is actively monitored. Each tile links to its full Tools → Clockwork page. Added `summary()` to `UptimePage`, `SecurityPage`, `BackupsPage`, `PerformancePage`, `TrafficPage`, and `ActivityPage` so the widget reuses each page's own status/scoring logic rather than duplicating it — the numbers can never disagree with the full pages.

### Fix

- **Activity page care-plan banner icon** actually renders a party popper now. The previous SVG (added in 1.24.0) used the wrong path data and looked like a paper airplane/rocket.
- **Performance page spacing.** The "opportunities to improve this score" note sat flush against the vitals grid above it; added top margin.

## 1.24.1 — 2026-06-30

### Fix

- **Companion REST endpoints no longer 401 on sites running perfmatters with "Disable REST API" enabled.** The `perfmatters` plugin (a popular performance optimizer) lets site owners disable anonymous REST API access via a `rest_authentication_errors` filter at priority 20. It ships with a hard-coded allowlist (contact-form-7, wordfence, elementor, ws-form, etc.) and exposes the `perfmatters_rest_api_exceptions` filter for additional plugins to register themselves — but Companion wasn't on the list, so Clockwork's HMAC-signed calls were being rejected at WordPress's REST auth layer *before* Companion's per-route permission_callback ran. Symptom: SSO mint fails with "rest_authentication_error", snapshot refreshes silently fail (companion_last_seen_at drifts), every other endpoint 401s. Caught on a client site 2026-06-30 — site had been quietly broken since perfmatters' REST-disable was toggled on. New `ClockworkCompanion\Compat\PerfmattersCompat` class registers via `Plugin::boot()` and unconditionally adds `clockwork` to the `perfmatters_rest_api_exceptions` allowlist. No-op on sites without perfmatters installed.

## 1.24.0 — 2026-06-24

### Added

- **Support form modal.** A "Get Support" button in the admin header opens a modal that proxies submissions to the Clockwork GF form via the Gravity Forms REST API v2 (Basic Auth with Consumer Key + Secret). The form auto-fills the user's name, email, and site URL. Includes billing-acknowledgement checkbox and optional email-updates opt-in.

### Fix

- **Activity page care-plan banner icon** updated to a styled SVG party-popper matching the Clockwork brand icon set.
- **Support form intro text** no longer persists in the modal after a successful send; it is hidden on success and restored when the modal reopens.

## 1.23.0 — 2026-06-22

### Added

- **Bulk import on the Unlock Manager admin page.** Paste the Markdown table from the fleet secrets snapshot (the `| Site | Server | Companion secret |` format) and the page parses domains + 64-char hex secrets in a single submit. Existing entries with a changed secret are updated in place; invalid rows are counted and skipped without aborting the import. Reports added / updated / skipped counts on success. Replaces the per-site one-at-a-time entry flow when bootstrapping a new operator's hub install.

### Fix

- **LLAR unlock now works across every subsite on multisite.** `unlockIp` and `unlockAll` previously only touched the main blog's `limit_login_*` options, leaving locked-out IPs stuck on subsites. The endpoints now iterate every blog via `switch_to_blog()` so per-site option storage is cleared everywhere. Single-site installs are unaffected — they iterate exactly one blog.
- **LLAR "Network/Site Wide" mode lockouts are also cleared.** When LLAR is configured to store lockouts via `update_site_option()` into `wp_sitemeta` (the network-mode storage path), the previous per-blog sweep missed them entirely and the IP stayed locked out network-wide. Post-loop sweep now clears `limit_login_lockouts` / `limit_login_retries` / `limit_login_retries_valid` from `wp_sitemeta` too.
- **Cleared-count on multisite no longer under-reports.** `get_site_option()` could return a stale empty value from the WP object cache after the `switch_to_blog()` loop, making the cleared-count display "0" even when a network-level lockout was successfully removed. Query `$wpdb->sitemeta` directly before the delete so the count reflects what's actually in the DB.

## 1.22.2 — 2026-06-19

### Fix

- **Multisite network-active plugins no longer silently deactivate during plugin upgrades.** The 1.21.3 post-update-verify covered single-site `wp_options.active_plugins`, but on multisite a network-activated plugin (Beaver Builder on a multisite-built design, WPMU DEV plugins, MainWP, etc.) lives in `wp_sitemeta.active_sitewide_plugins` — invisible to `get_option('active_plugins')`. When WordPress's filesystem-swap step during a plugin upgrade temporarily deactivated the network-active plugin, the verifier didn't know it was supposed to be active and never re-activated it. Caught after a client site lost Beaver Builder during an unrelated `bb-theme-builder` upgrade (same shape as another client site a month prior). Three changes:
  - `PluginsRoute` now reads `get_site_option('active_sitewide_plugins')` on multisite and merges those slugs into the `active=true` set in the snapshot. Each plugin row gets a new `network_active` boolean field so downstream code can distinguish per-site vs network activation. Single-site installs always get `network_active=false`.
  - `PostUpdateVerifyRoute` accepts a new `network_active_plugins` array in the request body and runs a parallel verify pass against `active_sitewide_plugins`, re-activating any missing slugs via `activate_plugin($slug, '', true)` (the `$network_wide=true` branch, which writes back to `active_sitewide_plugins`). Emits `network_plugin_reactivated` / `network_plugin_reactivate_failed` repair types so action logs distinguish the two scopes.
  - On the Clockwork side, `AbstractRunUpdate::captureStateBefore` splits the snapshot's active plugins into per-site and network buckets, and `ClockworkCompanionClient::verifyAndRepair` sends both lists. Backward-compatible: pre-1.22.2 Companions ignore the new key; pre-fix snapshots (no `network_active` field) populate an empty list, preserving the pre-fix behavior on those sites until the snapshot refreshes.

## 1.22.1 — 2026-06-16

### Copy + UI polish

- **Admin pages got a consistency pass across Activity, Forms, Performance, Security, Traffic, and Uptime.** Anton's `feature/normalize-action-labels` branch normalized link labels, button copy, empty-state phrasing, and inter-section spacing so the six client-visible pages read like one product instead of six independently-evolved screens. `FormsPage` picks up a richer page subtitle that pulls the value-prop ("we submit it like a real visitor would, verify the email actually leaves your server, alert immediately when a form silently fails") into the header rather than burying it in the off-plan banner — works on care-plan AND off-plan since the framing is "what this feature does," not "what you'd unlock." `SecurityPage` saw the deepest revision (47 insertions / 13 deletions): tightened the malware-scan + Sucuri SiteCheck + core-checksums card copy, fixed link affordances, evened out vertical rhythm against the other admin pages. `PerformancePage` and `TrafficPage` got mirror treatments at smaller scale. `ActivityPage` actually went down 5 net lines — refactor cleanup, not a behavior change.
- **No REST routes touched, no capabilities advertised, no schema migrations.** Purely client-facing presentation.

## 1.22.0 — 2026-06-15

### Features

- **`DELETE /wp-json/clockwork/v1/lockouts` endpoint to clear LLAR lockouts remotely.** `LockoutsRoute::handleDelete()` supports two modes: bare `DELETE /lockouts` clears every active lockout across both LLAR storage locations (the dedicated table AND the `wp_options` row that older LLAR versions use), and `DELETE /lockouts?ip=<addr>` clears a single IP along with its retry counters and log markers. HMAC-signed like every other Companion endpoint, so the agency can spring a customer's IP without needing wp-admin access. New `lockouts-unlock` capability advertised in `/health` so Clockwork can gate the call on Companion ≥ 1.22.0.
- **Agency-side Unlock hub page (opt-in via `CLOCKWORK_UNLOCK_HUB` constant).** When `define('CLOCKWORK_UNLOCK_HUB', true);` is set in `wp-config.php`, Companion adds a `Clockwork → Unlock` submenu page where the agency operator can clear LLAR lockouts on any other Companion-installed site without leaving the dashboard. The page reads its target-site roster from `wp_options` (pre-configured per-site secrets) and fires HMAC-signed `DELETE /lockouts` calls server-side via `wp_remote_request()`. Page, AJAX handler, and menu entry are **only registered when the constant is defined** — client sites with the plugin installed see no UI difference and no new attack surface.

### Internal

- Merged accumulated 1.21.1 → 1.21.6 changes onto the feature branch before integration (ThemesRoute, ThemeUpdateRoute, CoreUpdateRoute, premium-plugin loopback, Forms upsell, backups page tidy-up, custom REST UA).

## 1.21.6 — 2026-06-15

### Fix

- **Backups admin page no longer claims history "isn't shown" on the hosting tier.** Clockwork already pushes 30 days of backup history to off-plan sites (and 90 to care-plan sites) — but the BackupsPage empty-state copy was lying to off-plan clients, telling them "Detailed backup history isn't shown on the hosting-only tier" even when no data had been indexed yet. That message also fired when the actual cause was just "the nightly indexer hasn't run yet," making it look like a feature gate when it was a timing artifact. Empty state is now plan-agnostic: every site sees "Backup history hasn't been indexed yet, your backups are still running" with a small italic addendum for off-plan customers noting that care plan extends retention to 90 days with monthly retention reports. The "Last 30 days" / "Last 90 days" retention pill in the card header is now the canonical place the plan difference is communicated. Also removed the interruptive upsell banner that previously rendered above the table on off-plan sites with data — it duplicated what the retention pill already says and broke the "just show what's available" promise.

## 1.21.5 — 2026-06-15

### Features

- **Forms admin page now upsells the care plan instead of silently no-op'ing.** Off-plan customers used to see the Monitor toggles as fully functional, but the agency-side scheduler never actually tested their submissions — confusing in-product, and a missed sales opportunity. `FormsPage` now reads the care-plan flag (same `Repository::latestCarePlanFlag()` used by Performance / Security / Backups), renders an amber upsell banner at the top explaining what scheduled form testing buys ("we submit it like a real visitor would, verify the email actually leaves your server, ping our team the moment a form starts silently failing"), and keeps the **Detected forms section fully visible** with the toggles styled normally — locked with a small inline "Care plan" pill and a `not-allowed` cursor. The list is the selling point: clients see exactly what they'd get tested. Existing subscriptions (from a previous care-plan period) stay rendered as the "Forms you were monitoring" section with a "Care plan paused" pill on each row; Stop-monitoring still works (cleanup), Test-now is gated. On-plan customers see the existing UX with a confident green confirmation banner above. Defense-in-depth: `FormsAjaxHandlers::subscribe` and `::testNow` refuse with `403 + error: care_plan_required` when off-plan, so a clever admin can't bypass the disabled UI. `unsubscribe` and `redetect` deliberately stay open — let them clean up old subs and continue to demo the detector.

## 1.21.4 — 2026-06-15

### Fix

- **Premium-plugin updates now surface in `/plugins`, `/themes`, and `/snapshot`.** Plugins that ship update info via Crocoblock's Jet Dashboard (Jet Search, Jet Smart Filters, etc.) and similar admin-only update mechanisms gate their initialization on `is_admin()` — true for `/wp-admin/` and `admin-ajax.php` requests, false for plain `/wp-json/` REST. Without admin context, their `pre_set_site_transient_update_plugins` hook never registers and their updates are invisible to Clockwork (and to `wp-cli` for the same reason), even though wp-admin shows them. New `Updates\TransientRefresher` makes a `wp_remote_post()` loopback call to the site's own `admin-ajax.php` (action `clockwork_refresh_updates`, HMAC-signed with the Companion secret over `<action>|<timestamp>`). The admin-ajax request runs through the real admin lifecycle, so premium plugins initialize and their filters fire. The receiving `Admin\UpdatesRefreshAjaxHandler` calls `wp_update_plugins(['source' => 'clockwork-companion-loopback'])` — the non-empty `$extra_stats` array is **required**: it bypasses WP's built-in 60s/12h rate-limit short-circuit that otherwise causes the call to return without firing the filter chain when `last_checked` is recent. Rate-limited at the Companion side to once per 30 min via the transient's own `last_checked` so back-to-back snapshot calls don't loop. Soft-fails on loopback errors. Handler registers on both `wp_ajax_*` and `wp_ajax_nopriv_*` since the loopback has no user session; the HMAC + 60s replay window is the gate.

## 1.21.3 — 2026-06-01

### Features

- **Post-update state verification and repair.** New `POST /wp-json/clockwork/v1/post-update-verify` endpoint. After every successful plugin, theme, or core update Clockwork calls this endpoint with the list of plugins that were active and the theme that was active before the update ran. Companion compares against current WordPress state: any plugin that was active but is no longer gets re-activated via `activate_plugin()`; if the active theme changed it is restored via `switch_theme()`. The response includes a `repairs` array (`[{type, slug, detail}]`) that Clockwork persists to the `plugin_update_jobs` row and surfaces in the action log summary. Best-effort from Clockwork's side — a verify failure never marks the update as failed.
- **New capability advertised: `post-update-verify`.** Clockwork gates the verify call on this capability, so sites with older Companion versions skip it silently.

## 1.21.2 — 2026-06-01

### Fix

- **Multisite theme protection during theme upgrades.** WordPress's `validate_current_theme()` can fire during the filesystem replacement window of a theme upgrade and silently switch a sub-site's active theme to a fallback. `ThemeUpdateRoute` now takes a pre-upgrade snapshot of every sub-site that uses the slug being upgraded (as stylesheet or template), and after the upgrade walks each affected sub-site, flushes the theme cache, and restores the theme if WordPress changed it. The number of sub-sites repaired is returned in the response and included in Clockwork's action log entry.

## 1.20.3 — 2026-05-14

### Fix

- **Core checksum scan tolerates intentionally-stripped disclosure files.** `license.txt`, `readme.html`, and `wp-config-sample.php` are commonly removed for hardening (they leak the WP version). Their absence isn't tampering. Both the wp-cli output parser and the pure-PHP fallback now filter these out of the "missing" tally, so a hardened install reports clean. Also matches the newer wp-cli phrasing `"File doesn't exist:"` alongside the older `"File is missing:"` — without both, a stripped-readme.html site fell through to a generic STATUS_FAILED.

## 1.20.2 — 2026-05-14

### Copy

- **User-facing admin pages now name the brand explicitly ("Clockwork Web Dev") instead of generic "your hosting provider" / "your agency" / "the agency".** Every visible string across Activity, Uptime, Security, Performance, Traffic, Backups, and Forms got the same treatment so the wp-admin chrome promotes the agency consistently. Architectural docblocks and inline comments stay generic — they describe the Companion/Clockwork architecture, not the brand identity.

## 1.20.1 — 2026-05-14

### Fix

- **Traffic chart now fills its container width.** The SVG had `max-width: 720px` which left a large empty band on the right at typical wp-admin column widths. Bumped the intrinsic viewBox width to 1200 (~6:1 aspect) and dropped the max-width cap; the SVG already had `width: 100%; height: auto` so it stretches cleanly to fit. Bars get proportionally wider at larger sizes without distortion.

## 1.20.0 — 2026-05-14

### Features

- **Uniform pagination on Activity and Security admin pages.** Long-running care-plan sites accumulate hundreds of action_log entries and scan history rows; loading them all in one page render was getting heavy and the rendered table was hard to scan. New shared helper `Layout::renderPagination()` emits a consistent prev/next strip with row-range label ("26 – 50 of 312") and clamped page-of-pages controls. Both pages now load 25 rows per page via new repository methods `findInWindowPaged()` / `findByActionTypePaged()` and matching `countInWindow()` / `countByActionType()` for total counts. Activity's per-type breakdown still reads unpaginated so the "X actions performed this month" hero number reflects the full window, not just the visible page.

### Fix

- **Scan history pill respects the `warning` status downgrade.** A scan with only `wp_config_recently_modified` findings is stored as status=`warning` on the agency side, but the Companion's history table was painting it red ("Issues found") because the pill logic short-circuited on `modified_files_count > 0` before checking status. Now the warning branch wins first → yellow "Review" pill, matching the agency dashboard's per-site Security tab.

## 1.19.5 — 2026-05-14

### Fix

- **Lab-mode form tests now bypass CAPTCHA / anti-bot filters.** Forms protected by Cloudflare Turnstile, reCAPTCHA, hCaptcha, or similar were silently failing validation with no field message because the anti-bot plugin globally flips `is_valid=false` via `gform_validation` when no token is present — but an automated test can't produce a real token. In lab mode the strategy now sweeps `gform_validation`, `gform_pre_validation`, and `gform_entry_is_spam` for callbacks whose name contains `turnstile`/`captcha`/`recaptcha`/`hcaptcha`, detaches them around the submit, and reattaches them in a `finally`. Live mode runs untouched — an operator running a live test against a CAPTCHA-protected form still sees the rejection and can decide whether to disable CAPTCHA or stop monitoring that form.

## 1.19.4 — 2026-05-14

### Fix

- **Read per-field validation messages from BOTH places Gravity Forms stores them.** Some GF versions/hooks only populate `$result['form']['fields'][i]['validation_message']` (when `failed_validation` is true) and leave `$result['validation_messages']` empty. The strategy now walks both arrays and dedupes by field id, so a "no field messages" hint only fires when neither path has anything.

## 1.19.3 — 2026-05-14

### Fix

- **Better diagnostic when Gravity Forms validation rejects without per-field messages.** Previously a whole-form rejection (conditional-logic miss, anti-spam, page-routing mismatch) surfaced as the bare string `Gravity validation rejected:` with no detail. Now the strategy falls back to a hint string including the result keys, page numbers, and the names of the inputs we submitted, so the operator can see what GF was looking at when it bailed.

## 1.19.2 — 2026-05-14

### Fix

- **Hotfix for 1.19.1's TypeError on choice-based Gravity Forms fields.** `firstRealChoice()` typed `$field` as `array`, but Gravity Forms enumerates fields as `GF_Field_*` ArrayAccess objects — the strict hint refused them and threw `TypeError: Argument #1 ($field) must be of type array, GF_Field_Checkbox given`, producing the WP "critical error" / HTTP 500 that the agency dashboard surfaced as a stuck "Testing…" button. Loosened the hint to `mixed`; ArrayAccess `$field['choices']` already worked for both shapes.

## 1.19.1 — 2026-05-14

### Fix

- **Gravity Forms tests now handle every field type, not just text/email/textarea/checkbox.** Forms with required `select`, `radio`, `multiselect`, `date`, `time`, `phone`, `website`, `number`, or `address` fields previously failed validation with messages like *"Invalid selection. Please select from the available choices."* — the strategy was falling through to the `default` branch and submitting the literal name string. New behaviour: choice fields (`select`/`radio`/`multiselect`/`checkbox`) read the form's `choices` array and submit the first non-placeholder real value; format-validated fields (`date`/`time`/`phone`/`website`/`number`) submit a format-compliant placeholder; composite `address` fills the documented composite keys; non-input field types (`hidden`/`fileupload`/`section`/`html`/`page`/`captcha`) are skipped instead of getting a junk value.

## 1.19.0 — 2026-05-13

### Features

- **Client self-service Forms tab.** Local wp-admin users can now subscribe forms to recurring testing directly inside Companion — no agency-side dashboard access needed. The Forms tab now shows two sections: "Forms detected on this site" (list of every form the active plugin reports, with a Monitor toggle per row) and "Forms you're monitoring" (subscribed forms with Test-now button + last-run status). Hard cap of 3 monitored forms, enforced both client-side (toggle disables) and server-side (`SubscriptionsService::subscribe()`). All AJAX paths gated on `manage_options` + nonce; the agency's HMAC paths are unchanged.
- **New REST endpoint `/wp-json/clockwork/v1/form-subscriptions`** (HMAC-protected). Returns the local admin's subscriptions list; Clockwork's nightly `clockwork:sync-companion-form-subscriptions` pulls and reconciles into the agency-side `contact_form_tests` table with provenance `client`.
- **`DetectedFormsCache`** caches `PluginRegistry` enumeration in a wp_option with a 24h TTL, so the Forms tab renders instantly. "Re-detect now" button forces a refresh.
- **New capability advertised: `form-subscriptions`.** Lets Clockwork detect which sites support the self-service flow.

### Notes

- Existing agency-driven tests are unaffected — `contact_form_tests` rows with `created_by=agency` are managed entirely from the dashboard. Client subscriptions live alongside as `created_by=client`; the sync command only touches the latter.
- Test-now from the wp-admin UI runs the local `Tester` directly (no HTTP roundtrip to the agency) and persists the result via `FormsPage::recordResult()` — same code path that the agency-initiated tests use.

## 1.18.0 — 2026-05-13

### Features

- **Forms admin page.** New tab between Traffic and Backups. Renders one card per contact form Clockwork has tested against this site (status pill, last run, mail outcome, error if failing). Failing forms float to the top. Empty state explains the gap when no tests have run yet. Backed by `wp_options['clockwork_companion_form_test_results']`, written as a side effect of the existing `/test-contact-form` endpoint — no new push channel.

### Fix

- **Traffic chart now always renders the full 30-day window.** The previous auto-crop produced 6 absurdly wide bars on newly-onboarded sites with limited rollup history, which read as "30 days lumped together." New behaviour: walk today-29 → today, look each date up in the pushed rows, render empty slots for dates without data. Bar width is `plot_width / 30 * 0.7` — narrow and consistent regardless of how many days of history exist. The "tracking started YYYY-MM-DD" subhead is preserved for new sites where data starts inside the window.

## 1.17.2 — 2026-05-11

### Fix

- **Remote sampler toggle now actually persists when the option row is absent.** `Sampler::setEnabled(false)` on a fresh-from-1.17.0 install was a no-op: WP's `update_option` short-circuits when the new value equals the old, and `get_option` on a missing row returns the caller-supplied default (`false` in our case) — making the toggle indistinguishable from "no change." Switched the flag's storage from bool to the string sentinels `'enabled'`/`'disabled'`, which have no such collision with the missing-row default. Only 1.17.1 (canary-only) was affected; no fleet sites ran the buggy version.

## 1.17.1 — 2026-05-11

### Features

- **Remote sampler toggle.** New HMAC-gated `POST /wp-json/clockwork/v1/resource-sampler-config` with body `{ "enabled": true|false }` flips `wp_options['clockwork_companion_resource_sampler_enabled']`. When disabled, `Sampler::register()` short-circuits before adding the `shutdown` hook — zero per-request overhead. Takes effect on the next request.
- **New capability advertised: `resource-sampler-toggle`.** Lets Clockwork detect which sites support the remote toggle (vs 1.17.0 sites that have the sampler but no toggle endpoint).

### Notes

- Default state is enabled — 1.17.0 → 1.17.1 in-place upgrades keep sampling without any explicit toggle.
- The toggle is observed at sampler registration time (per request), so flipping it takes effect on the first request AFTER the POST completes.

## 1.17.0 — 2026-05-11

### Features

- **Per-request resource sampler.** New `Resource\Sampler` hooks `shutdown` and writes the request's `getrusage()` user+system CPU microseconds, wall time, and `memory_get_peak_usage(true)` into a new `wp_clockwork_resource_hourly` bucket. Single UPSERT per request — one row per hour per site. 90-day retention with lazy prune.
- **New REST route `GET /wp-json/clockwork/v1/resource-report?since=<iso8601>&limit=<int>`** returns hourly buckets ≥ the cursor. HMAC-gated like every other route. Clockwork's ingest loop pulls this every 15 min to feed the per-site CPU leaderboard on `/capacity`.
- **New capability advertised: `resource-sampler`.** Existing snapshot/health refresh will pick it up on next pull; Clockwork's pull loop gates on this capability so older sites are skipped cleanly.

### Coverage notes

- PHP CPU only — MySQL, nginx, Redis, etc. are not captured. Sites that are DB-bound rank lower than they should on the leaderboard; cross-reference per-server metrics for the fuller picture.
- CLI invocations are skipped unless `DOING_CRON` is true. One-off ops scripts don't pollute the rollup; WP-Cron runs (including DISABLE_WP_CRON + system-cron setups) are kept.

## 1.16.9 — 2026-05-10

### Security

- **`HmacVerifier::clientIp()` now validates the source IP** with `filter_var(..., FILTER_VALIDATE_IP)` before returning it. A garbage value (from any upstream that ever populates `REMOTE_ADDR` from an untrusted forwarded header) now becomes the literal `'unknown'` instead of being written verbatim into the auth-failure audit table.
- **New opt-in constant `CLOCKWORK_COMPANION_TRUST_PROXY`** lets `clientIp()` read the real client IP from `CF-Connecting-IP` (preferred) or `X-Forwarded-For` (leftmost entry) when defined in `wp-config.php`. Required on CDN/proxy-fronted sites — without it, the per-IP rate limiter degrades to one shared bucket for the entire internet, and the audit table records edge IPs instead of attacker IPs. Opt-in by design: trusting forwarded headers when no real proxy is in front lets a direct attacker spoof their bucket key. See README "Configuration constants".

### Notes for operators

- Both fixes are backwards compatible. Sites without the new constant behave exactly as 1.16.8 did.
- For Clockwork-managed care-plan sites: `clockwork:ensure-companion-trust-proxy` idempotently injects the constant into `wp-config.php` and runs nightly.
