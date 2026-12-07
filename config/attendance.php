<?php

return [
    // Defaults. Admins can override these from Settings > Attendance (stored in workspace_settings).
    'late_after' => env('ATTENDANCE_LATE_AFTER', '10:30'),
    'end_of_day' => env('ATTENDANCE_END_OF_DAY', '18:00'),
    // Carbon dayOfWeek: 0 = Sunday ... 6 = Saturday. Default work week: Sunday to Thursday.
    'workdays' => array_map('intval', explode(',', env('ATTENDANCE_WORKDAYS', '0,1,2,3,4'))),
    'locale' => env('ATTENDANCE_LOCALE', 'ar'),
];
