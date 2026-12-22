<?php
if (!defined('ABSPATH')) { exit(1); }

function wpcb_portal_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    WP_CLI::log('PASS: ' . $message);
}

/**
 * Resolve DB_HOST like WordPress does (host, TCP port or Unix socket) for a second mysqli connection.
 *
 * @return array{0:string,1:int,2:?string}
 */
function wpcb_portal_mysqli_target(string $dbHost): array {
    global $wpdb;
    $parsed = $wpdb->parse_db_host($dbHost);
    if (!is_array($parsed)) {
        throw new RuntimeException('DB_HOST could not be parsed.');
    }
    [$host, $port, $socket, $isIpv6] = array_pad($parsed, 4, false);
    if ($isIpv6 && extension_loaded('mysqlnd')) {
        $host = '[' . $host . ']';
    }
    return [(string)$host, $port ? (int)$port : (int)(ini_get('mysqli.default_port') ?: 3306), $socket ? (string)$socket : null];
}

global $wpdb;
$now = Wpcb\Support\Time::formatUtc(Wpcb\Support\Time::nowUtc());
$typeId = (int)$wpdb->get_var("SELECT id FROM {$wpdb->prefix}wpcb_booking_types WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
$resourceId = (int)get_option('wpcb_default_resource_id', 0);
wpcb_portal_assert($typeId > 0 && $resourceId > 0, 'Portal booking fixtures have a booking type and resource.');

$repo = new Wpcb\Booking\BookingRepository();
$ownEmail = 'portal-owner@example.com';
$otherEmail = 'portal-other@example.com';

$ownId = $repo->create([
    'booking_uuid' => wp_generate_uuid4(),
    'booking_type_id' => $typeId,
    'resource_id' => $resourceId,
    'slot_start' => '2033-02-03 09:00:00',
    'slot_end' => '2033-02-03 09:30:00',
    'status' => Wpcb\Booking\BookingStatus::CONFIRMED,
    'party_size' => 1,
    'full_name' => 'Portal Owner',
    'email' => $ownEmail,
    'phone' => '+431111111',
    'notes' => 'OWNER PRIVATE NOTE',
    'source' => 'portal-smoke',
    'lang' => 'de',
    'created_at' => $now,
    'updated_at' => $now,
]);
$otherId = $repo->create([
    'booking_uuid' => wp_generate_uuid4(),
    'booking_type_id' => $typeId,
    'resource_id' => $resourceId,
    'slot_start' => '2033-02-04 09:00:00',
    'slot_end' => '2033-02-04 09:30:00',
    'status' => Wpcb\Booking\BookingStatus::CONFIRMED,
    'party_size' => 1,
    'full_name' => 'OTHER PRIVATE CUSTOMER',
    'email' => $otherEmail,
    'phone' => '+432222222',
    'notes' => 'OTHER PRIVATE NOTE',
    'source' => 'portal-smoke',
    'lang' => 'de',
    'created_at' => $now,
    'updated_at' => $now,
]);
wpcb_portal_assert($ownId > 0 && $otherId > 0, 'Portal fixture bookings are created.');

$tokens = new Wpcb\Tokens\TokenService();
$magic = $tokens->create($ownId, 'portal_login', 30);
wpcb_portal_assert(($tokens->inspect($magic, 'portal_login')['state'] ?? '') === 'valid', 'Portal magic login token starts valid.');
$consumed = $tokens->consume($magic, 'portal_login', static fn($row) => (int)$row->booking_id);
wpcb_portal_assert($consumed === $ownId, 'Portal magic login token authenticates only its booking owner context.');
wpcb_portal_assert(is_wp_error($tokens->consume($magic, 'portal_login', static fn() => true)), 'Portal magic login token cannot be replayed.');

$sessions = new Wpcb\Portal\CustomerSessionRepository();
$sessionToken = $sessions->create($ownEmail, 60);
wpcb_portal_assert(is_string($sessionToken), 'Secure customer session is created.');
$session = $sessions->authenticate((string)$sessionToken);
wpcb_portal_assert(is_array($session) && $session['email'] === $ownEmail, 'Customer session authenticates the expected email.');
wpcb_portal_assert(strlen((string)$session['csrf']) === 64, 'Customer session derives a per-session CSRF token.');
wpcb_portal_assert($sessions->authenticate((string)$sessionToken . 'x') === null, 'Tampered customer session token is rejected.');

$stored = $wpdb->get_row("SELECT * FROM {$wpdb->prefix}wpcb_customer_sessions ORDER BY id DESC LIMIT 1");
wpcb_portal_assert($stored !== null, 'Customer session is persisted.');
wpcb_portal_assert(strpos((string)$stored->email_enc, $ownEmail) === false, 'Customer session email is encrypted at rest.');
wpcb_portal_assert((string)$stored->email_hash !== $ownEmail, 'Customer session lookup uses a one-way email hash.');

$_COOKIE[Wpcb\Portal\CustomerSessionRepository::COOKIE] = (string)$sessionToken;
$_SERVER['REQUEST_URI'] = '/customer-portal/';
$_SERVER['HTTP_HOST'] = 'example.org';
$_GET = [];

$controller = new Wpcb\Portal\CustomerPortalController();
$listHtml = $controller->shortcode();
wpcb_portal_assert(strpos($listHtml, $ownEmail) !== false, 'Authenticated portal shows the current customer identity.');
wpcb_portal_assert(strpos($listHtml, $otherEmail) === false, 'Portal list never exposes another customer email.');
wpcb_portal_assert(strpos($listHtml, 'OTHER PRIVATE CUSTOMER') === false, 'Portal list never exposes another customer name.');

$_GET['wpcb_booking'] = $ownId;
$ownHtml = $controller->shortcode();
wpcb_portal_assert(strpos($ownHtml, $ownEmail) !== false, 'Customer can view their own booking detail.');
wpcb_portal_assert(strpos($ownHtml, 'wpcb_portal_cancel') !== false, 'Own active booking exposes the canonical cancel action.');
wpcb_portal_assert(strpos($ownHtml, 'wpcb_portal_reschedule') !== false, 'Own active booking exposes the canonical reschedule action.');
wpcb_portal_assert(strpos($ownHtml, (string)$session['csrf']) !== false, 'Portal mutations include the per-session CSRF token.');
wpcb_portal_assert(strpos($ownHtml, 'admin_notes') === false, 'Portal detail does not expose administrator-only notes.');

$_GET['wpcb_booking'] = $otherId;
$otherHtml = $controller->shortcode();
wpcb_portal_assert(strpos($otherHtml, 'Buchung nicht gefunden') !== false, 'Customer cannot open another customer booking.');
foreach ([$otherEmail, 'OTHER PRIVATE CUSTOMER', '+432222222', 'OTHER PRIVATE NOTE'] as $private) {
    wpcb_portal_assert(strpos($otherHtml, $private) === false, 'Unauthorized booking detail leaks no private customer data.');
}

$changeEmail = 'portal-change-old@example.com';
$changedEmail = 'portal-change-new@example.com';
$changeId = $repo->create([
    'booking_uuid' => wp_generate_uuid4(),
    'booking_type_id' => $typeId,
    'resource_id' => $resourceId,
    'slot_start' => '2033-02-05 09:00:00',
    'slot_end' => '2033-02-05 09:30:00',
    'status' => Wpcb\Booking\BookingStatus::CONFIRMED,
    'party_size' => 1,
    'full_name' => 'Portal Email Changer',
    'email' => $changeEmail,
    'phone' => '+433333333',
    'source' => 'portal-smoke',
    'lang' => 'de',
    'created_at' => $now,
    'updated_at' => $now,
]);
wpcb_portal_assert($changeId > 0, 'Email-change fixture booking is created.');
$staleLogin = $tokens->rotate($changeId, 'portal_login', Wpcb\Mail\SpecialNotificationMailer::PORTAL_LOGIN_TTL_MINUTES);
$repo->updateMeta($changeId, 'portal_pending_email', $changedEmail);
$changeToken = $tokens->rotate($changeId, 'portal_email_change', Wpcb\Mail\SpecialNotificationMailer::PORTAL_EMAIL_CHANGE_TTL_MINUTES);

// While another request holds the per-booking portal lock, neither link issuance nor the email switch proceeds.
$defaultPort = (int)(ini_get('mysqli.default_port') ?: 3306);
wpcb_portal_assert(wpcb_portal_mysqli_target('127.0.0.1:33306') === ['127.0.0.1', 33306, null], 'Second test connection resolves a TCP DB_HOST to host and port.');
wpcb_portal_assert(wpcb_portal_mysqli_target('localhost:/run/custom/mysql.sock') === ['localhost', $defaultPort, '/run/custom/mysql.sock'], 'Second test connection resolves a socket DB_HOST to its Unix socket.');
[$lockHost, $lockPort, $lockSocket] = wpcb_portal_mysqli_target((string)DB_HOST);
$lockDb = new mysqli($lockHost, DB_USER, DB_PASSWORD, DB_NAME, $lockPort, $lockSocket);
$lockQuery = static function (string $sql) use ($lockDb): string {
    $result = $lockDb->query($sql);
    return $result instanceof mysqli_result ? (string)($result->fetch_row()[0] ?? '') : '';
};

$lockName = $tokens->bookingLockName($changeId);
wpcb_portal_assert(preg_match('/^wpcb_bkid_[0-9a-f]{48}$/', $lockName) === 1 && strlen($lockName) < 64, 'Booking lock name is a fixed prefix plus a bounded hash, so no raw database or table name is embedded.');
$realPrefix = $wpdb->prefix;
$wpdb->prefix = $realPrefix . 'othersite_';
$otherSiteLock = (new Wpcb\Tokens\TokenService())->bookingLockName($changeId);
$wpdb->prefix = $realPrefix;
wpcb_portal_assert($otherSiteLock !== $lockName, 'Booking locks are scoped to the site token table.');
wpcb_portal_assert($lockQuery("SELECT GET_LOCK('" . $lockDb->real_escape_string($otherSiteLock) . "', 0)") === '1', 'Another site acquires its lock for the same booking ID.');
wpcb_portal_assert($tokens->withBookingLock($changeId, static fn() => 'ran') === 'ran', 'Another site holding the same booking ID does not block this site.');
wpcb_portal_assert($lockQuery("SELECT RELEASE_LOCK('" . $lockDb->real_escape_string($otherSiteLock) . "')") === '1', 'Another site releases its booking lock.');

wpcb_portal_assert($lockQuery("SELECT GET_LOCK('" . $lockDb->real_escape_string($lockName) . "', 0)") === '1', 'Concurrent request acquires this site\'s booking lock.');
$tokenCount = static fn() => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}wpcb_tokens WHERE booking_id = %d AND token_type = 'portal_login'", $changeId));
$countBefore = $tokenCount();
$portalMails = [];
$captureMail = static function ($return, array $atts) use (&$portalMails) { $portalMails[] = $atts; return true; };
add_filter('pre_wp_mail', $captureMail, 10, 2);
wpcb_portal_assert(!(new Wpcb\Mail\SpecialNotificationMailer())->sendPortalLogin($changeId, home_url('/customer-portal/')), 'Login link issuance waits for a concurrent email change on the same booking.');
wpcb_portal_assert($tokenCount() === $countBefore && !$portalMails, 'No login link is issued or mailed while the booking is locked.');
wpcb_portal_assert(is_wp_error($controller->applyVerifiedEmailChange($changeToken)), 'Email change does not proceed while link issuance holds the booking lock.');
wpcb_portal_assert(strtolower((string)$repo->find($changeId)->email) === $changeEmail, 'Locked email change leaves the booking email unchanged.');
wpcb_portal_assert($lockQuery("SELECT RELEASE_LOCK('" . $lockDb->real_escape_string($lockName) . "')") === '1', 'Concurrent request releases this site\'s booking lock.');
$lockDb->close();

// A failed login-token revocation must abort the email change instead of reporting success.
$failRevoke = static function ($sql) {
    return stripos(ltrim($sql), 'UPDATE') === 0
        && strpos($sql, 'wpcb_tokens') !== false
        && strpos($sql, "'portal_login'") !== false
        ? 'UPDATE wpcb_forced_failure_missing_table SET x = 1'
        : $sql;
};
add_filter('query', $failRevoke);
$suppressed = $wpdb->suppress_errors(true);
$failed = $controller->applyVerifiedEmailChange($changeToken);
$wpdb->suppress_errors($suppressed);
remove_filter('query', $failRevoke);
wpcb_portal_assert(is_wp_error($failed), 'Email change fails when outstanding login links cannot be revoked.');
wpcb_portal_assert(strtolower((string)$repo->find($changeId)->email) === $changeEmail, 'Failed revocation leaves the booking email unchanged.');
wpcb_portal_assert(($repo->getMeta($changeId)['portal_pending_email'] ?? '') === $changedEmail, 'Failed revocation keeps the pending email change.');
wpcb_portal_assert(($tokens->inspect($changeToken, 'portal_email_change')['state'] ?? '') === 'valid', 'Failed revocation leaves the confirmation link usable for a retry.');

// A failed write of the new address (synthetic, limited to this one booking) must also abort the change.
$bookingsTable = preg_quote($wpdb->prefix . 'wpcb_bookings', '/');
$failAddressSave = static function ($sql) use ($bookingsTable, $changeId) {
    return preg_match('/^UPDATE `' . $bookingsTable . '` SET .*`email` = .* WHERE `id` = \'?' . (int)$changeId . '\'?$/s', trim($sql)) === 1
        ? 'UPDATE wpcb_forced_failure_missing_table SET x = 1'
        : $sql;
};
add_filter('query', $failAddressSave);
$suppressed = $wpdb->suppress_errors(true);
$failedSave = $controller->applyVerifiedEmailChange($changeToken);
$wpdb->suppress_errors($suppressed);
remove_filter('query', $failAddressSave);
wpcb_portal_assert(is_wp_error($failedSave) && $failedSave->get_error_code() === 'wpcb_portal_email_update_failed', 'Email change fails when the new address cannot be saved.');
wpcb_portal_assert(strtolower((string)$repo->find($changeId)->email) === $changeEmail, 'Failed address save leaves the booking email unchanged.');
wpcb_portal_assert(($repo->getMeta($changeId)['portal_pending_email'] ?? '') === $changedEmail, 'Failed address save keeps the pending email change.');
wpcb_portal_assert(($tokens->inspect($changeToken, 'portal_email_change')['state'] ?? '') === 'valid', 'Failed address save leaves the confirmation link usable for a retry.');
$staleLogin = $tokens->rotate($changeId, 'portal_login', Wpcb\Mail\SpecialNotificationMailer::PORTAL_LOGIN_TTL_MINUTES);
wpcb_portal_assert(($tokens->inspect($staleLogin, 'portal_login')['state'] ?? '') === 'valid', 'A login link for the previous address is outstanding before the retried change.');

$changed = $controller->applyVerifiedEmailChange($changeToken);
wpcb_portal_assert(is_array($changed) && $changed['new_email'] === $changedEmail && $changed['old_email'] === $changeEmail, 'Verified email change switches the booking to the new address.');
wpcb_portal_assert(strtolower((string)$repo->find($changeId)->email) === $changedEmail, 'Booking email is updated after verification.');
wpcb_portal_assert(($tokens->inspect($staleLogin, 'portal_login')['state'] ?? '') === 'used', 'Email change revokes login links issued for the previous address.');
wpcb_portal_assert(is_wp_error($tokens->consume($staleLogin, 'portal_login', static fn() => true)), 'Login link for the previous address cannot be redeemed after an email change.');
wpcb_portal_assert(is_wp_error($controller->applyVerifiedEmailChange($changeToken)), 'Email-change confirmation link remains single-use.');

wpcb_portal_assert((new Wpcb\Mail\SpecialNotificationMailer())->sendPortalLogin($changeId, home_url('/customer-portal/')), 'A new login link can be requested after the email change.');
$lastMail = end($portalMails) ?: [];
wpcb_portal_assert((string)($lastMail['to'] ?? '') === $changedEmail, 'The new login link is mailed to the changed address.');
$freshLogin = preg_match('/wpcb_token=([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)/', html_entity_decode((string)($lastMail['message'] ?? ''), ENT_QUOTES | ENT_HTML5), $m) ? (string)$m[1] : '';
remove_filter('pre_wp_mail', $captureMail, 10);
$freshResult = $tokens->consume($freshLogin, 'portal_login', static function ($row) use ($repo) {
    return strtolower((string)$repo->find((int)$row->booking_id)->email);
});
wpcb_portal_assert($freshResult === $changedEmail, 'A login link requested after the email change works for the new address.');

$export = (new Wpcb\Privacy\PrivacyService())->exporter($ownEmail, 1);
wpcb_portal_assert(!empty($export['data']), 'Portal customer booking remains available to the WordPress privacy exporter.');

$erase = (new Wpcb\Privacy\PrivacyService())->eraser($ownEmail, 1);
wpcb_portal_assert(!empty($erase['items_removed']), 'Privacy erasure anonymizes the portal customer booking.');
wpcb_portal_assert($sessions->authenticate((string)$sessionToken) === null, 'Privacy erasure revokes active portal sessions for the erased email.');

unset($_COOKIE[Wpcb\Portal\CustomerSessionRepository::COOKIE], $_GET['wpcb_booking']);
$wpdb->delete($wpdb->prefix . 'wpcb_customer_sessions', ['email_hash' => (string)($stored->email_hash ?? '')]);
foreach ([$ownId, $otherId, $changeId] as $id) {
    $wpdb->delete($wpdb->prefix . 'wpcb_deliveries', ['booking_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'wpcb_tokens', ['booking_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'wpcb_booking_status_log', ['booking_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'wpcb_booking_meta', ['booking_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'wpcb_sync_jobs', ['booking_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'wpcb_sync_log', ['booking_id' => $id]);
    $wpdb->delete($wpdb->prefix . 'wpcb_bookings', ['id' => $id]);
}

WP_CLI::success('Customer portal smoke test passed.');
