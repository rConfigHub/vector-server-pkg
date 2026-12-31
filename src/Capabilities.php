<?php

namespace Rconfig\VectorServer;

/**
 * What this package release supports, for the host app to check (RCO-2756).
 *
 * The app can ask here instead of reading the package's source or version. Releases up
 * to v2.0.17 have no such class, so check class_exists() first. Never rename or remove
 * a capability once released.
 */
final class Capabilities
{
    /** Agents take connection values from the device's driver profile (since v2.0.17). */
    public const DRIVER_CONNECTION_VALUES = 'driver_connection_values';

    /** The connect wait is sent to agents apart from the read wait (since v2.0.18). */
    public const SEPARATE_CONNECT_TIMEOUT = 'separate_connect_timeout';

    /** Uploads and failures for an already processed job are ignored (since v2.0.18). */
    public const PROCESSED_JOB_GUARD = 'processed_job_guard';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [
            self::DRIVER_CONNECTION_VALUES,
            self::SEPARATE_CONNECT_TIMEOUT,
            self::PROCESSED_JOB_GUARD,
        ];
    }

    public static function supports(string $capability): bool
    {
        return in_array($capability, self::all(), true);
    }
}
