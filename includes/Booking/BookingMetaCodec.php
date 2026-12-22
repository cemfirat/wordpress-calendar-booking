<?php
namespace Wpcb\Booking;

/**
 * Storage format of wpcb_booking_meta.meta_value.
 *
 * Booking metadata contains visitor-supplied form text, so reading it back
 * must never create PHP objects or load PHP classes, whatever the stored
 * text looks like.
 */
final class BookingMetaCodec {
    /**
     * One null, bool, int, float, string-header, array-header or reference
     * record, written exactly as in PHP's unserialize() grammar.
     */
    private const PLAIN_RECORD = '/\G(?:N;|b:[01];|i:[+-]?[0-9]+;'
        . '|d:(?:NAN|-?INF|[+-]?(?:[0-9]+|[0-9]*\.[0-9]+|[0-9]+\.[0-9]*)(?:[eE][+-]?[0-9]+)?);'
        . '|[Rr]:[0-9]+;|s:([0-9]+):"|a:([0-9]+):\{)/';

    /**
     * Start of an object, custom-serialized, enum or escaped-string record.
     */
    private const OTHER_RECORD = '/\G[CEOS]:/';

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
     * instantiates, looks up or autoloads a class. Stored text that contains
     * any other record (object, custom-serialized, enum or escaped string),
     * also nested in an array, is returned unchanged instead.
     *
     * @param mixed $stored
     * @return mixed
     */
    public static function maybeUnserialize($stored) {
        if (!is_serialized($stored)) {
            return $stored;
        }
        $serialized = trim($stored);
        $plain = self::scanPlainValue($serialized);
        if ($plain === null) {
            // Malformed before any other record type: unserialize() would fail.
            return false;
        }
        if (!$plain) {
            return $stored;
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- scanPlainValue() lets only scalar, string, array and reference records through; allowed_classes=false remains a second safeguard; invalid keys or references yield false like maybe_unserialize().
        $value = @unserialize($serialized, ['allowed_classes' => false]);
        return self::isPlainData($value, strlen($serialized)) ? $value : $stored;
    }

    /**
     * Reads the first serialized value with the grammar of PHP's unserialize()
     * before unserialize() itself runs, because PHP 8.1+ looks up enum
     * classes, and thereby calls autoloaders, even with allowed_classes =>
     * false. String contents are skipped by their declared byte length, so
     * strings that merely contain record-like text stay readable. Bytes after
     * the first complete value are ignored, as unserialize() ignores them.
     * Nested arrays are tracked with a counter stack instead of recursion and
     * every step consumes input, so the work stays linear in the text length.
     *
     * @return bool|null true if the value consists only of null, bool, int,
     *     float, string, array and reference records; false as soon as any
     *     other record type is reached; null if the text is malformed before.
     */
    private static function scanPlainValue(string $data): ?bool {
        $length = strlen($data);
        $pos = 0;
        // Records still expected per open level; level 0 is the whole value.
        $expected = [1];
        while ($expected) {
            $level = count($expected) - 1;
            if ($expected[$level] === 0) {
                array_pop($expected);
                if ($expected) {
                    if ($pos >= $length || $data[$pos] !== '}') {
                        return null;
                    }
                    ++$pos;
                }
                continue;
            }
            --$expected[$level];
            if (!preg_match(self::PLAIN_RECORD, $data, $record, PREG_UNMATCHED_AS_NULL, $pos)) {
                return preg_match(self::OTHER_RECORD, $data, $record, 0, $pos) ? false : null;
            }
            $pos += strlen($record[0]);
            if (isset($record[1])) {
                $size = (int)$record[1];
                if ($size > $length - $pos - 2 || substr($data, $pos + $size, 2) !== '";') {
                    return null;
                }
                $pos += $size + 2;
            } elseif (isset($record[2])) {
                // Every element needs several bytes, so larger counts are malformed.
                $count = (int)$record[2];
                if ($count > $length - $pos) {
                    return null;
                }
                $expected[] = 2 * $count;
            }
        }
        return true;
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
