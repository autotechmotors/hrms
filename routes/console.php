<?php

use App\Models\Device;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$failed = function (string $command) {
    return function () use ($command): void {
        Log::channel('outdoors')->error('Scheduled command failed', [
            'timestamp' => now()->timezone('Asia/Kolkata')->toIso8601String(),
            'command' => $command,
            'trigger_source' => 'scheduler',
            'failure_reason' => 'The scheduled command exited with an error.',
            'retry_status' => 'next-minute',
        ]);
    };
};

Schedule::command('gatepass:expire')
    ->everyMinute()
    ->name('gatepass-expire')
    ->createMutexNameUsing('schedule-gatepass-expire')
    ->withoutOverlapping(5)
    ->onOneServer()
    ->onFailure($failed('gatepass:expire'));

Schedule::command('faces:sync')
    ->everyMinute()
    ->name('faces-sync')
    ->createMutexNameUsing('schedule-faces-sync')
    ->withoutOverlapping(5)
    ->onOneServer()
    ->onFailure($failed('faces:sync'));

// Once each day, the first time the scheduler is awake. Uses the days saved in Settings.
Schedule::command('employees:block-inactive')
    ->everyFifteenMinutes()
    ->name('employees-block-inactive')
    ->createMutexNameUsing('schedule-employees-block-inactive')
    ->withoutOverlapping(20)
    ->onOneServer()
    ->onFailure($failed('employees:block-inactive'));

Schedule::command('devices:sync')
    ->everyMinute()
    ->name('devices-sync')
    ->createMutexNameUsing('schedule-devices-sync')
    ->withoutOverlapping(5)
    ->onOneServer()
    ->onFailure($failed('devices:sync'));

Schedule::command('hikvision:pull')
    ->everyMinute()
    ->when(function () {
        $ready = Device::query()->get()->contains(function ($device) {
            return $device->isHikvision()
                && $device->terminalPassword() !== ''
                && ((int) $device->port > 0 || (bool) config('hikvision.pull') || (is_numeric(config('hikvision.port')) && (int) config('hikvision.port') > 0));
        });

        return $ready || (trim((string) config('hikvision.password')) !== '' && ((bool) config('hikvision.pull') || (is_numeric(config('hikvision.port')) && (int) config('hikvision.port') > 0)));
    })
    ->name('hikvision-pull')
    ->createMutexNameUsing('schedule-hikvision-pull')
    ->withoutOverlapping(5)
    ->onOneServer()
    ->onFailure($failed('hikvision:pull'));
