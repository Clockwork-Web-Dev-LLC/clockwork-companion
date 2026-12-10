<?php

namespace ClockworkCompanion\Admin\Actions;

use ClockworkCompanion\AbuseDetector\Store as AbuseDetectorStore;
use ClockworkCompanion\Admin\Pages\SecurityPage;

/**
 * admin-post.php handler for the "Clear flag" button on the Security page's
 * REST abuse detector card.
 *
 * Clears Companion's own detection state only (counters + flag), so the user
 * is monitored fresh from here. It does not touch whatever a site-specific
 * consumer did to the account when it was flagged (e.g. a role change) —
 * restoring the account itself is a separate, deliberate admin action, same
 * as it would be for any other user.
 */
class ClearAbuseFlagAction
{
    public const ACTION_HOOK = 'clockwork_abuse_detector_clear_flag';

    public function register(): void
    {
        add_action('admin_post_'.self::ACTION_HOOK, [$this, 'handle']);
    }

    public function handle(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('You do not have permission to do this.', 403);
        }

        $userId = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
        check_admin_referer('clockwork_abuse_detector_clear_'.$userId);

        if ($userId > 0) {
            AbuseDetectorStore::resetUser($userId);
        }

        $redirect = add_query_arg(
            [
                'page' => SecurityPage::SLUG,
                'flash' => rawurlencode('Abuse flag cleared.'),
            ],
            admin_url('admin.php')
        );

        wp_safe_redirect($redirect);
        // admin-post.php never runs under the CLI SAPI; the test suite does,
        // and needs the handler to return.
        if (PHP_SAPI !== 'cli') {
            exit;
        }
    }
}
