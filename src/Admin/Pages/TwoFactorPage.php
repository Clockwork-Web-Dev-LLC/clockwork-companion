<?php

namespace ClockworkCompanion\Admin\Pages;

use ClockworkCompanion\Admin\Actions\TwoFactorAdminActions;
use ClockworkCompanion\Admin\Layout;
use ClockworkCompanion\Admin\Menu;
use ClockworkCompanion\TwoFactor\EnrollmentNudge;
use ClockworkCompanion\TwoFactor\Totp;
use ClockworkCompanion\TwoFactor\UserSettings;
use ClockworkCompanion\TwoFactor\WflsMigrator;

/**
 * Clockwork → Login Security admin page.
 *
 * Two cards:
 *   1. "Your two-factor authentication" — the CURRENT USER's enrollment.
 *      Renders one of four states: WFLS-migratable (banner), enrolled
 *      (status + manage buttons), mid-enrollment (QR + confirm form), or
 *      not enrolled (set-up button).
 *   2. "Team status" — enrollment roll-call for admins/editors, including
 *      who is still on Wordfence Login Security, plus per-user controls for
 *      an agency admin to require or turn off someone else's 2FA. Exists so
 *      the operator can see at a glance who to nudge before WFLS goes away,
 *      and act on it without a database round-trip.
 *
 *      "Require" does NOT enroll anyone — an admin scanning a QR code on a
 *      teammate's behalf would learn a factor that is supposed to be theirs
 *      alone. It flips EnrollmentNudge's enforcement on for that user, who
 *      then enrolls themselves. See TwoFactorAdminActions.
 *
 * Backup codes are displayed exactly once. Action handlers can't put them
 * in the redirect URL (query strings leak into server logs and browser
 * history), so TwoFactorActions stashes them in a 60-second transient
 * keyed by a random token and passes only the token; this page redeems
 * and deletes it on first render.
 *
 * QR rendering happens client-side (bundled qrcode.js, no external
 * requests) from the otpauth:// URI — the secret never travels anywhere
 * except this authenticated page load.
 */
class TwoFactorPage
{
    public const SLUG = 'clockwork-two-factor';

    public const CODES_TRANSIENT_PREFIX = 'clockwork_2fa_codes_';

    /**
     * Capability the page is REGISTERED with — deliberately lower than the
     * rest of the Clockwork menu's manage_options.
     *
     * Every other Clockwork page shows site-wide operational data, so
     * manage_options is right for them. This one is the only place a user
     * can set up their own second factor, and EnrollmentNudge redirect-locks
     * wp-admin to it once someone's grace period expires. An editor an admin
     * has required 2FA of must therefore be able to open it — locking
     * somebody to a door they cannot open is just a brick.
     *
     * Everything on the page that ISN'T about your own account (Team Status,
     * the WFLS removal button) is gated separately on canManageOthers().
     */
    public const SELF_CAPABILITY = 'read';

    public static function render(): void
    {
        Layout::render('two-factor', [self::class, 'renderBody']);
    }

    public static function renderBody(): void
    {
        Layout::pageHeader(
            'Login Security',
            'Two-factor authentication for this site\'s sign-ins — codes from your authenticator app, with backup codes for recovery.'
        );

        if (! empty($_GET['flash'])) {
            printf(
                '<div class="notice notice-success" style="margin:0 0 16px;"><p>%s</p></div>',
                esc_html((string) $_GET['flash'])
            );
        }
        if (! empty($_GET['flash_error'])) {
            printf(
                '<div class="notice notice-error" style="margin:0 0 16px;"><p>%s</p></div>',
                esc_html((string) $_GET['flash_error'])
            );
        }

        self::renderFreshBackupCodes();
        self::renderSelfCard();

        // Site-wide surfaces. A required editor reaches this page under
        // SELF_CAPABILITY; they get their own enrollment card and nothing
        // else. Same for a client administrator on a white-labelled install,
        // who clears manage_options but not the agency check.
        if (! self::canManageOthers()) {
            return;
        }

        self::renderWflsCleanupCard();
        self::renderTeamCard();
    }

    /**
     * Whether the current user may see and act on OTHER people's 2FA here.
     * Same rule TwoFactorAdminActions enforces on the acting user, so the
     * page can't offer a control the handler would refuse.
     */
    public static function canManageOthers(): bool
    {
        return current_user_can(Menu::CAPABILITY) && Menu::currentUserIsAgency();
    }

    /**
     * One-time backup code reveal. The token arrives via redirect from
     * TwoFactorActions; the transient dies on first read (or after 60s).
     */
    private static function renderFreshBackupCodes(): void
    {
        $token = isset($_GET['codes']) ? (string) $_GET['codes'] : '';
        if (! preg_match('/^[a-f0-9]{32}$/', $token)) {
            return;
        }

        $key = self::CODES_TRANSIENT_PREFIX.$token;
        $stash = get_transient($key);
        delete_transient($key);

        if (! is_array($stash) || (int) ($stash['user_id'] ?? 0) !== get_current_user_id()) {
            return;
        }
        ?>
        <div class="clockwork-card" style="border-left: 4px solid #d63638; margin-bottom: 16px;">
            <div class="clockwork-card__body" style="background:#fef2f2;">
                <h2 style="margin-top:0;">Your backup codes — save these now</h2>
                <p>Each code works once, and this is the <strong>only time they will be shown</strong>.
                   Store them somewhere safe (password manager, printed copy). If you lose your
                   phone, a backup code is how you get back in.</p>
                <div style="display:grid;grid-template-columns:repeat(4,max-content);gap:8px 32px;font-family:monospace;font-size:15px;padding:12px 0 0;">
                    <?php foreach ((array) $stash['codes'] as $code) : ?>
                        <span><?php echo esc_html((string) $code); ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php
    }

    private static function renderSelfCard(): void
    {
        $userId = get_current_user_id();
        $user = wp_get_current_user();
        ?>
        <div class="clockwork-card" style="margin-bottom: 16px;">
            <div class="clockwork-card__body">
            <h2 style="margin-top:0;">Your two-factor authentication</h2>
            <?php
            if (UserSettings::isEnabled($userId)) {
                self::renderEnrolledState($userId);
            } elseif (WflsMigrator::hasMigratable($userId)) {
                self::renderMigrationBanner($userId);
            } elseif (UserSettings::pendingSecret($userId) !== '') {
                self::renderConfirmState($userId, $user->user_login);
            } else {
                self::renderNotEnrolledState();
            }
            ?>
            </div>
        </div>
        <?php
    }

    private static function renderEnrolledState(int $userId): void
    {
        $remaining = UserSettings::backupCodesRemaining($userId);
        ?>
        <p>
            <span style="display:inline-block;padding:2px 10px;border-radius:10px;background:#edfaef;color:#00753d;font-weight:600;font-size:12px;">Enabled</span>
            &nbsp;Sign-ins to your account require a code from your authenticator app.
        </p>
        <p style="color:#50575e;">Backup codes remaining: <strong><?php echo (int) $remaining; ?></strong>
            <?php if ($remaining <= 2) : ?>
                <span style="color:#d63638;">— running low, regenerate a fresh set.</span>
            <?php endif; ?>
        </p>
        <div style="display:flex;gap:8px;">
            <?php self::actionForm('regenerate', 'Regenerate backup codes', 'button', '', '', true); ?>
            <?php self::actionForm('disable', 'Disable two-factor', 'button', 'Disable two-factor authentication for your account? Your next sign-in will only need your password.', '', true); ?>
        </div>
        <?php
    }

    private static function renderMigrationBanner(int $userId): void
    {
        $builtIn = WflsMigrator::isBuiltInActive();
        $wflsActive = WflsMigrator::isWflsActive();
        ?>
        <style>
            @keyframes cwk-spin { to { transform: rotate(360deg); } }
            .cwk-btn-loading { cursor: default !important; }
            .cwk-btn-loading::before {
                content: "";
                display: inline-block;
                width: 11px;
                height: 11px;
                border: 2px solid rgba(255,255,255,.35);
                border-top-color: #fff;
                border-radius: 50%;
                animation: cwk-spin .75s linear infinite;
                margin-right: 7px;
                vertical-align: middle;
            }
        </style>
        <?php if ($builtIn) : ?>
            <div style="border-left:4px solid #00753d;background:#f0fdf4;padding:12px 16px;margin-bottom:12px;">
                <p style="margin:0 0 6px;"><strong>Wordfence is protecting this account with two-factor.</strong></p>
                <p style="margin:0;">There's nothing you need to do. You can manage your setup in Wordfence → Login Security.</p>
            </div>
            <p style="color:#50575e;">If you'd rather use Clockwork for two-factor, you can move your setup here. The entry
               already in your authenticator app keeps working, and you'll get a fresh set of backup codes.</p>
        <?php elseif ($wflsActive) : ?>
            <div style="border-left:4px solid #dba617;background:#fcf9e8;padding:12px 16px;margin-bottom:12px;">
                <p style="margin:0 0 6px;"><strong>Wordfence Login Security is protecting this account today</strong> — but Wordfence is discontinuing that plugin.</p>
                <p style="margin:0;">Migrate your setup to Clockwork now: the entry already in your authenticator app
                   keeps working, nothing to re-scan. You'll get a fresh set of backup codes.
                   Wordfence Login Security stays active until every account has migrated —
                   until then both prompts may appear at sign-in.</p>
            </div>
        <?php else : ?>
            <div style="border-left:4px solid #d63638;background:#fcf0f1;padding:12px 16px;margin-bottom:12px;">
                <p style="margin:0 0 6px;"><strong>Wordfence is no longer asking for your two-factor code at sign-in.</strong></p>
                <p style="margin:0;">Your setup is still in the database — migrate it now and the entry already in
                   your authenticator app starts protecting your sign-ins again immediately.</p>
            </div>
        <?php endif; ?>
        <?php
        if ($builtIn) {
            // No "from scratch" link: it would leave the Wordfence setup in
            // place too, and sign-in would ask for two codes.
            self::actionForm('migrate', 'Move my setup to Clockwork', 'button', '', 'Moving…');

            return;
        }

        self::actionForm('migrate', 'Migrate my two-factor setup', 'button button-primary', '', 'Migrating…');
        ?>
        <p style="color:#787c82;font-size:12px;margin-top:10px;">
            Prefer a clean start? <?php self::actionLink('begin', 'Set up from scratch instead'); ?> — you'll scan a new QR code.
        </p>
        <?php
    }

    private static function renderConfirmState(int $userId, string $login): void
    {
        $secret = UserSettings::pendingSecret($userId);
        $issuer = wp_parse_url(home_url(), PHP_URL_HOST) ?: 'WordPress';
        $uri = Totp::provisioningUri($secret, $login, (string) $issuer);
        ?>
        <p><strong>Step 1.</strong> Scan this QR code with your authenticator app
           (Google Authenticator, Authy, 1Password…).</p>
        <div id="cwk-2fa-qr" style="margin:8px 0;"></div>
        <p style="color:#787c82;font-size:12px;">Can't scan? Enter this key manually:
            <code style="user-select:all;"><?php echo esc_html(trim(chunk_split($secret, 4, ' '))); ?></code>
        </p>
        <p><strong>Step 2.</strong> Enter the 6-digit code your app shows, to prove the pairing worked.
           Two-factor only switches on after this step.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:8px;align-items:center;">
            <input type="hidden" name="action" value="<?php echo esc_attr(\ClockworkCompanion\Admin\Actions\TwoFactorActions::ACTION_HOOK); ?>">
            <input type="hidden" name="op" value="confirm">
            <?php wp_nonce_field(\ClockworkCompanion\Admin\Actions\TwoFactorActions::NONCE_ACTION); ?>
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9\s]*"
                   style="width:120px;font-size:18px;letter-spacing:3px;text-align:center;" required autofocus>
            <button type="submit" class="button button-primary">Verify &amp; enable</button>
        </form>
        <p style="color:#787c82;font-size:12px;margin-top:10px;">
            Changed your mind? <?php self::actionLink('cancel', 'Cancel setup'); ?>
        </p>
        <script>
            (function () {
                var qr = qrcode(0, 'M');
                qr.addData(<?php echo wp_json_encode($uri); ?>);
                qr.make();
                document.getElementById('cwk-2fa-qr').innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2 });
            })();
        </script>
        <?php
    }

    private static function renderNotEnrolledState(): void
    {
        $userId = get_current_user_id();
        ?>
        <p>
            <span style="display:inline-block;padding:2px 10px;border-radius:10px;background:#f0f0f1;color:#50575e;font-weight:600;font-size:12px;">Not set up</span>
            &nbsp;Your account signs in with a password only.
        </p>
        <p style="color:#50575e;">Two-factor authentication adds a 6-digit code from your phone to every
           sign-in, so a stolen password alone can't get in.</p>
        <?php self::actionForm('begin', 'Set up two-factor authentication', 'button button-primary'); ?>
        <?php if (EnrollmentNudge::daysLeftFor($userId) <= 0) : ?>
            <p style="margin-top:12px;font-size:12px;color:#787c82;">
                Not ready right now? <?php echo EnrollmentNudge::dismissLink('Remind me tomorrow'); ?> — you can browse wp-admin for the next 24 hours.
            </p>
        <?php endif; ?>
        <?php
    }

    /**
     * Shown only when the WFLS plugin is still installed but no existing
     * user's 2FA depends on it anymore — every setup either migrated or
     * was never there. That's the moment removing it is pure win: it's
     * deprecated, and a second authenticate-chain gate is one more thing
     * to reason about.
     */
    private static function renderWflsCleanupCard(): void
    {
        if (! WflsMigrator::readyToRemove()) {
            return;
        }
        ?>
        <div class="clockwork-card" style="border-left:4px solid #00753d;margin-bottom:16px;">
            <div class="clockwork-card__body" style="background:#f0fdf4;">
                <h2 style="margin-top:0;">Wordfence Login Security can now be removed</h2>
                <p style="color:#50575e;">Every account that had two-factor in Wordfence Login Security has been
                   migrated to Clockwork — nothing depends on it anymore. Wordfence is discontinuing the plugin,
                   so this is the moment to remove it<?php echo WflsMigrator::isWflsActive() ? '' : ' (it is already deactivated; only the files remain)'; ?>.</p>
                <?php self::actionForm(
                    'remove_wfls',
                    'Deactivate & remove Wordfence Login Security',
                    'button button-primary',
                    'Remove the Wordfence Login Security plugin? All two-factor setups have been migrated to Clockwork, so no account loses protection. This also runs the plugin\'s uninstall cleanup.'
                ); ?>
            </div>
        </div>
        <?php
    }

    /**
     * Roll-call of accounts that can change content or configuration.
     * Enrollment state per user: Clockwork 2FA / still on WFLS / none.
     */
    private static function renderTeamCard(): void
    {
        $users = get_users([
            'role__in' => UserSettings::TEAM_ROLES,
            'orderby' => 'display_name',
            'fields' => 'all',
        ]);
        ?>
        <div class="clockwork-card">
            <div class="clockwork-card__body">
            <h2 style="margin-top:0;">Team status</h2>
            <p style="color:#50575e;">Administrator and editor accounts on this site, and where each one's two-factor protection stands.
               You can require two-factor on an account that doesn't have it, or turn it off for someone who's locked out.</p>
            <table class="widefat striped" style="max-width:1100px;">
                <thead>
                    <tr><th>User</th><th>Role</th><th>Two-factor</th><th>Grace period</th><th>Manage</th></tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u) : ?>
                    <?php
                    if (UserSettings::isEnabled($u->ID)) {
                        $pill = '<span style="color:#00753d;font-weight:600;">Clockwork 2FA</span>';
                    } elseif (WflsMigrator::hasMigratable($u->ID)) {
                        if (WflsMigrator::isBuiltInActive()) {
                            $pill = '<span style="color:#00753d;font-weight:600;">Wordfence 2FA</span>';
                        } elseif (WflsMigrator::isWflsActive()) {
                            $pill = '<span style="color:#996800;font-weight:600;">Wordfence (needs migration)</span>';
                        } else {
                            $pill = '<span style="color:#d63638;font-weight:600;">Wordfence — gate is OFF, migrate now</span>';
                        }
                    } elseif (EnrollmentNudge::isExplicitlyRequired($u->ID)) {
                        $pill = '<span style="color:#d63638;font-weight:600;">Required — not yet enrolled</span>';
                    } else {
                        $pill = '<span style="color:#787c82;">None</span>';
                    }
                    ?>
                    <tr>
                        <td><?php echo esc_html($u->display_name); ?> <span style="color:#787c82;">(<?php echo esc_html($u->user_login); ?>)</span></td>
                        <td><?php echo esc_html(implode(', ', $u->roles)); ?></td>
                        <td><?php echo wp_kses_post($pill); ?></td>
                        <td><?php self::renderGraceCell($u->ID); ?></td>
                        <td><?php self::renderManageCell($u); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (WflsMigrator::isWflsActive() && ! WflsMigrator::isBuiltInActive() && ! WflsMigrator::readyToRemove()) : ?>
                <p style="color:#787c82;font-size:12px;margin-top:10px;">
                    <?php $remaining = WflsMigrator::remainingUnmigratedCount(); ?>
                    <?php echo (int) $remaining; ?> account<?php echo $remaining === 1 ? '' : 's'; ?> still
                    rely on Wordfence Login Security for two-factor. Once everyone has migrated, a
                    removal button will appear here — deactivating WFLS earlier would silently remove
                    their protection.
                </p>
            <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * "Manage" cell for one Team Status row: the cross-user controls.
     *
     * One button, because at any moment there is exactly one sensible move:
     * an enrolled user can be turned off, a required-but-unenrolled user can
     * be let off the hook, and everyone else can be required. Rendering the
     * inapplicable ops greyed out would only invite clicking them.
     *
     * The row is inert (a dash) whenever TwoFactorAdminActions would refuse
     * the request anyway — your own row included, since your own account is
     * managed from the card at the top of this page. Asking the handler
     * rather than re-deriving the rule here is what stops the button set and
     * the enforcement from drifting apart.
     */
    private static function renderManageCell(\WP_User $user): void
    {
        $targetId = (int) $user->ID;

        if (TwoFactorAdminActions::denialReason($targetId) !== null) {
            echo '<span style="color:#c3c4c7;">—</span>';

            return;
        }

        if (UserSettings::isEnabled($targetId)) {
            self::manageForm($targetId, 'disable', 'Turn off 2FA', 'button button-small', sprintf(
                'Turn off two-factor authentication for %s? Their secret and backup codes are deleted, and their sign-ins will need only a password until they enroll again. This is logged.',
                $user->display_name
            ));

            return;
        }

        if (EnrollmentNudge::isExplicitlyRequired($targetId)) {
            self::manageForm($targetId, 'unrequire', 'Stop requiring', 'button button-small');

            return;
        }

        self::manageForm($targetId, 'require', 'Require 2FA', 'button button-small button-primary', sprintf(
            'Require two-factor for %s? They\'ll get %d day%s to set it up (shown as a reminder in their wp-admin), then wp-admin is locked to this page until they do. They scan their own code — you will not see their secret. You can adjust or skip the grace period from this row afterward.',
            $user->display_name,
            EnrollmentNudge::defaultGraceDays(),
            EnrollmentNudge::defaultGraceDays() === 1 ? '' : 's'
        ));
    }

    /**
     * One cross-user action button. Carries the target's id and a nonce
     * bound to that id, so editing user_id in the DOM invalidates the nonce
     * instead of retargeting the action.
     */
    private static function manageForm(int $targetId, string $op, string $label, string $buttonClass, string $confirm = ''): void
    {
        $onSubmit = $confirm !== ''
            ? sprintf(' onsubmit="return confirm(%s);"', esc_attr(wp_json_encode($confirm)))
            : '';
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;"<?php echo $onSubmit; ?>>
            <input type="hidden" name="action" value="<?php echo esc_attr(TwoFactorAdminActions::ACTION_HOOK); ?>">
            <input type="hidden" name="op" value="<?php echo esc_attr($op); ?>">
            <input type="hidden" name="user_id" value="<?php echo esc_attr((string) $targetId); ?>">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce(TwoFactorAdminActions::nonceAction($targetId))); ?>">
            <button type="submit" class="<?php echo esc_attr($buttonClass); ?>"><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    /**
     * Grace-period cell for one Team Status row. Only rendered as an
     * editable control for users EnrollmentNudge actually tracks — the
     * agency-domain admins it covers automatically, plus anyone an admin
     * has explicitly required via the Manage column. Everyone else (client
     * accounts nobody required, already-enrolled users) just gets a dash,
     * since the nudge/enforcement never applies to them.
     */
    private static function renderGraceCell(int $userId): void
    {
        if (! EnrollmentNudge::isEligible($userId)) {
            echo '<span style="color:#c3c4c7;">—</span>';

            return;
        }

        $daysLeft = EnrollmentNudge::daysLeftFor($userId);
        $nonce = wp_create_nonce(EnrollmentNudge::graceNonceAction($userId));
        ?>
        <div style="color:<?php echo $daysLeft > 0 ? '#50575e' : '#d63638'; ?>;font-size:12px;margin-bottom:4px;">
            <?php echo $daysLeft > 0
                ? esc_html($daysLeft).' day'.($daysLeft === 1 ? '' : 's').' left'
                : '<strong>Expired — enforced now</strong>'; ?>
        </div>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:4px;align-items:center;">
            <input type="hidden" name="action" value="<?php echo esc_attr(EnrollmentNudge::SET_GRACE_ACTION); ?>">
            <input type="hidden" name="user_id" value="<?php echo esc_attr((string) $userId); ?>">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>">
            <input type="number" name="days" min="0" value="<?php echo esc_attr((string) $daysLeft); ?>"
                   style="width:60px;" aria-label="Days">
            <button type="submit" name="grace_op" value="set" class="button button-small">Set</button>
            <button type="submit" name="grace_op" value="reset" class="button-link" style="font-size:12px;">Reset</button>
        </form>
        <?php
    }

    /**
     * @param  bool  $askCurrentCode  render a "current code" field: changing an active
     *                                second factor requires one (see TwoFactorActions)
     */
    private static function actionForm(string $op, string $label, string $buttonClass, string $confirm = '', string $spinnerLabel = '', bool $askCurrentCode = false): void
    {
        if ($confirm !== '') {
            $onSubmit = sprintf(' onsubmit="return confirm(%s);"', esc_attr(wp_json_encode($confirm)));
        } elseif ($spinnerLabel !== '') {
            $js = "var b=this.querySelector('button');b.disabled=true;b.classList.add('cwk-btn-loading');b.textContent=" . wp_json_encode($spinnerLabel) . ";";
            $onSubmit = ' onsubmit="' . esc_attr($js) . '"';
        } else {
            $onSubmit = '';
        }
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;"<?php echo $onSubmit; ?>>
            <input type="hidden" name="action" value="<?php echo esc_attr(\ClockworkCompanion\Admin\Actions\TwoFactorActions::ACTION_HOOK); ?>">
            <input type="hidden" name="op" value="<?php echo esc_attr($op); ?>">
            <?php wp_nonce_field(\ClockworkCompanion\Admin\Actions\TwoFactorActions::NONCE_ACTION); ?>
            <?php if ($askCurrentCode) : ?>
                <input type="text" name="current_code" inputmode="numeric" autocomplete="one-time-code" required
                       placeholder="Current code" size="10" style="width:auto;">
            <?php endif; ?>
            <button type="submit" class="<?php echo esc_attr($buttonClass); ?>"><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    /** Text-link variant of actionForm for secondary operations. */
    private static function actionLink(string $op, string $label): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
            <input type="hidden" name="action" value="<?php echo esc_attr(\ClockworkCompanion\Admin\Actions\TwoFactorActions::ACTION_HOOK); ?>">
            <input type="hidden" name="op" value="<?php echo esc_attr($op); ?>">
            <?php wp_nonce_field(\ClockworkCompanion\Admin\Actions\TwoFactorActions::NONCE_ACTION); ?>
            <button type="submit" class="button-link" style="text-decoration:underline;color:inherit;font-size:inherit;"><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }
}
