<?php

namespace App\Console\Commands;

use App\Services\Attendance;
use Illuminate\Console\Command;

class AttendanceLateReminders extends Command
{
    protected $signature = 'attendance:late-reminders';
    protected $description = 'Notify staff who have not checked in by the late threshold (default 10:30)';

    public function handle(): int
    {
        $this->info('Late reminders sent: '.Attendance::sendLateReminders());
        return self::SUCCESS;
    }
}
