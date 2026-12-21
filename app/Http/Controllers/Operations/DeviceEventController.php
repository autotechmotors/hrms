<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Devices\DeviceLog;
use App\Services\Devices\DeviceSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DeviceEventController extends Controller
{
    public function show(): Response
    {
        return response('Device event receiver is running. Punches are accepted by POST only.', 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    public function store(Request $request, DeviceSync $sync): JsonResponse
    {
        $token = (string) config('devices.forward_token');
        $given = (string) $request->header('X-Device-Token', '');
        if ($token === '' || ! hash_equals($token, $given)) {
            abort(401);
        }

        $data = $request->validate([
            'register_id' => ['required', 'string', 'max:100'],
            'seq' => ['required', 'string', 'max:100'],
            'image' => ['nullable', 'string'],
            'event' => ['required', 'array'],
            'ignore_skips' => ['sometimes', 'boolean'],
        ]);

        $device = Device::query()->where('register_id', $data['register_id'])->first();
        if (! $device) {
            return response()->json(['message' => 'Device is not on this server.'], 422);
        }

        $result = $sync->receive($device, [
            'RegisterID' => $data['register_id'],
            'NotifyInfo' => ['Events' => [$data['event']]],
        ], $data['seq'], $data['image'] ?? null, (bool) ($data['ignore_skips'] ?? false));

        DeviceLog::debug('forward POST /device-events', [
            'register_id' => $data['register_id'],
            'device_id' => $device->id,
            'seq' => $data['seq'],
            'user_id' => data_get($data, 'event.Data.UserID'),
            'code' => data_get($data, 'event.Code'),
        ]);

        return response()->json($result);
    }
}
