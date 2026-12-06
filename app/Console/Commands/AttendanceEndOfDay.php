<?php

namespace App\Console\Commands;

use App\Services\Attendance;
use Illuminate\Console\Command;

class AttendanceEndOfDay extends Command
{
    protected $signature = 'attendance:end-of-day';
    protected $description = 'Send the friendly end-of-day message (default 18:00) to everyone who checked in today';

    public function handle(): int
    {
        $this->info('End-of-day messages sent: '.Attendance::sendEndOfDay());
        return self::SUCCESS;
    }
}
