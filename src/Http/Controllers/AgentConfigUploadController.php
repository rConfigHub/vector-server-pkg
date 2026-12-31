<?php

namespace Rconfig\VectorServer\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Jobs\RunComplianceForDeviceJob;
use App\Models\Device;
use App\Services\Config\SaveConfigsToDiskAndDbService;
use Illuminate\Http\Request;
use Rconfig\VectorServer\Models\AgentQueue;

class AgentConfigUploadController extends Controller
{

    public function upload_config(Request $request)
    {

        $request->validate([
            'device_id' => 'required|integer',
            'content' => 'required|string',
            'connection_params' => 'required|array',
            'ulid' => 'required|string'
        ]);

        $command = $request->connection_params['command'];
        $queueJob = AgentQueue::where('ulid', $request->ulid)->first();

        // A second copy of a job that already succeeded: the config is saved, so accept
        // the upload and do nothing (RCO-2757).
        if ($queueJob?->processed) {
            return response()->json([
                'success' => true,
                'configSaveResult' => ['success' => true, 'commandName' => $command],
            ]);
        }

        try {
            $deviceRecord = Device::where('id', $request->device_id)->first();
            if (!$deviceRecord) {
                return response()->json(['error' => 'Device not found', 'device_id' => $request->device_id], 422);
            }
            $deviceRecord->start_time = now();
            $deviceRecord->end_time = now()->addSeconds(10);
            $utf8_content = isset($request->content) ? mb_convert_encoding($request->content, 'UTF-8') : '';
        } catch (\Exception $e) {
            \Log::error('Error in AgentConfigUploadController@upload_config: ' . $e->getMessage());
            return response()->json(['error' => 'An unexpected error occurred']);
        }

        $reportId = $queueJob?->task_report_id ?: $request->ulid;

        $configSaveResult = (new SaveConfigsToDiskAndDbService('agent_download', $command, $utf8_content, $deviceRecord, 'agent_' . app('agent_id'), $reportId))->saveConfigs();

        if ($configSaveResult['success'] ?? false) {
            try {
                RunComplianceForDeviceJob::dispatch((int) $deviceRecord->id)->onQueue('PolicyCompliance');
            } catch (\Throwable $e) {
                \Log::error('Failed to dispatch RunComplianceForDeviceJob for device ' . $deviceRecord->id . ': ' . $e->getMessage());
            }
        }

        return response()->json(['success' => true, 'configSaveResult' => $configSaveResult]);
    }
}
