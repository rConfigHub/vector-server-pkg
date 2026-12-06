<?php

namespace Rconfig\VectorServer\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Traits\RespondsWithHttpStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Rconfig\VectorServer\Jobs\HubServiceActionJob;
use Rconfig\VectorServer\Jobs\InstallVectorHubJob;
use Rconfig\VectorServer\Jobs\SyncHubCertsJob;
use Rconfig\VectorServer\Models\Agent;
use Rconfig\VectorServer\Models\AgentLog;
use Rconfig\VectorServer\Models\VectorHubInstall;
use Rconfig\VectorServer\Services\LiveChannelStatusService;
use Rconfig\VectorServer\Services\VectorHubClient;
use Rconfig\VectorServer\Services\VectorHubCtl;
use Rconfig\VectorServer\Services\VectorHubHelperCheck;

/**
 * SPA-facing Vector Hub management (RCO-744 Phase 2). Stage A is read-only:
 * report whether the hub is installed/configured and whether it is healthy.
 * Install + logs land in Stage B.
 */
class VectorHubManagementController extends Controller
{
    use RespondsWithHttpStatus;

    public function status(VectorHubClient $hub, VectorHubHelperCheck $helper, VectorHubCtl $ctl)
    {
        $this->authorize('agent.view');

        $helperProblems = $helper->problems();

        $installed = $hub->isInstalled();
        $configured = $hub->isConfigured();
        $clientCertsOk = $hub->clientCertsPresent();
        $healthy = $configured ? $hub->health() : false;

        // Distinguish "the mTLS client material Laravel presents to the hub is
        // missing" from a bare "not responding": the former is self-healable by
        // re-copying from the hub's tls dir (SyncHubCertsJob), the latter is not.
        $certsMissing = $installed && $configured && ! $clientCertsOk;

        $agents = [];
        $connectedAgents = null;
        if ($healthy) {
            $reported = $hub->agents();
            if (is_array($reported)) {
                $connectedAgents = count($reported);

                $ids = array_filter(array_map(static fn ($a) => (int) ($a['agent_id'] ?? 0), $reported));
                $names = $ids ? Agent::whereIn('id', $ids)->pluck('name', 'id') : collect();

                foreach ($reported as $a) {
                    $id = (int) ($a['agent_id'] ?? 0);
                    $agents[] = [
                        'agent_id' => $a['agent_id'] ?? null,
                        'name' => $names[$id] ?? null,
                        'connected_at' => $a['connected_at'] ?? null,
                        'last_seen' => $a['last_seen'] ?? null,
                        'rtt_ms' => $a['rtt_ms'] ?? null,
                        'streams' => $a['streams'] ?? null,
                        'remote_addr' => $a['remote_addr'] ?? null,
                    ];
                }
            }
        }

        return $this->successResponse('Vector Hub status', [
            'installed' => $installed,
            'configured' => $configured,
            'healthy' => $healthy,
            'client_certs_ok' => $clientCertsOk,
            'certs_missing' => $certsMissing,
            'connected_agents' => $connectedAgents,
            'agents' => $agents,
            'api_url' => config('vector-server.hub.api_url'),
            'tunnel_url' => config('vector-server.hub.tunnel_url'),
            'app_url' => config('app.url'),
            'ssh_idle_timeout' => $this->sshIdleTimeout(),
            'helper_installed' => $helperProblems === [],
            'helper_problems' => $helperProblems,
            'helper_fix' => $ctl->usesSystemd() ? 'On the server, run: ' . $ctl->rootCommand('upgrade') : VectorHubHelperCheck::FIX,
            // RCO-1738: 'systemd' on rConfig V9. Install and uninstall then run
            // on the server; the UI shows the root command instead of queuing.
            'control_mode' => $ctl->mode(),
            'install_command' => $ctl->usesSystemd() ? $ctl->rootCommand('install') : null,
            'uninstall_command' => $ctl->usesSystemd() ? $ctl->rootCommand('uninstall') : null,
        ]);
    }

    /** Interactive-SSH idle timeout in minutes (0 = never); 5 if unset. */
    private function sshIdleTimeout(): int
    {
        try {
            if (Schema::hasColumn('settings', 'vector_ssh_idle_timeout')) {
                $raw = Setting::query()->value('vector_ssh_idle_timeout');
                if ($raw !== null) {
                    return max(0, (int) $raw);
                }
            }
        } catch (\Throwable $e) {
            // fall through to the default
        }

        return 5;
    }

    /**
     * Set the interactive-SSH idle timeout (minutes; 0 disables it). Persisted
     * on the global settings row so both the Hub page and the Settings page —
     * and the vector:access CLI — read one value.
     */
    public function setSshTimeout(Request $request)
    {
        $this->authorize('agent.update');

        $validated = $request->validate([
            'minutes' => ['required', 'integer', 'min:0', 'max:1440'],
        ]);

        $setting = Setting::query()->first();
        if ($setting) {
            $setting->vector_ssh_idle_timeout = $validated['minutes'];
            $setting->save();
        }

        return $this->successResponse('SSH idle timeout updated.', ['ssh_idle_timeout' => (int) $validated['minutes']]);
    }

    /**
     * All agents with their live-channel desired-state and current connection
     * status — so the UI can show connected agents AND ones that are enabled
     * but not connected, or not yet enabled (with an Enable action).
     */
    public function agents(Request $request, VectorHubClient $hub)
    {
        $this->authorize('agent.view');

        $connected = [];
        if ($hub->isConfigured() && $hub->health()) {
            $reported = $hub->agents();
            if (is_array($reported)) {
                foreach ($reported as $a) {
                    $connected[(int) ($a['agent_id'] ?? 0)] = $a;
                }
            }
        }

        $perPage = min(100, max(5, (int) $request->integer('perPage', 15)));
        $search = trim((string) $request->query('q', ''));

        $paginator = Agent::query()
            ->where('id', '>', 1) // hide the default vector-server agent (id 1)
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search) {
                $w->where('name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%");
            }))
            ->orderByDesc('live_channel_enabled') // enabled agents first, then disabled
            ->orderBy('name')
            ->paginate($perPage, ['id', 'name', 'live_channel_enabled']);

        $agents = collect($paginator->items())->map(function ($agent) use ($connected) {
            $c = $connected[$agent->id] ?? null;

            return [
                'id' => $agent->id,
                'name' => $agent->name,
                'live_channel_enabled' => (bool) $agent->live_channel_enabled,
                'connected' => $c !== null,
                'rtt_ms' => $c['rtt_ms'] ?? null,
                'connected_at' => $c['connected_at'] ?? null,
                'last_seen' => $c['last_seen'] ?? null,
            ];
        });

        return $this->successResponse('Vector Hub agents', [
            'agents' => $agents,
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * Lightweight live-channel status for polling (RCO-1605). Refresh from the
     * hub (cached ~10s, so polling is cheap) and return each connected agent's
     * state plus whether the hub itself was reachable, so the UI can update
     * without a page reload and show a distinct "unknown" state (rather than a
     * misleading "disconnected") when the hub cannot be reached.
     */
    public function liveStatus(LiveChannelStatusService $status)
    {
        $this->authorize('agent.view');

        $snapshot = $status->refresh();

        $agents = collect($snapshot['statuses'])
            ->filter(fn ($s) => (int) ($s['agent_id'] ?? 0) > 1) // hide the default vector-server agent (id 1)
            ->map(fn ($s) => [
                'id' => (int) $s['agent_id'],
                'connected' => (bool) ($s['live'] ?? false),
                'rtt_ms' => $s['rtt_ms'] ?? null,
                'last_seen' => $s['last_seen'] ?? null,
            ])
            ->values();

        return $this->successResponse('Vector Hub live status', [
            'hub_reachable' => $snapshot['reachable'],
            'checked_at' => $snapshot['checked_at'],
            'agents' => $agents,
        ]);
    }

    /**
     * Restart (or start, if stopped) the vector-hub service. Runs through the
     * root-owned wrapper (HubServiceActionJob); poll the result through
     * installStatus().
     */
    public function restartService(Request $request, VectorHubHelperCheck $helper, VectorHubCtl $ctl)
    {
        $this->authorize('agent.update');

        if ($response = $this->helperMissingResponse($helper, $ctl)) {
            return $response;
        }

        $record = VectorHubInstall::create([
            'status' => 'queued',
            'user_id' => optional($request->user())->id,
        ]);
        HubServiceActionJob::dispatch($record->id, 'restart');

        return $this->successResponse('Vector Hub restart queued.', ['id' => $record->id]);
    }

    /**
     * Self-heal the Laravel-side hub client certificates. Re-copies the CA +
     * client cert/key from the hub's tls dir into storage/app/vector-hub. The
     * Horizon worker reads the source through the vector-hub group, with no
     * sudo. Poll the result through installStatus().
     */
    public function resyncCerts(Request $request, VectorHubClient $hub, VectorHubHelperCheck $helper, VectorHubCtl $ctl)
    {
        $this->authorize('agent.update');

        if (! $hub->isInstalled()) {
            return $this->failureResponse('Vector Hub is not installed.', 422);
        }

        // The re-sync reads the hub's certs through the vector-hub group, which
        // the same helper command sets up, so it waits for the helper too.
        if ($response = $this->helperMissingResponse($helper, $ctl)) {
            return $response;
        }

        $record = VectorHubInstall::create([
            'status' => 'queued',
            'user_id' => optional($request->user())->id,
        ]);
        SyncHubCertsJob::dispatch($record->id);

        return $this->successResponse('Certificate re-sync queued.', ['id' => $record->id]);
    }

    /** Enable or disable the live channel (desired state) for one agent. */
    public function setAgentLiveChannel($id, Request $request)
    {
        $this->authorize('agent.update');

        $validated = $request->validate(['enabled' => ['required', 'boolean']]);

        $agent = Agent::findOrFail($id);
        $agent->live_channel_enabled = $validated['enabled'];
        $agent->save();

        AgentLog::create([
            'agent_id' => $agent->id,
            'executed_at' => now(),
            'log_level' => 'INFO',
            'message' => "Live channel {$this->onOff($validated['enabled'])} for agent {$agent->name}",
            'operation' => 'live_channel_' . ($validated['enabled'] ? 'enabled' : 'disabled'),
            'entity_type' => 'Agent',
            'entity_id' => $agent->id,
        ]);

        return $this->successResponse(
            "Live channel {$this->onOff($validated['enabled'])} for {$agent->name}.",
            ['id' => $agent->id, 'live_channel_enabled' => $agent->live_channel_enabled]
        );
    }

    /**
     * A 422 naming the problem and the fix when the root-owned helper is not
     * ready, so an action is never queued only to fail in Horizon. Null when
     * the helper is ready. Sudo mode keeps the 2.0.13 message (RCO-2164).
     */
    private function helperMissingResponse(VectorHubHelperCheck $helper, VectorHubCtl $ctl)
    {
        $problems = $helper->problems();

        if ($problems === []) {
            return null;
        }

        $message = $ctl->usesSystemd() ? $helper->failureMessageFor($problems) : VectorHubHelperCheck::failureMessage($problems);

        return $this->failureResponse($message, 422);
    }

    /**
     * The root-only command for an action, for the operator to run on the
     * server (RCO-2164). This is the normal path in systemd mode, so it is a
     * 200 and nothing is queued; 422 stays for bad options. `root_command`
     * lets the UI show it to copy.
     *
     * @param  array<int,string>  $flags
     */
    private function rootStepResponse(VectorHubCtl $ctl, string $action, array $flags = [])
    {
        $command = $ctl->rootCommand($action, $flags);

        return response()->json([
            'success' => true,
            'message' => "Vector Hub {$action} needs root on this server, so it is not run from the web interface. On the server, run: {$command}",
            'root_command' => $command,
        ]);
    }

    private function onOff(bool $enabled): string
    {
        return $enabled ? 'enabled' : 'disabled';
    }

    /**
     * Queue an install. InstallVectorHubJob runs it through the root-owned
     * wrapper (`sudo -n`); the web user cannot install a system service itself.
     * Every operator flag is validated here with the same rules the wrapper
     * applies, so a bad value is a 422 here rather than a failed run.
     */
    public function install(Request $request, VectorHubHelperCheck $helper, VectorHubCtl $ctl)
    {
        $this->authorize('agent.update');

        // RCO-1738: on rConfig V9 the install needs root, so it is not queued.
        // The flags are still validated below and returned as the command to run.
        if (! $ctl->isRootOnly('install') && ($response = $this->helperMissingResponse($helper, $ctl))) {
            return $response;
        }

        $validated = $request->validate([
            'rconfig_url' => ['required', 'url', 'max:255', 'regex:#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~/-]*)?$#'],
            'tunnel_host' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/'],
            'auth_ca' => ['nullable', 'string', 'max:1024'],
            'tunnel_cert' => ['nullable', 'string', 'max:1024'],
            'tunnel_key' => ['nullable', 'string', 'max:1024'],
            'hub_bin' => ['nullable', 'string', 'max:1024'],
            // RCO-1794: removed. The binary and its checksum came over the same
            // unverified connection, so the checksum proved nothing.
            'insecure_download' => ['sometimes', 'declined'],
        ], [
            'rconfig_url.regex' => 'The rConfig URL must be a plain http(s) address: host, optional port and path, no query string or credentials.',
            'insecure_download.declined' => 'Skipping TLS verification for the hub download is no longer supported.',
        ]);

        // File-path flags must be absolute, plainly-named, and actually exist.
        // The wrapper reads them as the web user, so they must be readable here.
        foreach (['auth_ca', 'tunnel_cert', 'tunnel_key', 'hub_bin'] as $field) {
            if (! empty($validated[$field])) {
                $path = $validated[$field];
                if (! preg_match('#^/[A-Za-z0-9._/-]+$#', $path)
                    || preg_match('#(^|/)\.{1,2}(/|$)|//|/$#', $path)
                    || ! is_file($path)
                    || ! is_readable($path)) {
                    return $this->failureResponse("Invalid, missing or unreadable file for {$field}.", 422);
                }
            }
        }
        if (! empty($validated['tunnel_cert']) !== ! empty($validated['tunnel_key'])) {
            return $this->failureResponse('tunnel_cert and tunnel_key must be provided together.', 422);
        }

        // Build the argv flag list — discrete args, never a shell string.
        $args = ['--rconfig-url', $validated['rconfig_url'], '--tunnel-host', $validated['tunnel_host']];
        if (! empty($validated['auth_ca'])) {
            array_push($args, '--auth-ca', $validated['auth_ca']);
        }
        if (! empty($validated['tunnel_cert'])) {
            array_push($args, '--tunnel-cert', $validated['tunnel_cert'], '--tunnel-key', $validated['tunnel_key']);
        }
        if (! empty($validated['hub_bin'])) {
            array_push($args, '--hub-bin', $validated['hub_bin']);
        }

        if ($ctl->isRootOnly('install')) {
            return $this->rootStepResponse($ctl, 'install', $args);
        }

        $install = VectorHubInstall::create([
            'status' => 'queued',
            'user_id' => optional($request->user())->id,
        ]);
        InstallVectorHubJob::dispatch($install->id, $args);

        return $this->successResponse('Vector Hub install queued.', ['id' => $install->id]);
    }

    /**
     * Queue a complete uninstall (stop the service, remove the binary, certs,
     * config, service account, and clear the rConfig .env keys). Runs the
     * wrapper's uninstall action through InstallVectorHubJob.
     */
    public function uninstall(Request $request, VectorHubHelperCheck $helper, VectorHubCtl $ctl)
    {
        $this->authorize('agent.update');

        if ($ctl->isRootOnly('uninstall')) {
            return $this->rootStepResponse($ctl, 'uninstall');
        }

        if ($response = $this->helperMissingResponse($helper, $ctl)) {
            return $response;
        }

        $install = VectorHubInstall::create([
            'status' => 'queued',
            'user_id' => optional($request->user())->id,
        ]);
        InstallVectorHubJob::dispatch($install->id, [], 'uninstall');

        return $this->successResponse('Vector Hub uninstall queued.', ['id' => $install->id]);
    }

    /** Poll an install/uninstall run's progress/output. */
    public function installStatus($id)
    {
        $this->authorize('agent.view');

        $install = VectorHubInstall::findOrFail($id);

        return $this->successResponse('Install status', [
            'id' => $install->id,
            'status' => $install->status,
            'exit_code' => $install->exit_code,
            'service_status' => $install->service_status,
            'output' => $install->output,
            'finished_at' => $install->finished_at,
        ]);
    }
}
