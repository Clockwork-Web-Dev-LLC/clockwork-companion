<?php

namespace ClockworkCompanion\Tests;

use ClockworkCompanion\AbuseDetector\Detector;
use ClockworkCompanion\AbuseDetector\Schema;
use ClockworkCompanion\AbuseDetector\Settings;
use ClockworkCompanion\AbuseDetector\Store;
use ClockworkCompanion\Admin\Actions\ClearAbuseFlagAction;
use ClockworkCompanion\Admin\Pages\SecurityPage;
use ClockworkCompanion\Auth\HmacVerifier;
use ClockworkCompanion\Auth\Secret;
use ClockworkCompanion\Plugin;
use ClockworkCompanion\Rest\AbuseDetectorSettingsRoute;
use ClockworkCompanion\Rest\AbuseFlagsRoute;
use ClockworkCompanion\Rest\HealthRoute;
use ClockworkCompanion\Tests\Fakes\AbuseDetectorWpdb;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

require_once __DIR__.'/Fakes/AbuseDetectorWpdb.php';

class AbuseDetectorTest extends TestCase
{
    private AbuseDetectorWpdb $db;

    /** @var mixed */
    private $previousWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_actions'] = [];
        $GLOBALS['wp_test_did_actions'] = [];
        $GLOBALS['wp_test_current_user'] = null;
        $GLOBALS['wp_test_users'] = [];
        $this->previousWpdb = $GLOBALS['wpdb'];
        $this->db = new AbuseDetectorWpdb();
        $GLOBALS['wpdb'] = $this->db;
        unset($GLOBALS['wp']);
        $_SERVER['REQUEST_URI'] = '/wp-json/buddyboss/v1/members';
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previousWpdb;
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_actions'] = [];
        $GLOBALS['wp_test_did_actions'] = [];
        unset($GLOBALS['wp']);
        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Registration
    // ---------------------------------------------------------------------

    public function testCapabilityIsAdvertised(): void
    {
        $this->assertContains('abuse-detector', Plugin::CAPABILITIES);
        $this->assertContains('abuse-detector', HealthRoute::capabilities());
    }

    /**
     * Plugin::boot() needs a full WordPress to run, so check its source for
     * the wiring, the same way testBootWiresGatekeeper does for Gatekeeper.
     */
    public function testBootWiresAbuseDetector(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__).'/src/Plugin.php');

        $this->assertMatchesRegularExpression('/InstallState::ensure\(\[[^\]]*AbuseDetectorSchema::class/s', $source);
        $this->assertStringContainsString('AbuseDetectorStore::maybeSchedulePrune();', $source);
        $this->assertStringContainsString("register_deactivation_hook(CLOCKWORK_COMPANION_FILE, [AbuseDetectorStore::class, 'unschedulePrune']);", $source);
        $this->assertStringContainsString('AbuseDetector::register();', $source);
        $this->assertMatchesRegularExpression("/add_action\('rest_api_init'.*AbuseDetectorSettingsRoute\(\)\)->register\(\);.*AbuseFlagsRoute\(\)\)->register\(\);.*\}\);/s", $source);
    }

    public function testSettingsRouteIsRegisteredBehindTheHmacVerifier(): void
    {
        $GLOBALS['wp_test_routes'] = [];
        (new AbuseDetectorSettingsRoute())->register();

        $route = $GLOBALS['wp_test_routes'][CLOCKWORK_COMPANION_NAMESPACE.'/abuse-detector-settings'] ?? null;
        $this->assertIsArray($route);
        $this->assertSame('POST', $route['methods']);
        $this->assertSame([HmacVerifier::class, 'verify'], $route['permission_callback']);

        $GLOBALS['wpdb'] = new \wpdb();
        $GLOBALS['wp_test_transients'] = [];
        $secret = Secret::ensure();
        $body = (string) json_encode(['enabled' => true]);

        $unsigned = new WP_REST_Request('POST', '/clockwork/v1/abuse-detector-settings', [], [], $body);
        $this->assertInstanceOf(WP_Error::class, HmacVerifier::verify($unsigned));

        $ts = time();
        $signed = new WP_REST_Request('POST', '/clockwork/v1/abuse-detector-settings', [], [
            'x-clockwork-timestamp' => (string) $ts,
            'x-clockwork-signature' => hash_hmac('sha256', "POST\n/wp-json/clockwork/v1/abuse-detector-settings\n{$ts}\n{$body}", $secret),
        ], $body);
        $this->assertTrue(HmacVerifier::verify($signed));

        $GLOBALS['wpdb'] = $this->db;
    }

    public function testSchemaEnsureInstalledIsIdempotent(): void
    {
        Schema::ensureInstalled();
        $this->assertSame(Schema::SCHEMA_VERSION, (int) get_option(Schema::VERSION_OPTION));

        Schema::ensureInstalled();
        $this->assertSame(Schema::SCHEMA_VERSION, (int) get_option(Schema::VERSION_OPTION));
    }

    public function testDefaultSettingsAreDisabled(): void
    {
        $this->assertFalse(Settings::enabled());
        $defaults = Settings::defaults();
        $this->assertFalse($defaults['enabled']);
        $this->assertSame(120, $defaults['window_seconds']);
        $this->assertSame(8, $defaults['error_threshold']);
        $this->assertSame(12, $defaults['route_breadth_threshold']);
        $this->assertSame(['administrator'], $defaults['exempt_roles']);
        $this->assertSame([], $defaults['ignore_user_ids']);
    }

    public function testSettingsRouteStoresSanitizedFields(): void
    {
        $route = new AbuseDetectorSettingsRoute();
        $payload = [
            'enabled' => true,
            'window_seconds' => 60,
            'error_threshold' => 5,
            'route_breadth_threshold' => 9,
            'exempt_roles' => ['Administrator', 'editor'],
            'ignore_user_ids' => ['7', 9],
        ];

        $response = $route->handle(new WP_REST_Request('POST', '/clockwork/v1/abuse-detector-settings', $payload));
        $this->assertTrue($response->get_data()['ok']);

        $stored = Settings::get();
        $this->assertTrue($stored['enabled']);
        $this->assertSame(60, $stored['window_seconds']);
        $this->assertSame(5, $stored['error_threshold']);
        $this->assertSame(9, $stored['route_breadth_threshold']);
        $this->assertSame(['administrator', 'editor'], $stored['exempt_roles']);
        $this->assertSame([7, 9], $stored['ignore_user_ids']);
    }

    // ---------------------------------------------------------------------
    // Store: counting and flagging
    // ---------------------------------------------------------------------

    public function testErrorRateThresholdFlagsTheUser(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 3, 'route_breadth_threshold' => 100]);

        Store::recordRequest(42, '/buddyboss/v1/members', 401);
        $this->assertFalse(Store::isFlagged(42));
        Store::recordRequest(42, '/buddyboss/v1/members', 403);
        $this->assertFalse(Store::isFlagged(42));
        Store::recordRequest(42, '/buddyboss/v1/members', 404);
        $this->assertTrue(Store::isFlagged(42), 'third error response crosses threshold 3');
    }

    public function testRouteBreadthThresholdFlagsTheUser(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 100, 'route_breadth_threshold' => 3]);

        Store::recordRequest(7, '/buddyboss/v1/members', 200);
        $this->assertFalse(Store::isFlagged(7));
        Store::recordRequest(7, '/buddyboss/v1/groups/(?P<id>\d+)/members', 200);
        $this->assertFalse(Store::isFlagged(7));
        Store::recordRequest(7, '/gadoe/v1/newsletters', 200);
        $this->assertTrue(Store::isFlagged(7), 'third distinct route crosses breadth threshold 3');
    }

    /** Hitting the same route repeatedly never counts as breadth. */
    public function testRepeatingTheSameRouteDoesNotInflateBreadth(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 100, 'route_breadth_threshold' => 2]);

        for ($i = 0; $i < 10; $i++) {
            Store::recordRequest(7, '/buddyboss/v1/members', 200);
        }

        $this->assertFalse(Store::isFlagged(7));
    }

    public function testFlaggingFiresTheActionExactlyOnceAndLogsToActionLog(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 1, 'route_breadth_threshold' => 100]);
        $GLOBALS['wp_test_users'][9] = new WP_User('bot@example.com', 9, 'bot_user');

        Store::recordRequest(9, '/buddyboss/v1/members', 401);
        $this->assertCount(1, $GLOBALS['wp_test_did_actions']['clockwork_companion_user_flagged_abusive'] ?? []);

        [$userId, $reason] = $GLOBALS['wp_test_did_actions']['clockwork_companion_user_flagged_abusive'][0];
        $this->assertSame(9, $userId);
        $this->assertSame(['error_rate'], $reason['reasons']);
        $this->assertSame(1, $reason['error_count']);

        $this->assertCount(1, $this->db->inserted);
        $this->assertSame('user_flagged_abusive', $this->db->inserted[0]['action_type']);
        $this->assertSame('9', $this->db->inserted[0]['target']);
        $this->assertSame(0, $this->db->inserted[0]['ok']);

        // Further abusive activity from the same user does not re-fire.
        Store::recordRequest(9, '/gadoe/v1/newsletters', 401);
        $this->assertCount(1, $GLOBALS['wp_test_did_actions']['clockwork_companion_user_flagged_abusive']);
        $this->assertCount(1, $this->db->inserted);
    }

    public function testWindowExpiryResetsCounters(): void
    {
        Settings::update(['enabled' => true, 'window_seconds' => 60, 'error_threshold' => 2, 'route_breadth_threshold' => 100]);

        Store::recordRequest(3, '/a', 401);
        $this->db->rows[3]['window_start'] = gmdate('Y-m-d H:i:s', time() - 120);

        Store::recordRequest(3, '/b', 401);
        $this->assertFalse(Store::isFlagged(3), 'the window expired, so this is the first error again, not the second');
    }

    public function testResetUserClearsCountersAndFlag(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 1]);
        Store::recordRequest(5, '/a', 401);
        $this->assertTrue(Store::isFlagged(5));

        Store::resetUser(5);

        $this->assertFalse(Store::isFlagged(5));
        Store::recordRequest(5, '/a', 200);
        $this->assertFalse(Store::isFlagged(5));
    }

    public function testFlaggedUsersListsAndRouteExposesIt(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 1]);
        $GLOBALS['wp_test_users'][11] = new WP_User('scanner@example.com', 11, 'scanner');
        Store::recordRequest(11, '/a', 401);

        $route = new AbuseFlagsRoute();
        $data = $route->handle(new WP_REST_Request('GET', '/clockwork/v1/abuse-flags'))->get_data();
        $this->assertTrue($data['ok']);
        $this->assertCount(1, $data['flagged_users']);
        $this->assertSame(11, $data['flagged_users'][0]['user_id']);
        $this->assertSame('scanner', $data['flagged_users'][0]['user_login']);

        $delRequest = new WP_REST_Request('DELETE', '/clockwork/v1/abuse-flags');
        $delRequest->set_param('user_id', 11);
        $del = $route->handleDelete($delRequest)->get_data();
        $this->assertTrue($del['ok']);
        $this->assertFalse(Store::isFlagged(11));
    }

    // ---------------------------------------------------------------------
    // Settings: exemptions
    // ---------------------------------------------------------------------

    public function testAdministratorRoleIsExemptByDefault(): void
    {
        $GLOBALS['wp_test_users'][1] = new WP_User('admin@example.com', 1, 'admin', ['administrator']);
        $GLOBALS['wp_test_users'][2] = new WP_User('member@example.com', 2, 'member', ['subscriber']);

        $this->assertTrue(Settings::isExempt(1));
        $this->assertFalse(Settings::isExempt(2));
    }

    public function testIgnoredUserIdsAreExemptRegardlessOfRole(): void
    {
        Settings::update(['ignore_user_ids' => [55]]);
        $GLOBALS['wp_test_users'][55] = new WP_User('service@example.com', 55, 'service', ['subscriber']);

        $this->assertTrue(Settings::isExempt(55));
    }

    // ---------------------------------------------------------------------
    // Detector
    // ---------------------------------------------------------------------

    public function testObserveDoesNothingUntilEnabled(): void
    {
        $GLOBALS['wp_test_current_user'] = new WP_User('m@example.com', 3, 'm', ['subscriber']);
        $response = new WP_REST_Response(null, 404);

        $result = Detector::observe($response, ['route' => '/buddyboss/v1/members'], new WP_REST_Request('GET', '/buddyboss/v1/members'));

        $this->assertSame($response, $result);
        $this->assertFalse(Store::isFlagged(3));
    }

    public function testObserveIgnoresUnauthenticatedRequests(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 1]);
        $GLOBALS['wp_test_current_user'] = null;

        Detector::observe(new WP_REST_Response(null, 401), ['route' => '/buddyboss/v1/members'], new WP_REST_Request('GET', '/buddyboss/v1/members'));

        $this->assertFalse(Store::isFlagged(0));
        $this->assertSame([], $this->db->rows);
    }

    public function testObserveNeverFlagsCompanionsOwnNamespace(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 1]);
        $GLOBALS['wp_test_current_user'] = new WP_User('m@example.com', 3, 'm', ['subscriber']);
        $GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '/clockwork/v1/health']];

        Detector::observe(new WP_Error('rest_forbidden', '', ['status' => 403]), ['route' => '/clockwork/v1/health'], new WP_REST_Request('GET', '/clockwork/v1/health'));

        $this->assertFalse(Store::isFlagged(3));
        $this->assertSame([], $this->db->rows);
    }

    public function testObserveExemptsConfiguredRolesAndUserIds(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 1, 'ignore_user_ids' => [8]]);
        $GLOBALS['wp_test_users'][1] = new WP_User('admin@example.com', 1, 'admin', ['administrator']);
        $GLOBALS['wp_test_users'][8] = new WP_User('svc@example.com', 8, 'svc', ['subscriber']);

        foreach ([1, 8] as $userId) {
            $GLOBALS['wp_test_current_user'] = $GLOBALS['wp_test_users'][$userId];
            Detector::observe(new WP_REST_Response(null, 404), ['route' => '/buddyboss/v1/members'], new WP_REST_Request('GET', '/buddyboss/v1/members'));
            $this->assertFalse(Store::isFlagged($userId));
        }
    }

    public function testObserveReadsStatusFromWpErrorAndFlagsOnThreshold(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 1, 'route_breadth_threshold' => 100]);
        $GLOBALS['wp_test_current_user'] = new WP_User('m@example.com', 4, 'm', ['subscriber']);

        $error = new WP_Error('rest_forbidden', 'nope', ['status' => 403]);
        $result = Detector::observe($error, ['route' => '/buddyboss/v1/members'], new WP_REST_Request('GET', '/buddyboss/v1/members'));

        $this->assertSame($error, $result, 'the response itself is passed through unchanged');
        $this->assertTrue(Store::isFlagged(4));
    }

    public function testObserveIgnores2xxResponsesForTheErrorSignal(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 1, 'route_breadth_threshold' => 100]);
        $GLOBALS['wp_test_current_user'] = new WP_User('m@example.com', 6, 'm', ['subscriber']);

        Detector::observe(new WP_REST_Response(['ok' => true], 200), ['route' => '/buddyboss/v1/members'], new WP_REST_Request('GET', '/buddyboss/v1/members'));

        $this->assertFalse(Store::isFlagged(6));
    }

    // ---------------------------------------------------------------------
    // Security page: "Clear flag" admin-post action
    // ---------------------------------------------------------------------

    public function testClearFlagActionRequiresManageOptions(): void
    {
        $GLOBALS['wp_test_current_user_can'] = false;
        $_POST = ['user_id' => '9'];

        try {
            (new ClearAbuseFlagAction())->handle();
            $this->fail('handle() ran without manage_options');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('wp_die [403]', $e->getMessage());
        } finally {
            $GLOBALS['wp_test_current_user_can'] = true;
        }
    }

    public function testClearFlagActionResetsTheUsersCountersAndRedirectsToSecurityPage(): void
    {
        Settings::update(['enabled' => true, 'error_threshold' => 1, 'route_breadth_threshold' => 100]);
        $GLOBALS['wp_test_current_user'] = new WP_User('flagged@example.com', 5, 'flagged', ['subscriber']);
        Detector::observe(new WP_REST_Response(null, 404), ['route' => '/buddyboss/v1/members'], new WP_REST_Request('GET', '/buddyboss/v1/members'));
        $this->assertTrue(Store::isFlagged(5));

        $_POST = ['user_id' => '5'];
        (new ClearAbuseFlagAction())->handle();

        $this->assertFalse(Store::isFlagged(5));
        $this->assertStringContainsString('page='.SecurityPage::SLUG, (string) $GLOBALS['wp_test_last_redirect']);
    }
}
