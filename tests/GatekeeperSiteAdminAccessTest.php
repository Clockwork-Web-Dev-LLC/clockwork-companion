<?php

namespace ClockworkCompanion\Tests;

use ClockworkCompanion\Admin\Layout;
use ClockworkCompanion\Admin\Pages\GatekeeperPage;
use ClockworkCompanion\Gatekeeper\LockoutLog;
use ClockworkCompanion\Gatekeeper\Schema;
use ClockworkCompanion\Gatekeeper\Settings;
use ClockworkCompanion\Gatekeeper\Store;
use ClockworkCompanion\Tests\Fakes\GatekeeperWpdb;
use ClockworkCompanion\WhiteLabel\WhiteLabel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use WP_User;

/**
 * CLOCKWORK_GATEKEEPER_SITE_ADMINS opens the Gatekeeper page to a client's
 * own administrators. Separate processes: the constant can't be undefined.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class GatekeeperSiteAdminAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb'] = new GatekeeperWpdb();
        Schema::ensureInstalled();
        update_option(WhiteLabel::OPTION_KEY, ['agency_email_domains' => '@agency.example']);
        $this->actAs('owner@client.example', ['administrator', 'bbp_keymaster']);
        Store::lock('198.51.100.44', 'jane', LockoutLog::GATEWAY_WP_LOGIN);
    }

    /** @param array<int, string> $roles */
    private function actAs(string $email, array $roles): void
    {
        $GLOBALS['wp_test_current_user'] = new WP_User($email, 2, 'user', $roles);
    }

    private function body(): string
    {
        ob_start();
        GatekeeperPage::renderBody();

        return (string) ob_get_clean();
    }

    private function assertDenied(string $method): void
    {
        try {
            GatekeeperPage::$method();
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('wp_die [403]', $e->getMessage());

            return;
        }
        $this->fail("{$method} was not refused");
    }

    public function testSiteAdminsSeeThePageAndCanUnlock(): void
    {
        define('CLOCKWORK_GATEKEEPER_SITE_ADMINS', true);

        $this->assertTrue(GatekeeperPage::canAccess());
        $this->assertFalse(GatekeeperPage::canManage());
        $this->assertContains('gatekeeper', array_column(Layout::tabs(), 'slug'));

        $html = $this->body();
        $this->assertStringContainsString('198.51.100.44', $html);
        $this->assertStringContainsString('Lockout Log (1)', $html);
        $this->assertStringNotContainsString('name="trusted_proxies"', $html);
        $this->assertStringNotContainsString('clockwork_gatekeeper_clear_log', $html);

        $_POST = ['ip' => '198.51.100.44'];
        GatekeeperPage::handleUnlockIp();
        $this->assertNull(Store::isLocked('198.51.100.44'));
    }

    public function testSiteAdminsCannotChangeThePolicyOrClearTheLog(): void
    {
        define('CLOCKWORK_GATEKEEPER_SITE_ADMINS', true);
        $before = Settings::get();

        $_POST = ['threshold' => '50', 'trusted_proxies' => '0.0.0.0/0'];
        $this->assertDenied('handleSave');
        $this->assertDenied('handleClearLog');

        $this->assertSame($before, Settings::get());
        $this->assertSame(1, LockoutLog::totalCount());
    }

    public function testOtherRolesWithTheCapabilityStayOut(): void
    {
        define('CLOCKWORK_GATEKEEPER_SITE_ADMINS', true);
        $this->actAs('help@vendor.example', ['buddyboss_support']);

        $this->assertFalse(GatekeeperPage::canAccess());
        $this->assertDenied('render');
        $this->assertDenied('handleUnlockIp');
    }

    public function testAgencyUsersKeepFullControl(): void
    {
        define('CLOCKWORK_GATEKEEPER_SITE_ADMINS', true);
        $this->actAs('ops@agency.example', ['administrator']);

        $this->assertTrue(GatekeeperPage::canManage());
        $this->assertStringContainsString('name="trusted_proxies"', $this->body());
    }

    public function testSiteAdminsStayOutByDefault(): void
    {
        $this->assertFalse(GatekeeperPage::canAccess());
        $this->assertDenied('render');
    }
}
