<?php

namespace Rconfig\VectorServer\Services\AgentQueue;

use App\Services\Connections\Params\DeviceParams;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Rconfig\VectorServer\Models\AgentQueue;
use Rconfig\VectorServer\Services\AgentTaskRuns\RunTrackerService;

class QueueHandler
{
    public function create_from_device(array $device, array $taskContext = [])
    {
        $deviceId = $device['id'] ?? null;
        $commands = $device['commands'] ?? [];

        // No resolvable commands means nothing can be dispatched to the agent. Report it
        // loudly instead of iterating an empty/undefined key and returning success having
        // written no rows (RCO-1254 #1).
        if (! is_array($commands) || $commands === []) {
            $logmsg = 'No commands to queue for device ID: ' . $deviceId . ' - its category has no commands, so nothing was dispatched to the agent.';
            activityLogIt(__CLASS__, __FUNCTION__, 'error', $logmsg, 'connection', '', '', 'agent_queue', $deviceId);

            return false;
        }

        try {
            $yamlContents = (array) (new DeviceParams($device))->getAllDeviceParams();
            unset($yamlContents['deviceparams']);

            $created = 0;

            foreach ($commands as $command) {

                // convert $device['device_enable_password'] to emptry string if bool or null
                if (is_bool($device['device_enable_password']) || is_null($device['device_enable_password'])) {
                    $device['device_enable_password'] = '';
                }

                $connection_params = $this->buildConnectionParams($yamlContents, $device, $command);

                $ulid = Str::ulid()->toBase32();

                $queuePayload = [
                    'agent_id' => $device['agent_id'],
                    'ulid' => $ulid,
                    'device_id' => $device['id'],
                    'ip_address' => $device['device_ip'],
                    'connection_params' => $connection_params,
                    'retry_attempt' => $yamlContents['connect']['retries'] ?? 1,
                ];

                if (Schema::hasColumn('agent_queues', 'task_report_id')) {
                    $queuePayload['task_report_id'] = $taskContext['task_report_id'] ?? null;
                    $queuePayload['task_run_id'] = $taskContext['task_run_id'] ?? null;
                    $queuePayload['task_id'] = $taskContext['task_id'] ?? null;
                }

                AgentQueue::create($queuePayload);
                $created++;

                if (! empty($taskContext['task_report_id']) && ! empty($taskContext['task_run_id'])) {
                    (new RunTrackerService)->registerExpectedUnit([
                        'task_run_id' => $taskContext['task_run_id'],
                        'task_report_id' => $taskContext['task_report_id'],
                        'task_id' => $taskContext['task_id'] ?? null,
                        'device_id' => $device['id'],
                        'agent_id' => $device['agent_id'] ?? null,
                        'command' => $command,
                        'queue_ulid' => $ulid,
                    ]);
                }
            }

            // N commands in must mean N agent_queues rows out. A mismatch means rows were
            // silently dropped, so surface it rather than reporting success (RCO-1254 #1).
            $expected = count($commands);
            if ($created !== $expected) {
                $logmsg = 'Agent queue row count mismatch for device ID: ' . $deviceId . " - expected {$expected} rows, wrote {$created}.";
                activityLogIt(__CLASS__, __FUNCTION__, 'error', $logmsg, 'connection', '', '', 'agent_queue', $deviceId);

                return false;
            }
        } catch (\Throwable $e) {
            $logmsg = 'Error creating agent queue record for device ID: ' . $deviceId . ' ' . $e->getMessage();
            activityLogIt(__CLASS__, __FUNCTION__, 'error', $logmsg, 'connection', '', '', 'agent_queue', $deviceId);

            return false;
        }

        return true;
    }

    /**
     * The connect wait in seconds, only when the app gives it apart from the read wait
     * (RCO-2756). Null leaves the payload as it was: rConfig V8 sends only a timeout.
     */
    private function separateConnectTimeout(array $yamlContents): ?int
    {
        $connectWait = $yamlContents['connect']['timeout'] ?? null;
        $readWait = $yamlContents['connect']['readTimeout'] ?? null;

        if (! is_numeric($connectWait) || ! is_numeric($readWait) || $connectWait <= 0 || $readWait <= 0) {
            return null;
        }

        return (int) ceil((float) $connectWait);
    }

    public function buildConnectionParams(array $yamlContents, array $device, string $command): array
    {
        // Use DeviceParams to properly resolve device_credentials for the device, if present
        $deviceParams = new DeviceParams($device);
        $resolvedParams = $deviceParams->getAllDeviceParams();
        $deviceRecord = $resolvedParams->deviceparams;

        // Initial connection parameters
        $connection_params = [
            'username' => $deviceRecord['device_username'] ?? '',
            'password' => $deviceRecord['device_password'] ?? '',
            'enable_password' => $deviceRecord['device_enable_password'] ?? '',
            'main_prompt' => $deviceRecord['device_main_prompt'] ?? '',
            'enable_prompt' => $deviceRecord['device_enable_prompt'] ?? '',
            'command' => $command ?? '',
        ];

        // Connect params
        $connection_params['timeout'] = $yamlContents['connect']['readTimeout'] ?? $yamlContents['connect']['timeout'] ?? 30;
        $connectTimeout = $this->separateConnectTimeout($yamlContents);
        if ($connectTimeout !== null) {
            $connection_params['connect_timeout'] = $connectTimeout;
        }
        $connection_params['retry_count'] = isset($yamlContents['connect']['retry_count']) ? $yamlContents['connect']['retry_count'] : 3;
        $connection_params['protocol'] = isset($yamlContents['connect']['protocol']) ? $yamlContents['connect']['protocol'] : 'ssh-agent';
        $templatePort = isset($yamlContents['connect']['port']) ? (string) $yamlContents['connect']['port'] : '22';
        $connection_params['port'] = ! empty($deviceRecord['device_port_override'])
            ? (string) $deviceRecord['device_port_override']
            : $templatePort;
        $connection_params['retries'] = isset($yamlContents['connect']['retries']) ? $yamlContents['connect']['retries'] : 3;
        $connection_params['isNonInteractiveMode'] = isset($yamlContents['connect']['isNonInteractiveMode']) ? $yamlContents['connect']['isNonInteractiveMode'] : false;
        $connection_params['ctrlYLogin'] = isset($yamlContents['connect']['ctrlYLogin']) && $yamlContents['connect']['ctrlYLogin'] === 'on' ? 'on' : 'off';

        // Auth params
        $connection_params['usernamePrompt'] = isset($yamlContents['auth']['username']) ? $yamlContents['auth']['username'] : '';
        $connection_params['passwordPrompt'] = isset($yamlContents['auth']['password']) ? $yamlContents['auth']['password'] : '';
        if (array_key_exists('sshInteractive', $yamlContents['auth'] ?? [])) {
            $connection_params['sshInteractive'] = $yamlContents['auth']['sshInteractive'];
        }
        $connection_params['enable'] = isset($yamlContents['auth']['enable']) && $yamlContents['auth']['enable'] === 'on' ? 'on' : 'off';
        $connection_params['enableCmd'] = isset($yamlContents['auth']['enableCmd']) ? $yamlContents['auth']['enableCmd'] : '';
        $connection_params['enableUsername'] = isset($yamlContents['auth']['enableUsername']) && $yamlContents['auth']['enableUsername'] === 'on' ? 'on' : 'off';
        $connection_params['enableUsernamePrmpt'] = isset($yamlContents['auth']['enableUsernamePrmpt']) ? $yamlContents['auth']['enableUsernamePrmpt'] : '';
        $connection_params['enablePassPrmpt'] = isset($yamlContents['auth']['enablePassPrmpt']) ? $yamlContents['auth']['enablePassPrmpt'] : '';
        $connection_params['hpAnyKeyStatus'] = isset($yamlContents['auth']['hpAnyKeyStatus']) && $yamlContents['auth']['hpAnyKeyStatus'] === 'on' ? 'on' : 'off';
        $connection_params['hpAnyKeyPrmpt'] = isset($yamlContents['auth']['hpAnyKeyPrmpt']) ? $yamlContents['auth']['hpAnyKeyPrmpt'] : '';

        // Config params
        $connection_params['linebreak'] = isset($yamlContents['config']['linebreak']) ? $yamlContents['config']['linebreak'] : 'n';
        $connection_params['paging'] = isset($yamlContents['config']['paging']) && $yamlContents['config']['paging'] === 'on' ? 'on' : 'off';
        $connection_params['pagingCmd'] = isset($yamlContents['config']['pagingCmd']) ? $yamlContents['config']['pagingCmd'] : '';
        $connection_params['resetPagingCmd'] = isset($yamlContents['config']['resetPagingCmd']) ? $yamlContents['config']['resetPagingCmd'] : '';
        $connection_params['pagerPrompt'] = isset($yamlContents['config']['pagerPrompt']) ? $yamlContents['config']['pagerPrompt'] : '';
        $connection_params['pagerPromptCmd'] = isset($yamlContents['config']['pagerPromptCmd']) ? $yamlContents['config']['pagerPromptCmd'] : '';
        $connection_params['saveConfig'] = isset($yamlContents['config']['saveConfig']) ? $yamlContents['config']['saveConfig'] : '';
        $connection_params['exitCmd'] = isset($yamlContents['config']['exitCmd']) ? $yamlContents['config']['exitCmd'] : '';

        // Main params
        $connection_params['name'] = isset($yamlContents['main']['name']) ? $yamlContents['main']['name'] : '';
        $connection_params['desc'] = isset($yamlContents['main']['desc']) ? $yamlContents['main']['desc'] : '';

        return $connection_params;
    }
}
