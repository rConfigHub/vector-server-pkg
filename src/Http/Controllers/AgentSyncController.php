<?php

namespace Rconfig\VectorServer\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Notifications\AgentStatusNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Rconfig\VectorServer\Jobs\UpdateAgentDevicesStatusJob;
use Rconfig\VectorServer\Models\Agent;
use Rconfig\VectorServer\Models\AgentLog;
use Rconfig\VectorServer\Services\EnabledDevices;

class AgentSyncController extends Controller
{
    protected $agent;

    public function status()
    {
        return response()->json(['status' => 'Agent Sync API is working']);
    }

    public function sync(Request $request)
    {
        $this->agent = Agent::where('id', app('agent_id'))->first();

        if (! $this->agent) {
            return response()->json(['error' => 'Agent not found'], 404);
        }

        // Check if agent is admin disabled
        if (! $this->agent->is_admin_enabled) {
            return response()->json(['error' => 'Agent is disabled by admin'], 403);
        }

        $wasDown = $this->agent->status == Agent::STATUS_DOWN; // Track if agent was previously down
        $previousCheckInAt = $this->agent->last_check_in_at;

        // Use database transaction to ensure atomicity
        DB::transaction(function () use ($wasDown, $request) {
            $this->agent->last_check_in_at = now()->format('Y-m-d H:i:s');
            $this->agent->missed_checkins = 0;
            $this->agent->next_scheduled_checkin_at = now()->addSeconds($this->agent->checkin_interval)->format('Y-m-d H:i:s');
            $this->agent->status = Agent::STATUS_HEALTHY;
            $this->agent->reported_version = $request->input('reported_version');
            $reportedPlatform = $request->input('reported_platform');
            $this->agent->reported_platform = $reportedPlatform;
            $this->agent->platform = $reportedPlatform;
            // Agents before 2.0.1 don't send it, which leaves the status null (RCO-2020).
            if (Agent::supportsSourceAddress()) {
                $reportedStatus = $request->input('source_address_status');
                $this->agent->reported_source_address_status = in_array($reportedStatus, Agent::SOURCE_ADDRESS_STATUSES, true) ? $reportedStatus : null;
            }
            $this->agent->save();

            // If agent was down and now recovered, trigger device status recovery
            if ($wasDown) {
                $this->triggerDeviceRecovery();
            }

            $this->log_checkin($wasDown);
        });

        // Hide sensitive data before returning
        $deviceIds = $this->agent->devices()->orderBy('id')->pluck('id')->toArray();

        // Checksum covers enabled devices only, matching GET /devices, so disabling
        // or enabling a device makes the agent reload its list (RCO-2476).
        $checksumIds = EnabledDevices::apply($this->agent->devices())
            ->orderBy('id')
            ->pluck('id')
            ->toArray();
        $deviceChecksum = empty($checksumIds) ? '' : md5(implode(',', $checksumIds));

        // Recovery notification fires after the transaction commits (RCO-1595)
        if ($wasDown) {
            $this->notifyAgentRecovered(count($deviceIds), $previousCheckInAt);
        }

        $response = $this->agent->makeHidden(['srcip', 'api_token']);
        $response = $response->toArray();
        $response['device_checksum'] = $deviceChecksum;
        // Live channel bootstrap (RCO-744): same trick as the restart
        // signal — desired state rides the existing poll, no new inbound
        // path to the agent.
        $response['live_channel'] = [
            'enabled' => (bool) $this->agent->live_channel_enabled,
            'hub_url' => config('vector-server.hub.tunnel_url'),
        ];

        return response()->json($response);
    }

    /**
     * Trigger device status recovery when agent comes back online
     */
    private function triggerDeviceRecovery()
    {
        if ($this->agent->devices()->count() > 0) {
            // Dispatch job to recover device statuses
            dispatch(new UpdateAgentDevicesStatusJob(
                $this->agent->id,
                1, // Healthy status
                'Agent has recovered'
            ))->onQueue('rConfigDefault');
        }
    }

    /**
     * Raise the agent recovered notification. Guarded so an older core without
     * the notifier, or a notification failure, never fails the agent's sync.
     */
    private function notifyAgentRecovered(int $deviceCount, $previousCheckInAt)
    {
        $notifierClass = AgentStatusNotifier::class;
        if (! class_exists($notifierClass)) {
            return;
        }

        try {
            (new $notifierClass)->notifyAgentRecovered((int) $this->agent->id, $deviceCount, $previousCheckInAt);
        } catch (\Throwable $e) {
            \Log::error("Failed to send agent recovered notification for {$this->agent->name}: {$e->getMessage()}");
        }
    }

    /**
     * Log the check-in event
     */
    private function log_checkin($wasRecovering = false)
    {
        $msg = $wasRecovering
            ? "Agent {$this->agent->name} has RECOVERED and checked in"
            : "Agent {$this->agent->name} has checked in";

        $logLevel = $wasRecovering ? 'INFO' : 'DEBUG';

        AgentLog::insert([
            'agent_id' => $this->agent->id,
            'executed_at' => now(),
            'log_level' => $logLevel,
            'message' => $msg,
            'operation' => 'agent_checkin',
            'context_data' => json_encode([
                'was_recovering' => $wasRecovering,
                'missed_checkins_reset' => true,
            ]),
            'entity_type' => 'AgentSyncController',
            'entity_id' => null,
            'correlation_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
