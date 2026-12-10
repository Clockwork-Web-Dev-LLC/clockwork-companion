<?php

namespace ClockworkCompanion;

use ClockworkCompanion\AbuseDetector\Detector as AbuseDetector;
use ClockworkCompanion\AbuseDetector\Schema as AbuseDetectorSchema;
use ClockworkCompanion\AbuseDetector\Store as AbuseDetectorStore;
use ClockworkCompanion\ActionLog\Schema as ActionLogSchema;
use ClockworkCompanion\Admin\Actions\ClearAbuseFlagAction;
use ClockworkCompanion\Admin\Actions\RunSecurityScanAction;
use ClockworkCompanion\Admin\DashboardWidget;
use ClockworkCompanion\Admin\FormsAjaxHandlers;
use ClockworkCompanion\Admin\Menu;
use ClockworkCompanion\Admin\UpdatesRefreshAjaxHandler;
use ClockworkCompanion\AuthAudit\Schema as AuthAuditSchema;
use ClockworkCompanion\Rest\ActionLogAppendRoute;
use ClockworkCompanion\Rest\AdminsRoute;
use ClockworkCompanion\Rest\BackupsReportRoute;
use ClockworkCompanion\Rest\BrandingRoute;
use ClockworkCompanion\Rest\CommentsSummaryRoute;
use ClockworkCompanion\Rest\CronRoute;
use ClockworkCompanion\Rest\DetectRoute;
use ClockworkCompanion\Rest\FormSubscriptionsRoute;
use ClockworkCompanion\Rest\PostUpdateVerifyRoute;
use ClockworkCompanion\Rest\HealthRoute;
use ClockworkCompanion\Rest\LockoutsRoute;
use ClockworkCompanion\Rest\MalwareScanRoute;
use ClockworkCompanion\Rest\CoreUpdateRoute;
use ClockworkCompanion\Rest\TranslationsUpdateRoute;
use ClockworkCompanion\Rest\DatabaseRoute;
use ClockworkCompanion\Rest\PluginLifecycleRoute;
use ClockworkCompanion\Rest\DebugLogRoute;
use ClockworkCompanion\Rest\EnvironmentRoute;
use ClockworkCompanion\Rest\PluginsRoute;
use ClockworkCompanion\Rest\PluginUpdateRoute;
use ClockworkCompanion\Rest\ThemesRoute;
use ClockworkCompanion\Rest\ThemeUpdateRoute;
use ClockworkCompanion\Rest\ResourceReportRoute;
use ClockworkCompanion\Rest\ResourceSamplerConfigRoute;
use ClockworkCompanion\Rest\SecretRotateRoute;
use ClockworkCompanion\Rest\SnapshotRoute;
use ClockworkCompanion\Rest\SsoRoute;
use ClockworkCompanion\Rest\TestContactFormRoute;
use ClockworkCompanion\Rest\TrafficReportRoute;
use ClockworkCompanion\Rest\WordfenceBlocksRoute;
use ClockworkCompanion\Resource\Sampler as ResourceSampler;
use ClockworkCompanion\Resource\Schema as ResourceSchema;
use ClockworkCompanion\Sso\Interceptor as SsoInterceptor;
use ClockworkCompanion\TwoFactor\EnrollmentNudge as TwoFactorEnrollmentNudge;
use ClockworkCompanion\TwoFactor\LoginInterceptor as TwoFactorLoginInterceptor;
use ClockworkCompanion\WhiteLabel\WhiteLabel;

class Plugin
{
    public const CAPABILITIES = [
        'contact-form-test',
        'lockouts',
        'wordfence-blocks',
        'plugins',
        'admins',
        'wp-cron',
        'comments-summary',
        'snapshot',
        'backups-report',
        'admin-ui',
        'sso',
        'updates',
        'action-log',
        // Companion can run security scans locally (Sucuri SiteCheck via the
        // public API; core checksums via wp-cli or pure-PHP file hashing).
        // Clockwork's scheduled scans still drive the recurring deliverable;
        // this advertises that the wp-admin Security page also has functional
        // Run buttons.
        'security-scans',
        // In-WP malware probe (PHP-in-uploads, obfuscated-eval signatures,
        // recently-touched wp-config). Bypasses Cloudflare so Clockwork can
        // get real signal on CF-fronted sites where Sucuri SiteCheck 403s.
        'malware-scan',
        // Secret rotation endpoint (1.14.3+).
        'secret-rotate',
        // Auth-failure audit log surfaced on Tools → Clockwork → Security (1.14.4+).
        'auth-audit',
        // Daily 30-day traffic report surfaced on Tools → Clockwork → Traffic
        // (1.16.0+). Push-only; agency rolls up nginx access logs and ships
        // a digest each night.
        'traffic-report',
        // Per-request CPU + memory sampler with hourly rollups (1.17.0+).
        // Clockwork pulls /resource-report every 15 min to feed the per-site
        // CPU leaderboard on /capacity.
        'resource-sampler',
        // Remote toggle for the sampler (1.17.1+). Clockwork's Pause button
        // POSTs to /resource-sampler-config to flip a wp_option, after which
        // Sampler::register() short-circuits — zero per-request overhead.
        'resource-sampler-toggle',
        // Client-self-service form-test subscriptions (1.19.0+). Local admin
        // picks forms to monitor in the wp-admin Forms tab; Clockwork pulls
        // the list daily via /form-subscriptions and reconciles into the
        // agency-side contact_form_tests table.
        'form-subscriptions',
        // Unlock LLAR lockouts via DELETE /lockouts (1.20.0+).
        // Clockwork can clear all lockouts or a specific IP without WP admin access.
        'lockouts-unlock',
        // Native login lockouts (Gatekeeper), replacing Limit Login Attempts
        // Reloaded. Clockwork pushes the policy to /gatekeeper-settings and
        // only does so, and only treats the site as protected, when this is
        // advertised. /lockouts lists and clears Gatekeeper's lockouts too.
        'gatekeeper',
        // Post-update state verification (1.21.3+). After every successful
        // update Clockwork calls /post-update-verify with the pre-update
        // active-plugin list + active theme. Companion re-activates any plugin
        // that went inactive and restores the theme if it changed, then
        // returns a repairs list that Clockwork persists to plugin_update_jobs.
        'post-update-verify',
        // TOTP two-factor auth (1.28.0+): login gate, enrollment UI, WFLS
        // migrator, and the /two-factor status endpoint (also embedded in
        // /snapshot as two_factor). Replaces the discontinued Wordfence
        // Login Security plugin.
        'two-factor',
        'white-label',
        'comments-moderation',
        'maintenance-mode',
        'code-snippets',
        'cache-flush',
        'backup-create',
        'connection-key',
        'backup-restore', // 1.37.0
        'database-optimize',
        'plugin-lifecycle',
        'debug-log',
        'environment',
        'update-exceptions',
        'client-notifications',
        // Per-user REST abuse detector (1.38.0): flags a logged-in user who
        // trips a high-error-rate or endpoint-scanning threshold and fires
        // clockwork_companion_user_flagged_abusive for site-specific code to
        // act on. /abuse-detector-settings pushes policy; /abuse-flags lists
        // and clears flags.
        'abuse-detector',
    ];

    public function boot(): void
    {
        (new WhiteLabel())->boot();
        // Secret + table schemas, checked through one autoloaded record.
        \ClockworkCompanion\Updates\InstallState::ensure([
            ActionLogSchema::class,
            AuthAuditSchema::class,
            ResourceSchema::class,
            \ClockworkCompanion\Gatekeeper\Schema::class,
            AbuseDetectorSchema::class,
        ]);

        // Login lockouts. The prune is scheduled even while Gatekeeper is off
        // so rows from an earlier enable still age out; Gate::register() is a
        // no-op until Clockwork has pushed `enabled: true`.
        \ClockworkCompanion\Gatekeeper\Store::maybeSchedulePrune();
        register_deactivation_hook(CLOCKWORK_COMPANION_FILE, [\ClockworkCompanion\Gatekeeper\Store::class, 'unschedulePrune']);
        \ClockworkCompanion\Gatekeeper\Gate::register();

        // REST abuse detector. Same enable-gated pattern as Gatekeeper above:
        // the prune runs regardless so old counters age out, but observe()
        // is a no-op until Clockwork has pushed `enabled: true`.
        AbuseDetectorStore::maybeSchedulePrune();
        register_deactivation_hook(CLOCKWORK_COMPANION_FILE, [AbuseDetectorStore::class, 'unschedulePrune']);
        AbuseDetector::register();

        // Third-party plugin compatibility shims — run before route registration
        // so any filters they install are live by the time WordPress's REST
        // auth layer runs. Each shim is unconditional + no-ops cleanly on
        // sites that don't have the targeted plugin active.
        \ClockworkCompanion\Compat\PerfmattersCompat::register();
        \ClockworkCompanion\Compat\ElementorCacheGuard::register();
        \ClockworkCompanion\Compat\WpForceLoginCompat::register();
        \ClockworkCompanion\Maintenance\MaintenanceGuard::register();
        \ClockworkCompanion\Updates\SelfUpdater::register();

        // Register the per-request CPU/memory sampler IMMEDIATELY (not on a
        // hook). The sampler snapshots getrusage() at construction time and
        // hooks shutdown internally, so the earlier this runs, the more of
        // the request lifecycle it captures.
        (new ResourceSampler())->register();

        // No-store headers on every response from our REST namespace.
        \ClockworkCompanion\Rest\NoStoreHeaders::register();

        add_action('rest_api_init', function (): void {
            (new HealthRoute())->register();
            (new DetectRoute())->register();
            (new TestContactFormRoute())->register();
            (new LockoutsRoute())->register();
            (new \ClockworkCompanion\Rest\GatekeeperSettingsRoute())->register();
            (new WordfenceBlocksRoute())->register();
            (new PluginsRoute())->register();
            (new ThemesRoute())->register();
            (new PluginUpdateRoute())->register();
            (new ThemeUpdateRoute())->register();
            (new CoreUpdateRoute())->register();
            (new TranslationsUpdateRoute())->register();
            (new AdminsRoute())->register();
            (new CronRoute())->register();
            (new CommentsSummaryRoute())->register();
            (new SnapshotRoute())->register();
            (new BackupsReportRoute())->register();
            (new \ClockworkCompanion\Rest\SecuritySummaryReportRoute())->register();
            (new SsoRoute())->register();
            (new ActionLogAppendRoute())->register();
            (new SecretRotateRoute())->register();
            (new MalwareScanRoute())->register();
            (new TrafficReportRoute())->register();
            (new ResourceReportRoute())->register();
            (new ResourceSamplerConfigRoute())->register();
            (new FormSubscriptionsRoute())->register();
            (new PostUpdateVerifyRoute())->register();
            (new \ClockworkCompanion\Rest\TwoFactorStatusRoute())->register();
            (new \ClockworkCompanion\Rest\TwoFactorMigrateRoute())->register();
            (new BrandingRoute())->register();
            (new \ClockworkCompanion\Rest\CommentsActionRoute())->register();
            (new \ClockworkCompanion\Rest\MaintenanceModeRoute())->register();
            (new \ClockworkCompanion\Rest\CodeSnippetRoute())->register();
            (new \ClockworkCompanion\Rest\CacheFlushRoute())->register();
            (new \ClockworkCompanion\Rest\BackupCreateRoute())->register();
            (new \ClockworkCompanion\Rest\BackupRestoreRoute())->register();
            (new DatabaseRoute())->register();
            (new PluginLifecycleRoute())->register();
            (new DebugLogRoute())->register();
            (new EnvironmentRoute())->register();
            (new \ClockworkCompanion\Rest\UpdateExceptionsRoute())->register();
            (new \ClockworkCompanion\Rest\ClientNotificationsRoute())->register();
            (new \ClockworkCompanion\Rest\AbuseDetectorSettingsRoute())->register();
            (new \ClockworkCompanion\Rest\AbuseFlagsRoute())->register();
        });

        // Self-service Forms tab AJAX. Capability + nonce gated; distinct
        // from the HMAC-protected REST routes above (those are for
        // Clockwork; these are for the local wp-admin user).
        (new FormsAjaxHandlers())->register();

        // Loopback admin-ajax handler that refreshes the update_plugins /
        // update_themes transients in a real admin context. Triggered by
        // PluginsRoute / ThemesRoute via wp_remote_post() to make premium
        // plugins (Crocoblock, Elementor Pro, etc.) inject their licensed
        // updates — they gate that injection on admin-context which REST
        // requests don't have. HMAC-signed; not externally invokable.
        (new UpdatesRefreshAjaxHandler())->register();

        // Admin UI — only registers its hooks if we're in wp-admin context.
        // Cheap to call on every request because Menu::register() just adds hooks.
        (new Menu())->register();

        // wp-admin Dashboard status widget + support link.
        (new DashboardWidget())->register();

        // admin-post.php handler for the Security page's "Run scan now" buttons.
        // Nonce + manage_options gated; unrelated to the HMAC REST routes above.
        (new RunSecurityScanAction())->register();

        // admin-post.php handler for the Security page's "Clear flag" button
        // on the REST abuse detector card. Same auth model as the scan action.
        (new ClearAbuseFlagAction())->register();

        // admin-post.php handler for the Login Security page (2FA enroll /
        // confirm / disable / migrate). Current-user-only operations.
        (new \ClockworkCompanion\Admin\Actions\TwoFactorActions())->register();

        // Its cross-user counterpart: the Team Status table's require /
        // stop-requiring / turn-off buttons, acting on ANOTHER user. Gated
        // on the acting user's capability + agency membership, with a
        // per-target nonce. Never enrolls on someone's behalf — "require"
        // enforces, the target still scans their own code.
        (new \ClockworkCompanion\Admin\Actions\TwoFactorAdminActions())->register();

        // SSO interceptor — runs on every front-end request to check for the
        // ?clockwork_sso=<nonce> query param. Bound to `init` priority 1
        // inside register(), so output buffering is still safe.
        (new SsoInterceptor())->register();

        // 2FA login gate — sits at the end of the `authenticate` chain and
        // withholds the auth cookie until a TOTP/backup code verifies.
        // No-op for users without 2FA enabled; rescue hatch via the
        // CLOCKWORK_2FA_DISABLE constant.
        (new TwoFactorLoginInterceptor())->register();

        // Nags agency-visible admins (same gate as the Clockwork menu
        // itself) to set up 2FA, then redirect-locks wp-admin to the
        // Login Security page once their 30-day grace period runs out.
        // No-op for anyone without menu visibility or already enrolled;
        // same CLOCKWORK_2FA_DISABLE rescue hatch as the login gate above.
        (new TwoFactorEnrollmentNudge())->register();
    }
}
