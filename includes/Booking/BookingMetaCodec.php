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
        $budget = strlen($serialized);
        return self::isPlainData($value, $budget) ? $value : $stored;
    }

    /**
     * Accept only scalars, null and arrays of them. Without shared references
     * a value never has more nodes than its serialized form has bytes, so the
     * budget stops reference cycles without rejecting ordinary data.
     *
     * @param mixed $value
     */
    private static function isPlainData($value, int &$budget): bool {
        if (--$budget < 0 || is_object($value)) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::isPlainData($item, $budget)) {
                    return false;
                }
            }
        }
        return true;
    }
}
