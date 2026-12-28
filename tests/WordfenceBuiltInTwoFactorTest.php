<?php

namespace ClockworkCompanion\Tests;

use ClockworkCompanion\Admin\Pages\TwoFactorPage;
use ClockworkCompanion\TwoFactor\WflsMigrator;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The full Wordfence plugin bundles the login security module, so its 2FA
 * works with no standalone plugin installed. Separate processes: each case
 * defines Wordfence's constants and classes differently.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class WordfenceBuiltInTwoFactorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wp_test_active_plugins'] = [];
    }

    private function loadModule(bool $fromCore, ?bool $twoFactorEnabled): void
    {
        define('WORDFENCE_LS_FROM_CORE', $fromCore);
        eval('namespace WordfenceLS; class Controller_WordfenceLS {}');
        if ($twoFactorEnabled !== null) {
            eval('namespace WordfenceLS; class Controller_Settings {
                public static function shared() { return new self(); }
                public function is_2fa_enabled() { return '.var_export($twoFactorEnabled, true).'; }
            }');
        }
    }

    private function banner(): string
    {
        ob_start();
        (new \ReflectionMethod(TwoFactorPage::class, 'renderMigrationBanner'))->invoke(null, 1);

        return (string) ob_get_clean();
    }

    public function testFullWordfenceCountsAsActiveAndAsksForNothing(): void
    {
        $this->loadModule(true, true);

        $this->assertTrue(WflsMigrator::isBuiltInActive());
        $this->assertTrue(WflsMigrator::isWflsActive());

        $html = $this->banner();
        $this->assertStringContainsString('Wordfence is protecting this account', $html);
        $this->assertStringNotContainsString('no longer asking', $html);
        $this->assertStringNotContainsString('discontinuing', $html);
        $this->assertStringNotContainsString('Set up from scratch', $html);
    }

    public function testOlderWordfenceWithoutTheSwitchCountsAsActive(): void
    {
        $this->loadModule(true, null);

        $this->assertTrue(WflsMigrator::isWflsActive());
    }

    public function testTwoFactorSwitchedOffInWordfenceStillWarns(): void
    {
        $this->loadModule(true, false);

        $this->assertFalse(WflsMigrator::isWflsActive());
        $this->assertStringContainsString('no longer asking for your two-factor code', $this->banner());
    }

    public function testStandalonePluginStillAsksToMigrate(): void
    {
        $GLOBALS['wp_test_active_plugins'] = [WflsMigrator::PLUGIN_FILE];
        $this->loadModule(false, true);

        $this->assertFalse(WflsMigrator::isBuiltInActive());
        $this->assertTrue(WflsMigrator::isWflsActive());
        $this->assertStringContainsString('discontinuing', $this->banner());
    }

    public function testNoWordfenceStillWarns(): void
    {
        $this->assertFalse(WflsMigrator::isWflsActive());
        $this->assertStringContainsString('no longer asking for your two-factor code', $this->banner());
    }
}
