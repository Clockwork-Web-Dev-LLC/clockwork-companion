<?php

namespace ClockworkCompanion\Tests;

use ClockworkCompanion\Admin\Pages\GatekeeperPage;
use ClockworkCompanion\Gatekeeper\Gate;
use ClockworkCompanion\Gatekeeper\LockoutLog;
use ClockworkCompanion\Gatekeeper\Schema;
use ClockworkCompanion\Gatekeeper\Settings;
use ClockworkCompanion\Gatekeeper\Store;
use ClockworkCompanion\Tests\Fakes\GatekeeperWpdb;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_User;

require_once __DIR__ . '/Fakes/GatekeeperWpdb.php';

class GatekeeperLockoutLogTest extends TestCase
{
    private GatekeeperWpdb $db;

    /** @var mixed */
    private $previousWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_site_options'] = [];
        $GLOBALS['wp_test_blog_options'] = [];
        $GLOBALS['wp_test_is_multisite'] = false;
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_actions'] = [];
        $GLOBALS['wp_test_did_actions'] = [];
        $GLOBALS['wp_test_current_user'] = null;
        $GLOBALS['wp_test_current_user_can'] = true;
        $GLOBALS['wp_test_active_plugins'] = [];
        $this->previousWpdb = $GLOBALS['wpdb'];
        $this->db = new GatekeeperWpdb();
        $GLOBALS['wpdb'] = $this->db;
        $GLOBALS['wp_test_object_cache'] = [];
        $GLOBALS['wp_test_object_cache_expire'] = [];
        $GLOBALS['wp_test_using_ext_object_cache'] = true;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.42';
        $_SERVER['REQUEST_URI'] = '/wp-login.php';
        unset($_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR']);
        $_POST = [];
        $_GET = [];
        Gate::resetRequestState();

        Settings::update([
            'enabled' => true,
            'threshold' => 3,
            'window_seconds' => 1200,
            'lockout_seconds' => 1200,
            'consecutive_lockouts_for_extended' => 2,
            'extended_lockout_seconds' => 86400,
        ]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previousWpdb;
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_site_options'] = [];
        $GLOBALS['wp_test_object_cache'] = [];
        $GLOBALS['wp_test_using_ext_object_cache'] = false;
        unset($GLOBALS['wp_test_last_redirect'], $GLOBALS['wp_test_doing_ajax']);
        $_POST = [];
        $_GET = [];
        Gate::resetRequestState();
        parent::tearDown();
    }

    public function testLockoutRecordsLogEntryWithIpUsernameGatewayAndDuration(): void
    {
        for ($i = 0; $i < 3; $i++) {
            Gate::earlyLockoutCheck(null, 'jane.doe', 'wrongpass');
            Gate::onLoginFailed('jane.doe');
        }

        $entries = LockoutLog::recent();
        $this->assertCount(1, $entries);
        $this->assertSame('203.0.113.42', $entries[0]['ip']);
        $this->assertSame('jane.doe', $entries[0]['username']);
        $this->assertSame(LockoutLog::detectGateway(), $entries[0]['gateway']);
        $this->assertSame(LockoutLog::GATEWAY_WP_LOGIN, LockoutLog::detectGateway(LockoutLog::GATEWAY_WP_LOGIN));
        $this->assertSame(1, $entries[0]['lockouts_count']);
        $this->assertSame(1200, $entries[0]['duration_seconds']);
        $this->assertSame(0, $entries[0]['blocked_attempts']);
    }

    public function testBlockedRetriesWhileLockedIncrementCounterInsteadOfAddingRows(): void
    {
        for ($i = 0; $i < 3; $i++) {
            Gate::earlyLockoutCheck(null, 'admin', 'wrong');
            Gate::onLoginFailed('admin');
        }

        // Subsequent attempts while locked must increment blocked_attempts on
        // the active row instead of spamming new log rows.
        $GLOBALS['wp_test_doing_ajax'] = true;
        $r1 = Gate::earlyLockoutCheck(null, 'admin', 'wrong');
        $r2 = Gate::earlyLockoutCheck(null, 'admin', 'wrong');
        $this->assertInstanceOf(WP_Error::class, $r1);
        $this->assertInstanceOf(WP_Error::class, $r2);

        $entries = LockoutLog::recent();
        $this->assertCount(1, $entries);
        $this->assertSame(2, $entries[0]['blocked_attempts']);
        $this->assertNotNull($entries[0]['last_blocked_at']);

        $stats = LockoutLog::stats();
        $this->assertSame(1, $stats['last_24h']);
        $this->assertSame(2, $stats['blocked_retries_24h']);
    }

    public function testTwoFactorFailuresRecord2faGateway(): void
    {
        $err = new WP_Error('clockwork_2fa_bad_code', 'Incorrect two-factor verification code.');
        for ($i = 0; $i < 3; $i++) {
            Gate::onLoginFailed('jane.doe', $err);
        }

        $entries = LockoutLog::recent();
        $this->assertCount(1, $entries);
        $this->assertSame(LockoutLog::GATEWAY_2FA, $entries[0]['gateway']);
        $this->assertSame('jane.doe', $entries[0]['username']);
    }

    public function testExtendedLockoutRecordsHigherCountAndDuration(): void
    {
        Store::lock('203.0.113.55', 'admin', LockoutLog::GATEWAY_WP_LOGIN);

        // Expire the first lockout row in-place so the second triggers extended.
        $expired = gmdate('Y-m-d H:i:s', time() - 60);
        $this->db->lockoutTables['wp_clockwork_lockouts']['203.0.113.55']['unlock_at'] = $expired;
        wp_cache_delete('gatekeeper_locked:203.0.113.55', Store::CACHE_GROUP);

        Store::lock('203.0.113.55', 'admin', LockoutLog::GATEWAY_XMLRPC);

        $entries = LockoutLog::recent();
        $this->assertCount(2, $entries);
        $this->assertSame(2, $entries[0]['lockouts_count']);
        $this->assertSame(86400, $entries[0]['duration_seconds']);
        $this->assertSame(LockoutLog::GATEWAY_XMLRPC, $entries[0]['gateway']);
        $this->assertSame(1, $entries[1]['lockouts_count']);
        $this->assertSame(1200, $entries[1]['duration_seconds']);
    }

    public function testSearchPaginationPruneAndClear(): void
    {
        $now = time();
        LockoutLog::recordLockout('203.0.113.10', 'alice', 'wp-login', 1, 1200, gmdate('Y-m-d H:i:s', $now + 1200), $now - 10);
        LockoutLog::recordLockout('203.0.113.11', 'bob', 'xmlrpc', 1, 1200, gmdate('Y-m-d H:i:s', $now + 1200), $now - 5);
        LockoutLog::recordLockout('203.0.113.12', 'charlie', '2fa', 2, 86400, gmdate('Y-m-d H:i:s', $now + 86400), $now);
        // Old row outside 30-day retention window
        $oldTs = $now - (35 * 86400);
        LockoutLog::recordLockout('203.0.113.99', 'stale', 'wp-login', 1, 1200, gmdate('Y-m-d H:i:s', $oldTs + 1200), $oldTs);

        $this->assertSame(4, LockoutLog::totalCount());
        $this->assertSame(1, LockoutLog::totalCount('xmlrpc'));
        $this->assertSame(1, LockoutLog::totalCount('203.0.113.10'));
        $this->assertSame('bob', LockoutLog::recent(10, 0, 'bob')[0]['username']);

        // Pagination
        $page2 = LockoutLog::recent(2, 2);
        $this->assertCount(2, $page2);
        $this->assertSame('alice', $page2[0]['username']);

        // Prune removes the 35-day-old row
        LockoutLog::prune();
        $this->assertSame(3, LockoutLog::totalCount());

        // Clear wipes everything
        LockoutLog::clear();
        $this->assertSame(0, LockoutLog::totalCount());
    }

    public function testGatekeeperPageRendersLockoutLogAndClearsIt(): void
    {
        $user = new WP_User();
        $user->ID = 1;
        $user->user_email = 'ops@clockworkwd.com';
        $GLOBALS['wp_test_current_user'] = $user;

        Store::lock('203.0.113.77', 'badactor', LockoutLog::GATEWAY_WP_LOGIN);

        ob_start();
        GatekeeperPage::renderBody();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('Lockout Log (1)', $html);
        $this->assertStringContainsString('203.0.113.77', $html);
        $this->assertStringContainsString('badactor', $html);
        $this->assertStringContainsString('wp-login', $html);
        $this->assertStringContainsString('#1 · 20 min', $html);

        GatekeeperPage::handleClearLog();
        $this->assertSame(0, LockoutLog::totalCount());
        $this->assertStringContainsString('log_cleared=1', (string) ($GLOBALS['wp_test_last_redirect'] ?? ''));
    }

    public function testSchemaLogTableNameMatchesMultisitePrefix(): void
    {
        $this->assertSame('wp_clockwork_lockout_log', Schema::logTableName());
        $this->assertSame(3, Schema::SCHEMA_VERSION);
    }
}
