<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Generator;

use InvalidArgumentException;

use function array_chunk;
use function array_map;
use function base64_decode;
use function base64_encode;
use function explode;
use function function_exists;
use function gzdeflate;
use function gzinflate;
use function implode;
use function is_array;
use function is_string;
use function preg_match;
use function substr;
use function unserialize;

/**
 * Compact form of the processed types configuration.
 *
 * The configuration of all types is only needed to generate the type classes. As a container
 * parameter it is copied several times while the container is compiled and it is part of the
 * dumped container: it is parsed with it wherever OPcache does not help (console, first request
 * after a deploy) and is what makes the container file big on large schemas.
 *
 * Packed, it is one short string made of independent chunks of types, so that the generator can
 * decode a few types at a time instead of holding the whole configuration.
 *
 * @internal
 */
final class TypesConfigPacker
{
    public const TYPES_PER_CHUNK = 100;

    private const DEFLATED = 'z:';
    private const PLAIN = 's:';
    private const SEPARATOR = ',';

    public static function pack(array $config): string
    {
        return self::encode(self::serializeChunks($config));
    }

    /**
     * Splits the configuration in chunks of types, each one serialized.
     *
     * @return list<string>
     */
    public static function serializeChunks(array $config): array
    {
        // an empty configuration is one empty chunk: an empty string is never a packed configuration
        return array_map('serialize', array_chunk($config, self::TYPES_PER_CHUNK, true) ?: [[]]);
    }

    /**
     * @param list<string> $serializedChunks as returned by self::serializeChunks()
     */
    public static function encode(array $serializedChunks): string
    {
        $chunks = [];
        foreach ($serializedChunks as $serialized) {
            if (function_exists('gzdeflate') && false !== $deflated = gzdeflate($serialized, 6)) {
                $chunks[] = self::DEFLATED.base64_encode($deflated);
            } else {
                $chunks[] = self::PLAIN.base64_encode($serialized);
            }
        }

        return implode(self::SEPARATOR, $chunks);
    }

    /**
     * @param mixed $value
     */
    public static function isPacked($value): bool
    {
        return is_string($value) && 1 === preg_match('#^[zs]:[A-Za-z0-9+/=]#', $value);
    }

    public static function unpack(string $packed): array
    {
        $config = [];
        foreach (self::unpackChunks($packed) as $chunk) {
            $config += $chunk;
        }

        return $config;
    }

    /**
     * Decodes one chunk of types after the other.
     *
     * @return iterable<int, array<string, array>>
     */
    public static function unpackChunks(string $packed): iterable
    {
        foreach (explode(self::SEPARATOR, $packed) as $chunk) {
            yield self::decode($chunk);
        }
    }

    private static function decode(string $chunk): array
    {
        $payload = base64_decode(substr($chunk, 2), true);
        $format = substr($chunk, 0, 2);

        if (self::DEFLATED === $format && false !== $payload) {
            if (!function_exists('gzinflate')) {
                throw new InvalidArgumentException('The types configuration was packed with the zlib extension, which is not available.');
            }
            $payload = @gzinflate($payload);
        } elseif (self::PLAIN !== $format) {
            $payload = false;
        }

        $config = false === $payload ? false : @unserialize($payload);

        if (!is_array($config)) {
            throw new InvalidArgumentException('The packed types configuration is corrupted.');
        }

        return $config;
    }
}
