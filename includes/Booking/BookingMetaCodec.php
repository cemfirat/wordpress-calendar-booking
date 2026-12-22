<?php
namespace Wpcb\Booking;

/**
 * Storage format of wpcb_booking_meta.meta_value.
 *
 * Booking metadata contains visitor-supplied form text, so reading it back
 * must never create PHP objects, whatever the stored text looks like.
 */
final class BookingMetaCodec {
    /**
     * @param mixed $value
     * @return string|false
     */
    public static function encode($value) {
        if (!is_scalar($value)) {
            return wp_json_encode($value);
        }
        // As in WordPress metadata, text that merely looks serialized is
        // serialized once more so it is read back as the same text.
        return maybe_serialize((string)$value);
    }

    /**
     * @param mixed $stored
     * @return mixed
     */
    public static function decode($stored) {
        $decoded = json_decode((string)$stored, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }
        return self::maybeUnserialize($stored);
    }

    /**
     * maybe_unserialize() for legacy serialized scalars and arrays that never
     * instantiates a class. Stored text that contains an object is returned
     * unchanged instead.
     *
     * @param mixed $stored
     * @return mixed
     */
    public static function maybeUnserialize($stored) {
        if (!is_serialized($stored)) {
            return $stored;
        }
        $serialized = trim($stored);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- allowed_classes=false never instantiates or autoloads classes; malformed values yield false like maybe_unserialize().
        $value = @unserialize($serialized, ['allowed_classes' => false]);
        return self::isPlainData($value, strlen($serialized)) ? $value : $stored;
    }

    /**
     * Accept only scalars, null and arrays of them, checked without recursion.
     * Every array element costs one unit of budget before it is queued, so
     * work and queue size stay below the serialized byte length even for
     * shared references or cycles. Data without shared references never has
     * more elements than its serialized form has bytes.
     *
     * @param mixed $value
     */
    private static function isPlainData($value, int $budget): bool {
        $pending = [$value];
        while ($pending) {
            $current = array_pop($pending);
            if (is_object($current)) {
                return false;
            }
            if (!is_array($current)) {
                continue;
            }
            foreach ($current as $item) {
                if (--$budget < 0) {
                    return false;
                }
                $pending[] = $item;
            }
        }
        return true;
    }
}
