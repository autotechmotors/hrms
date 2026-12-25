<?php

namespace App\Notifications;

use App\Models\EmployeeNote;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class EmployeeNoteNotice extends Notification
{
    public function __construct(
        public EmployeeNote $note,
        public string $recipientKind = 'target',
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return self::payload($this->note, $this->recipientKind);
    }

    /**
     * @return array<string, mixed>
     */
    public static function payload(EmployeeNote $note, string $recipientKind = 'target'): array
    {
        $note->loadMissing(['senderUser.roles', 'senderEmployee.role', 'senderEmployee.department']);

        $senderEmp = $note->senderEmployee;
        $senderName = $senderEmp?->full_name ?: ($note->senderUser?->name ?: 'Supervisor');
        $senderRole = $senderEmp?->role?->name ?: ($note->senderUser?->roles?->first()?->name ?: '');
        $rolePrefix = $senderRole !== '' ? ' ('.$senderRole.')' : '';

        $prefix = $note->priority === EmployeeNote::PRIORITY_URGENT ? '[Urgent] ' : '';
        $title = $recipientKind === 'oversight'
            ? $prefix.'Team note by '.$senderName.$rolePrefix
            : $prefix.'Important note from '.$senderName;

        return [
            'type' => 'employee_note',
            'icon' => match ($note->priority) {
                EmployeeNote::PRIORITY_URGENT => 'er',
                EmployeeNote::PRIORITY_IMPORTANT => 'wn',
                default => 'ok',
            },
            'note_id' => $note->id,
            'recipient_kind' => $recipientKind,
            'title' => $title,
            'body' => $note->title.' — '.Str::limit(trim((string) $note->body), 160),
            'employee' => $senderName,
            'employee_code' => $senderEmp?->employee_code,
            'department' => $senderEmp?->department?->name,
            'work_type' => $note->target_summary,
            'when' => $note->created_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A'),
            'status' => ucfirst((string) $note->priority),
            'action_url' => route('notes.index', ['note' => $note->id], false),
        ];
    }
}
