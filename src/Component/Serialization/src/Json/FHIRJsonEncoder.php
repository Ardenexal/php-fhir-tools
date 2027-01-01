<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Json;

use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * JSON encoder whose decoded arrays still say which values were JSON objects (#279).
 *
 * `json_decode(..., true)` turns `{}` and `{"0": …}` into PHP lists, so the reader took them for JSON
 * arrays. Those objects, and only those, get a marker key here. Every other document decodes exactly
 * as Symfony's JsonEncoder decodes it.
 */
final class FHIRJsonEncoder implements EncoderInterface, DecoderInterface
{
    /** Key that marks an object. The normalizers skip keys that start with `@`. */
    public const OBJECT_MARKER = '@object';

    public function __construct(private readonly JsonEncoder $inner = new JsonEncoder())
    {
    }

    public function encode(mixed $data, string $format, array $context = []): string
    {
        return $this->inner->encode($data, $format, $context);
    }

    public function supportsEncoding(string $format): bool
    {
        return $this->inner->supportsEncoding($format);
    }

    public function decode(string $data, string $format, array $context = []): mixed
    {
        $decoded = $this->inner->decode($data, $format, $context);

        // `{}` or a first key of "0", the only objects that decode to a list. A match inside a string
        // costs a second decode and nothing else.
        if (preg_match('/\{\s*(?:\}|"(?:0|\\\\u0030)"\s*:)/', $data) !== 1) {
            return $decoded;
        }

        $objects = json_decode($data, false);

        return $objects === null ? $decoded : self::mark($decoded, $objects);
    }

    public function supportsDecoding(string $format): bool
    {
        return $this->inner->supportsDecoding($format);
    }

    /**
     * The same value with every marker taken out, for input a model keeps as a raw array.
     */
    public static function withoutMarkers(mixed $decoded): mixed
    {
        if (!is_array($decoded)) {
            return $decoded;
        }

        unset($decoded[self::OBJECT_MARKER]);

        return array_map(self::withoutMarkers(...), $decoded);
    }

    /**
     * Mark each object in $source that reads as a list in $decoded, the same document decoded to arrays.
     */
    private static function mark(mixed $decoded, mixed $source): mixed
    {
        if (!is_array($decoded)) {
            return $decoded;
        }

        foreach ($source as $key => $child) {
            if (is_array($child) || is_object($child)) {
                $decoded[$key] = self::mark($decoded[$key], $child);
            }
        }

        if (is_object($source) && array_is_list($decoded)) {
            $decoded[self::OBJECT_MARKER] = true;
        }

        return $decoded;
    }
}
