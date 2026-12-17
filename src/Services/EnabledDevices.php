<?php

namespace Rconfig\VectorServer\Services;

use App\Models\Device;

/**
 * Single definition of "not manually disabled" for the agent flow (RCO-2476).
 *
 * devices.status is nullable, and the host treats NULL as enabled, so this is
 * "status IS NULL OR status != 100". Inlined here instead of Device::scopeNotDisabled()
 * because that scope drops NULL rows and may be missing on older V8 Pro versions.
 */
class EnabledDevices
{
    public static function apply($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('status')->orWhere('status', '!=', Device::STATUS_DISABLED);
        });
    }
}
