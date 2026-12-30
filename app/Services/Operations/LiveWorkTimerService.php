<?php

namespace App\Services\Operations;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendanceSession;
use App\Models\Device;
use App\Models\Employee;
use App\Models\GatePass;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Computes the logged-in employee's live today work timer (`dp-live-pill`),
 * tracking Check-In -> active work counting -> Gate Pass pause -> return resume
 * -> Check-Out final today total -> next-day 00:00:00 reset.
 *
 * Strictly operates on the single logged-in employee record so a user never sees
 * another employee's clock data in the live pill.
 */
class LiveWorkTimerService
{
    private const ZONE = 'Asia/Kolkata';

    /**
     * @return array{
     *     has_employee: bool,
     *     employee_id: ?int,
     *     date: string,
     *     state: string,
     *     running: bool,
     *     worked_seconds: int,
     *     formatted: string,
     *     status_label: string,
     *     in_label: ?string,
     *     out_label: ?string,
     *     gate_pass_out_label: ?string,
     *     server_epoch: int
     * }
     */
    public function forEmployee(?Employee $employee, ?CarbonInterface $now = null): array
    {
        $clockNow = $now ? Carbon::parse($now)->timezone(self::ZONE) : now(self::ZONE);
        $todayStr = $clockNow->toDateString();

        if (! $employee) {
            return [
                'has_employee' => false,
                'employee_id' => null,
                'date' => $todayStr,
                'state' => 'clock',
                'running' => false,
                'worked_seconds' => 0,
                'formatted' => $clockNow->format('h:i:s A'),
                'status_label' => __('Live'),
                'in_label' => null,
                'out_label' => null,
                'gate_pass_out_label' => null,
                'server_epoch' => $clockNow->getTimestamp(),
            ];
        }

        $dayStart = $clockNow->copy()->startOfDay();
        $dayStartTs = $dayStart->getTimestamp();
        $nowTs = $clockNow->getTimestamp();

        $workIntervals = $this->resolveTodayWorkIntervals($employee, $todayStr, $clockNow);
        $gatePasses = $this->loadTodayGatePasses($employee, $todayStr);

        if ($workIntervals === []) {
            return [
                'has_employee' => true,
                'employee_id' => (int) $employee->id,
                'date' => $todayStr,
                'state' => 'idle',
                'running' => false,
                'worked_seconds' => 0,
                'formatted' => self::formatHms(0),
                'status_label' => __('Not IN'),
                'in_label' => null,
                'out_label' => null,
                'gate_pass_out_label' => null,
                'server_epoch' => $nowTs,
            ];
        }

        $firstInTs = null;
        $lastClosedOutTs = null;
        $hasOpenWork = false;
        $clippedWork = [];

        foreach ($workIntervals as $interval) {
            $startTs = max($dayStartTs, $interval['start']->getTimestamp());
            if ($startTs > $nowTs) {
                continue;
            }
            $rawEnd = $interval['end'];
            $isOpen = $rawEnd === null;
            $endTs = $isOpen ? $nowTs : min($nowTs, $rawEnd->getTimestamp());
            if ($endTs < $startTs) {
                continue;
            }

            if ($firstInTs === null || $startTs < $firstInTs) {
                $firstInTs = $startTs;
            }
            if ($isOpen) {
                $hasOpenWork = true;
            } elseif ($lastClosedOutTs === null || $endTs > $lastClosedOutTs) {
                $lastClosedOutTs = $endTs;
            }

            $clippedWork[] = [
                'start' => $startTs,
                'end' => $endTs,
                'open' => $isOpen,
            ];
        }

        if ($clippedWork === []) {
            return [
                'has_employee' => true,
                'employee_id' => (int) $employee->id,
                'date' => $todayStr,
                'state' => 'idle',
                'running' => false,
                'worked_seconds' => 0,
                'formatted' => self::formatHms(0),
                'status_label' => __('Not IN'),
                'in_label' => null,
                'out_label' => null,
                'gate_pass_out_label' => null,
                'server_epoch' => $nowTs,
            ];
        }

        $mergedWork = $this->mergeIntervals($clippedWork);

        // Build Gate Pass away/pause intervals so active mid-day outings freeze counting until return.
        $pauseIntervals = [];
        $activeMiddayPassOutTs = null;
        $earlyLeaveOutTs = null;

        foreach ($gatePasses as $pass) {
            if (! $pass->out_at) {
                continue;
            }
            $outTs = $pass->out_at->copy()->timezone(self::ZONE)->getTimestamp();
            if ($outTs > $nowTs) {
                continue;
            }

            if ($pass->in_at !== null) {
                $inTs = min($nowTs, $pass->in_at->copy()->timezone(self::ZONE)->getTimestamp());
                if ($inTs > $outTs) {
                    $pauseIntervals[] = ['start' => $outTs, 'end' => $inTs];
                }

                continue;
            }

            // Open gate pass (out_at set, no in_at yet): check whether a later IN session already resumed work.
            $laterWorkStart = $this->earliestWorkStartAfter($mergedWork, $outTs);
            if ($laterWorkStart !== null) {
                $pauseIntervals[] = ['start' => $outTs, 'end' => $laterWorkStart];

                continue;
            }

            $pauseIntervals[] = ['start' => $outTs, 'end' => $nowTs];
            if ($pass->isEarlyLeave()) {
                $earlyLeaveOutTs = $earlyLeaveOutTs === null ? $outTs : max($earlyLeaveOutTs, $outTs);
            } else {
                $activeMiddayPassOutTs = $activeMiddayPassOutTs === null ? $outTs : max($activeMiddayPassOutTs, $outTs);
            }
        }

        $workedIntervals = $this->subtractIntervals($mergedWork, $this->mergeIntervals($pauseIntervals));
        $workedSeconds = 0;
        foreach ($workedIntervals as $seg) {
            $workedSeconds += max(0, $seg['end'] - $seg['start']);
        }

        if ($earlyLeaveOutTs !== null) {
            $state = 'checked_out';
            $running = false;
            $statusLabel = __('Today');
            $finalOutTs = $earlyLeaveOutTs;
        } elseif ($hasOpenWork && $activeMiddayPassOutTs !== null) {
            $state = 'gate_pass';
            $running = false;
            $statusLabel = __('Gate Pass');
            $finalOutTs = null;
        } elseif ($hasOpenWork) {
            $state = 'working';
            $running = true;
            $statusLabel = __('Live');
            $finalOutTs = null;
        } else {
            $state = 'checked_out';
            $running = false;
            $statusLabel = __('Today');
            $finalOutTs = $lastClosedOutTs;
        }

        return [
            'has_employee' => true,
            'employee_id' => (int) $employee->id,
            'date' => $todayStr,
            'state' => $state,
            'running' => $running,
            'worked_seconds' => $workedSeconds,
            'formatted' => self::formatHms($workedSeconds),
            'status_label' => $statusLabel,
            'in_label' => $firstInTs ? Carbon::createFromTimestamp($firstInTs, self::ZONE)->format('h:i A') : null,
            'out_label' => $finalOutTs ? Carbon::createFromTimestamp($finalOutTs, self::ZONE)->format('h:i A') : null,
            'gate_pass_out_label' => $activeMiddayPassOutTs ? Carbon::createFromTimestamp($activeMiddayPassOutTs, self::ZONE)->format('h:i A') : null,
            'server_epoch' => $nowTs,
        ];
    }

    public static function formatHms(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }

    /**
     * @return list<array{start: Carbon, end: ?Carbon}>
     */
    private function resolveTodayWorkIntervals(Employee $employee, string $todayStr, Carbon $clockNow): array
    {
        $sessions = AttendanceSession::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $todayStr)
            ->orderBy('in_at')
            ->get(['in_at', 'out_at']);

        if ($sessions->isNotEmpty()) {
            return $sessions->map(fn (AttendanceSession $session): array => [
                'start' => $session->in_at->copy()->timezone(self::ZONE),
                'end' => $session->out_at?->copy()->timezone(self::ZONE),
            ])->values()->all();
        }

        // Fall back to today's raw non-gatepass biometric punches if sessions were not rebuilt yet.
        $punches = AttendancePunch::query()
            ->with('device:id,punch_role')
            ->where('employee_id', $employee->id)
            ->whereNull('gate_pass_id')
            ->whereBetween('punched_at', [$clockNow->copy()->startOfDay()->subDay(), $clockNow->copy()->endOfDay()])
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get(['id', 'device_id', 'punched_at', 'direction'])
            ->filter(fn (AttendancePunch $punch): bool => $punch->punched_at->copy()->timezone(self::ZONE)->toDateString() === $todayStr);

        if ($punches->isNotEmpty()) {
            $intervals = [];
            $openStart = null;
            foreach ($punches as $punch) {
                $at = $punch->punched_at->copy()->timezone(self::ZONE);
                $role = $punch->device?->punch_role;
                $isOut = $role === Device::ROLE_OUT || ($role === null && $punch->direction === 'out');

                if (! $isOut) {
                    if ($openStart === null) {
                        $openStart = $at;
                    }
                } elseif ($openStart !== null && $at->greaterThan($openStart)) {
                    $intervals[] = ['start' => $openStart, 'end' => $at];
                    $openStart = null;
                }
            }
            if ($openStart !== null) {
                $intervals[] = ['start' => $openStart, 'end' => null];
            }

            if ($intervals !== []) {
                return $intervals;
            }
        }

        // Manual AttendanceDay check-in / check-out fallback when no device punches exist.
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $todayStr)
            ->first(['punch_in', 'punch_out']);

        if (! $day || ! $day->punch_in) {
            return [];
        }

        $in = Carbon::parse($todayStr.' '.$day->punch_in, self::ZONE);
        $out = $day->punch_out ? Carbon::parse($todayStr.' '.$day->punch_out, self::ZONE) : null;
        if ($out && $out->lessThanOrEqualTo($in)) {
            $out->addDay();
        }

        return [['start' => $in, 'end' => $out]];
    }

    /**
     * @return \Illuminate\Support\Collection<int, GatePass>
     */
    private function loadTodayGatePasses(Employee $employee, string $todayStr)
    {
        return GatePass::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->where(function ($query) use ($todayStr): void {
                $query->whereDate('date', $todayStr)
                    ->orWhereDate('out_at', $todayStr);
            })
            ->whereNotNull('out_at')
            ->orderBy('out_at')
            ->get(['id', 'work_type', 'is_early_leave', 'out_at', 'in_at', 'status']);
    }

    /**
     * @param  list<array{start: int, end: int, open?: bool}>  $intervals
     * @return list<array{start: int, end: int}>
     */
    private function mergeIntervals(array $intervals): array
    {
        if ($intervals === []) {
            return [];
        }

        usort($intervals, fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $merged = [];
        foreach ($intervals as $cur) {
            if ($cur['end'] <= $cur['start']) {
                continue;
            }
            $lastIdx = count($merged) - 1;
            if ($lastIdx >= 0 && $cur['start'] <= $merged[$lastIdx]['end']) {
                $merged[$lastIdx]['end'] = max($merged[$lastIdx]['end'], $cur['end']);
            } else {
                $merged[] = ['start' => $cur['start'], 'end' => $cur['end']];
            }
        }

        return $merged;
    }

    /**
     * @param  list<array{start: int, end: int}>  $base
     * @param  list<array{start: int, end: int}>  $cuts
     * @return list<array{start: int, end: int}>
     */
    private function subtractIntervals(array $base, array $cuts): array
    {
        if ($cuts === []) {
            return $base;
        }

        $result = $base;
        foreach ($cuts as $cut) {
            $next = [];
            foreach ($result as $seg) {
                if ($cut['end'] <= $seg['start'] || $cut['start'] >= $seg['end']) {
                    $next[] = $seg;

                    continue;
                }
                if ($cut['start'] > $seg['start']) {
                    $next[] = ['start' => $seg['start'], 'end' => $cut['start']];
                }
                if ($cut['end'] < $seg['end']) {
                    $next[] = ['start' => $cut['end'], 'end' => $seg['end']];
                }
            }
            $result = $next;
        }

        return $result;
    }

    /**
     * @param  list<array{start: int, end: int}>  $workIntervals
     */
    private function earliestWorkStartAfter(array $workIntervals, int $timestamp): ?int
    {
        foreach ($workIntervals as $seg) {
            if ($seg['start'] > $timestamp) {
                return $seg['start'];
            }
        }

        return null;
    }
}
