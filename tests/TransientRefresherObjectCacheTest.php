<?php

namespace ClockworkCompanion\Tests;

use ClockworkCompanion\Auth\Secret;
use ClockworkCompanion\Updates\TransientRefresher;
use PHPUnit\Framework\TestCase;

/**
 * With a persistent object cache, site transients exist only in the object
 * cache. A successful refresh must leave the lists the loopback wrote in
 * place, otherwise /plugins and /snapshot report zero available updates.
 */
class TransientRefresherObjectCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_transients'] = [];
        $GLOBALS['wp_test_remote_post_calls'] = [];
        $GLOBALS['wp_test_object_cache'] = [];
        $GLOBALS['wp_test_object_cache_expire'] = [];
        Secret::ensure();

        // Stands in for the admin-ajax handler: the loopback request writes
        // the refreshed lists into the shared object cache.
        $GLOBALS['wp_test_remote_post'] = static function () {
            wp_cache_set('update_plugins', (object) [
                'last_checked' => time(),
                'response' => ['example-plugin/example-plugin.php' => (object) ['new_version' => '2.0.0']],
            ], 'site-transient');
            wp_cache_set('update_themes', (object) [
                'last_checked' => time(),
                'response' => ['example-theme' => ['new_version' => '3.0.0']],
            ], 'site-transient');

            return ['response' => ['code' => 200], 'body' => '{"success":true,"data":{"refreshed_at":1}}'];
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_test_remote_post']);
        wp_using_ext_object_cache(false);
        parent::tearDown();
    }

    public function testRefreshedListsSurviveWithPersistentObjectCache(): void
    {
        wp_using_ext_object_cache(true);

        TransientRefresher::forceRefresh();

        $plugins = wp_cache_get('update_plugins', 'site-transient');
        $themes = wp_cache_get('update_themes', 'site-transient');

        $this->assertIsObject($plugins);
        $this->assertArrayHasKey('example-plugin/example-plugin.php', (array) $plugins->response);
        $this->assertIsObject($themes);
        $this->assertArrayHasKey('example-theme', (array) $themes->response);
    }

    public function testCachedCopiesAreStillDroppedWithoutPersistentObjectCache(): void
    {
        wp_using_ext_object_cache(false);
        wp_cache_set('alloptions', ['stale' => true], 'options');

        TransientRefresher::forceRefresh();

        $this->assertFalse(wp_cache_get('update_plugins', 'site-transient'));
        $this->assertFalse(wp_cache_get('alloptions', 'options'));
    }
}
