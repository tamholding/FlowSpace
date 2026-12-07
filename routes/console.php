<?php

use Illuminate\Support\Facades\Schedule;

// Both commands are idempotent (each person gets each message once per day) and read the
// configured times from Settings, so they run every minute and act once the time has passed.
Schedule::command('attendance:late-reminders')->everyMinute()->withoutOverlapping();
Schedule::command('attendance:end-of-day')->everyMinute()->withoutOverlapping();
