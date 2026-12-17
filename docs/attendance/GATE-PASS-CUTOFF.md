# Gate pass cutoff choice

People → Gate Pass. A personal pass cuts the minutes outside that date’s break from working hours. The parent now decides, in the Approve box, whether that cut is made. Office work never cuts, so it has no option.

## The choice

| Box | Stored | Result |
|---|---|---|
| Empty (default) | `gate_passes.no_cutoff = 0` | The minutes outside the break are cut, as before. |
| Checked “No cutoff” | `gate_passes.no_cutoff = 1` | Nothing is cut. The outing stays working time. Late in and normal early leave from the shift are still their own cuts. |

## Workflow

1. Someone creates a personal pass. A pending pass has no choice yet.
2. The parent (or HR admin) clicks Approve on the list, the request bar, or the pass page. A box opens instead of the old confirm.
3. The box loads a note from `GET gate-passes/{pass}/cutoff`. The note uses the requested out time and duration, or the shift end for early leave, against that employee’s break for that date.
4. The parent leaves the box empty (cut) or ticks “No cutoff” and presses Approve. `POST gate-passes/{pass}/approve` stores `no_cutoff`, opens the OUT machine, and notifies the employee.
5. After approval the parent can press Cutoff or No cutoff on the row to change the choice. `POST gate-passes/{pass}/cutoff` saves it and recalculates that day’s attendance.
6. Reject is unchanged. A rejected pass has no cutoff.

## Cases the note explains

Example: break 1:00 PM to 2:00 PM, pass 12:30 PM to 1:30 PM, 60 minutes.

| Case | Note | Cut if box empty |
|---|---|---|
| Partly in break | 30 min is inside break (free). 30 min is before it and is cut. | 30 min |
| Fully outside break | The whole pass is outside break. | All of it |
| Fully inside break | The whole pass is inside break. Nothing is cut. | 0 |
| No break saved for the person | All of it counts as outside break. | All of it |
| Early leave (not returning) | Counted from out time to shift end, break stays free. | Out to shift end, minus break |
| Office work | No option. Hours are never cut. | 0 |

The note is a plan from the requested time. The real cut always uses the gate OUT and return punches (`AttendanceCalculator`). A late return adds the extra minutes outside the break to the cut unless “No cutoff” is on.

## Other rules

- Auto-approved passes (parent or admin creating for someone below, or a child whose parent approval is off) show the “No cutoff” box on the create page for personal work. A pass that waits for approval ignores it.
- A pass edited to office work clears the choice.
- With “No cutoff” on, a personal pass left open does not cut the early leave from the shift end and does not mark the day half day.
- Salary day notes read “no cutoff (parent)” for these passes.
- Only the user who may decide for that employee can open the note or change the choice. Scope stays `visibleTo` and `canDecideGatePassFor`.

## Code

- `database/migrations/2026_12_17_090000_add_no_cutoff_to_gate_passes.php`
- `app/Services/Operations/GatePassCutoff.php` (note and minute split)
- `app/Services/Operations/GatePassService.php` (`approve`, `setCutoff`, `willAutoApprove`)
- `app/Services/Operations/AttendanceCalculator.php`, `PayDayMath.php` (skip the cut when `no_cutoff`)
- `app/Http/Controllers/Operations/GatePassController.php` (`cutoffPreview`, `cutoff`)
- `resources/views/operations/gate-passes/_approve-modal.blade.php`
- Tests: `tests/Feature/GatePassCutoffTest.php`

See also `docs/attendance/GATE-PASS.md` and `docs/salary/HOURS-AND-PAY.md`.
