<?php
if (!defined('ABSPATH')) { exit(1); }

function wpcb_meta_storage_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    WP_CLI::log('PASS: ' . $message);
}

global $wpdb;
$p = $wpdb->prefix . 'wpcb_';
$metaTable = $p . 'booking_meta';
$now = Wpcb\Support\Time::formatUtc(Wpcb\Support\Time::nowUtc());
$email = 'meta-storage-' . strtolower(wp_generate_password(8, false)) . '@example.test';
$repo = new Wpcb\Booking\BookingRepository();
$bookingId = 0;

// Visitor text that only looks like PHP-serialized scalars or arrays.
$lookalikeText = 'a:1:{i:0;s:4:"Text";}';
$lookalikeUpdate = 's:4:"Text";';
$legacyCycle = 'a:4:{i:0;R:1;i:1;R:1;i:2;R:1;i:3;R:1;}';
// 900 nested legacy arrays stay below the 10,000-character textarea limit.
$legacyDeep = str_repeat('a:1:{i:0;', 900) . 's:4:"tief";' . str_repeat('}', 900);

$validated = (new Wpcb\Forms\FieldSubmissionValidator())->validate(
    ['company' => $lookalikeText],
    [['field_key' => 'company', 'label' => 'Firma', 'field_type' => 'text', 'is_required' => 1, 'is_active' => 1]]
);
wpcb_meta_storage_assert(
    is_array($validated) && ($validated['company'] ?? null) === $lookalikeText,
    'Public text-field validation passes serialized-looking text through unchanged.'
);

try {
    $bookingId = $repo->create([
        'booking_uuid' => wp_generate_uuid4(),
        'booking_type_id' => (int)$wpdb->get_var("SELECT id FROM {$p}booking_types ORDER BY id ASC LIMIT 1"),
        'resource_id' => (int)get_option('wpcb_default_resource_id', 0),
        'slot_start' => '2020-01-01 10:00:00',
        'slot_end' => '2020-01-01 10:30:00',
        'status' => Wpcb\Booking\BookingStatus::CANCELLED,
        'party_size' => 1,
        'full_name' => 'Synthetic Meta Fixture',
        'email' => $email,
        'source' => 'meta-ci',
        'lang' => 'de',
        'created_at' => $now,
        'updated_at' => $now,
    ], [
        'company' => $validated['company'],
        'message' => 'Bitte um Rückruf',
        'waiting_list_entry_id' => 7,
        'answers' => ['topic' => 'Beratung', 'slots' => [1, 2]],
    ], false);
    wpcb_meta_storage_assert($bookingId > 0, 'Fixture booking with form metadata is stored.');
    wpcb_meta_storage_assert(
        $repo->updateMeta($bookingId, 'company_update', $lookalikeUpdate),
        'Serialized-looking text is stored through updateMeta().'
    );

    // Rows in the legacy PHP-serialized format that older data may still contain.
    foreach ([
        'legacy_list' => 'a:2:{i:0;s:5:"Erika";i:1;s:6:"Muster";}',
        'legacy_text' => 's:3:"Alt";',
        'legacy_deep' => $legacyDeep,
        'legacy_cycle' => $legacyCycle,
    ] as $key => $value) {
        $wpdb->insert($metaTable, ['booking_id' => $bookingId, 'meta_key' => $key, 'meta_value' => $value]);
    }

    $rawValue = static fn(string $key): ?string => $wpdb->get_var($wpdb->prepare(
        "SELECT meta_value FROM {$metaTable} WHERE booking_id = %d AND meta_key = %s",
        $bookingId,
        $key
    ));
    wpcb_meta_storage_assert(
        $rawValue('message') === 'Bitte um Rückruf' && $rawValue('waiting_list_entry_id') === '7',
        'Ordinary scalar metadata keeps its unchanged storage format.'
    );

    $single = $repo->getMeta($bookingId);
    wpcb_meta_storage_assert(
        $single['company'] === $lookalikeText && $single['company_update'] === $lookalikeUpdate,
        'getMeta() returns serialized-looking visitor text as the identical string.'
    );
    wpcb_meta_storage_assert(
        $single['message'] === 'Bitte um Rückruf'
            && $single['waiting_list_entry_id'] === '7'
            && $single['answers'] === ['topic' => 'Beratung', 'slots' => [1, 2]],
        'getMeta() keeps ordinary scalars and JSON arrays unchanged.'
    );
    wpcb_meta_storage_assert(
        $single['legacy_list'] === ['Erika', 'Muster'] && $single['legacy_text'] === 'Alt',
        'getMeta() still decodes legacy serialized arrays and scalars.'
    );
    wpcb_meta_storage_assert(
        is_array($single['legacy_deep']) && maybe_serialize($single['legacy_deep']) === $legacyDeep,
        'getMeta() still decodes a 900-level legacy array near the textarea size limit.'
    );
    wpcb_meta_storage_assert(
        $single['legacy_cycle'] === $legacyCycle,
        'getMeta() returns cyclic legacy data with fan-out as stored text after a bounded check.'
    );

    $batch = $repo->metaForBookings([$bookingId]);
    $batchMeta = $batch[$bookingId] ?? [];
    ksort($single);
    ksort($batchMeta);
    wpcb_meta_storage_assert($batchMeta === $single, 'metaForBookings() decodes exactly like getMeta().');

    $exported = null;
    foreach ((new Wpcb\Privacy\PrivacyService())->exporter($email, 1)['data'] as $group) {
        if (($group['item_id'] ?? '') === 'booking-' . $bookingId) {
            $exported = array_column($group['data'], 'value', 'name');
        }
    }
    $field = static fn(string $key) => $exported[sprintf(__('Form field: %s', 'wordpress-calendar-booking'), $key)] ?? null;
    wpcb_meta_storage_assert(
        is_array($exported) && $field('company') === $lookalikeText && $field('company_update') === $lookalikeUpdate,
        'Privacy export shows serialized-looking visitor text unchanged.'
    );
    wpcb_meta_storage_assert(
        $field('message') === 'Bitte um Rückruf'
            && $field('answers') === '{"topic":"Beratung","slots":[1,2]}'
            && $field('legacy_list') === '["Erika","Muster"]'
            && $field('legacy_text') === 'Alt'
            && $field('legacy_cycle') === $legacyCycle,
        'Privacy export keeps scalar, JSON and legacy metadata output.'
    );

    $codecSource = (string)file_get_contents(WPCB_DIR . 'includes/Booking/BookingMetaCodec.php');
    wpcb_meta_storage_assert(
        strpos($codecSource, "unserialize(\$serialized, ['allowed_classes' => false])") !== false,
        'Legacy metadata is unserialized with allowed_classes => false.'
    );
    foreach (['includes/Booking/BookingRepository.php', 'includes/Privacy/PrivacyService.php'] as $file) {
        wpcb_meta_storage_assert(
            !preg_match('/\b(maybe_)?unserialize\s*\(/', (string)file_get_contents(WPCB_DIR . $file)),
            $file . ' reads booking metadata only through BookingMetaCodec.'
        );
    }
} finally {
    if ($bookingId > 0) {
        $wpdb->delete($metaTable, ['booking_id' => $bookingId]);
        $wpdb->delete($p . 'booking_status_log', ['booking_id' => $bookingId]);
        $wpdb->delete($p . 'bookings', ['id' => $bookingId]);
    }
}

WP_CLI::success('Booking metadata storage smoke test passed.');
