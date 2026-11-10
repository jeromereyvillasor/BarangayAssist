<?php

namespace App\Support;

/**
 * The API URL versions, in one place.
 *
 * - /api/v1 is the official prefix. Every route in routes/api.php is served there.
 * - /api is a temporary, deprecated alias of v1 (the URLs used before versioning).
 *   It serves the same route definitions and adds the Deprecation and Link headers
 *   (see DeprecatedApiAlias). No removal date has been set; a Sunset header will
 *   announce one when it is approved.
 *
 * A future breaking change would add /api/v2 with its own route file for only the
 * endpoints that change; the rest of v1 stays as it is.
 */
final class ApiVersion
{
    /** The official API prefix, without slashes. */
    public const PREFIX = 'api/v1';

    /** The deprecated, unversioned alias of the current version. */
    public const LEGACY_PREFIX = 'api';

    /**
     * When the /api alias was deprecated, as approved by the project owner.
     * The single source for the RFC 9745 Deprecation header (legacyDeprecationHeader()).
     */
    public const LEGACY_DEPRECATED_AT = '2026-11-10T00:00:00+08:00';

    /**
     * The RFC 9745 Deprecation header value: a Structured Field Date, "@" followed
     * by Unix seconds. For LEGACY_DEPRECATED_AT this is "@1794240000".
     */
    public static function legacyDeprecationHeader(): string
    {
        return '@'.(new \DateTimeImmutable(self::LEGACY_DEPRECATED_AT))->getTimestamp();
    }

    /** A path under the official prefix: path('staff/concerns') is "/api/v1/staff/concerns". */
    public static function path(string $path): string
    {
        return '/'.self::PREFIX.'/'.ltrim($path, '/');
    }
}
