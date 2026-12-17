<?php

namespace App\Services\Operations;

use App\Models\GatePass;
use Carbon\Carbon;

/**
 * Explains, before a parent decides, how much of a personal Gate Pass cuts working hours.
 *
 * The preview uses the requested out time and duration (or shift end for early leave).
 * The real cut always uses the gate OUT and return punches, see AttendanceCalculator.
 */
class GatePassCutoff
{
    public function __construct(protected WorkHourResolver $hours) {}

    /**
     * @return array{
     *     personal: bool,
     *     case: string,
     *     out: string,
     *     back: string,
     *     total: int,
     *     free: int,
     *     cut: int,
     *     break_start: ?string,
     *     break_end: ?string,
     *     early: bool,
     *     no_cutoff: bool,
     *     note: string,
     *     lines: list<string>
     * }
     */
    public function preview(GatePass $pass): array
    {
        $employee = $pass->employee;
        $early = $pass->isEarlyLeave();
        $base = [
            'personal' => ! $pass->isOfficeWork(),
            'case' => 'office',
            'out' => '',
            'back' => '',
            'total' => 0,
            'free' => 0,
            'cut' => 0,
            'break_start' => null,
            'break_end' => null,
            'early' => $early,
            'no_cutoff' => (bool) $pass->no_cutoff,
            'note' => '',
            'lines' => [],
        ];

        if ($pass->isOfficeWork() || ! $employee) {
            $base['note'] = __('Office work never cuts working hours. No option is needed.');
            $base['lines'] = [$base['note']];

            return $base;
        }

        $day = $pass->date->copy()->timezone('Asia/Kolkata')->startOfDay();
        $from = Carbon::parse($day->toDateString().' '.substr((string) $pass->out_time, 0, 5), 'Asia/Kolkata');
        $clocks = $this->hours->breakClocks($employee, $day);
        $to = $early ? $this->shiftEnd($pass, $day) : $from->copy()->addMinutes(max(0, (int) $pass->duration_minutes));
        if ($to->lessThanOrEqualTo($from)) {
            $to = $from->copy();
        }

        $total = (int) round($from->diffInMinutes($to, true));
        $free = $to->greaterThan($from)
            ? $this->hours->coveredBreakMinutes($from, $to, $clocks['start'], $clocks['end'])
            : 0;
        $free = min($total, $free);
        $cut = max(0, $total - $free);
        $hasBreak = $clocks['start'] && $clocks['end'];
        $breakStart = $hasBreak ? Carbon::parse($clocks['start'])->format('h:i A') : null;
        $breakEnd = $hasBreak ? Carbon::parse($clocks['end'])->format('h:i A') : null;

        $case = match (true) {
            $total === 0 => 'empty',
            ! $hasBreak => 'no_break',
            $free === 0 => 'outside_break',
            $cut === 0 => 'inside_break',
            default => 'partly_in_break',
        };

        $replace = [
            'out' => $from->format('h:i A'),
            'back' => $to->format('h:i A'),
            'total' => $total,
            'free' => $free,
            'cut' => $cut,
            'break_start' => (string) $breakStart,
            'break_end' => (string) $breakEnd,
        ];

        $lines = [];
        $lines[] = $early
            ? __('Early leave from :out until shift end :back is :total min.', $replace)
            : __('Pass :out to :back is :total min.', $replace);
        $lines[] = match ($case) {
            'no_break' => __('No break time is saved for this person, so all :cut min is outside break.', $replace),
            'outside_break' => __('Break is :break_start to :break_end. The whole pass is outside break, so :cut min is cut.', $replace),
            'inside_break' => __('Break is :break_start to :break_end. The whole pass is inside break, so nothing is cut.', $replace),
            'partly_in_break' => __('Break is :break_start to :break_end. :free min is inside break (free). :cut min is outside break and is cut.', $replace),
            default => __('This pass has no time to cut.'),
        };
        $lines[] = $cut > 0
            ? __('Tick "No cutoff" to keep these :cut min as working time. Leave it empty to cut them.', $replace)
            : __('Nothing is cut at the requested time. Tick "No cutoff" only if the real gate punches may run outside break.');
        $lines[] = __('The real cut uses the gate OUT and return punches, not the requested time.');

        return array_merge($base, $replace, [
            'case' => $case,
            'break_start' => $breakStart,
            'break_end' => $breakEnd,
            'note' => implode(' ', $lines),
            'lines' => $lines,
        ]);
    }

    protected function shiftEnd(GatePass $pass, Carbon $day): Carbon
    {
        $window = $this->hours->windowFor($pass->employee, $day);
        $start = Carbon::parse($day->toDateString().' '.$window['start'], 'Asia/Kolkata');
        $end = Carbon::parse($day->toDateString().' '.$window['end'], 'Asia/Kolkata');
        if (($window['overnight'] ?? false) && $end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return $end;
    }
}
