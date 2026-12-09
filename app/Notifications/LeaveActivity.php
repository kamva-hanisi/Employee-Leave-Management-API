<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class LeaveActivity extends Notification
{
    public function __construct(
        private readonly int $leaveRequestId,
        private readonly string $employee,
        private readonly string $action,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['request_id' => $this->leaveRequestId, 'employee' => $this->employee, 'action' => $this->action];
    }
}
