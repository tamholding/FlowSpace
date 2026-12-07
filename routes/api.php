<?php

use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\HrController;
use App\Http\Controllers\Api\InternalController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ['ok' => true, 'time' => now()->toIso8601String()]);

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::get('setup', [AuthController::class, 'setupStatus']);
});

Route::post('internal/presence', [InternalController::class, 'presence']);
Route::get('internal/ping', [InternalController::class, 'ping']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);

    Route::get('me', [MeController::class, 'me']);
    Route::put('me', [MeController::class, 'update']);
    Route::post('me', [MeController::class, 'update']); // multipart (avatar upload)
    Route::post('me/status', [MeController::class, 'status']);
    Route::put('me/password', [MeController::class, 'password']);
    Route::get('me/rooms', [MeController::class, 'rooms']);
    Route::get('me/sessions', [MeController::class, 'sessions']);
    Route::delete('me/sessions/{id}', [MeController::class, 'revokeSession']);
    Route::delete('me/sessions', [MeController::class, 'revokeOtherSessions']);
    Route::get('me/notification-preferences', [MeController::class, 'preferences']);
    Route::put('me/notification-preferences', [MeController::class, 'updatePreferences']);
    Route::get('bootstrap', [MeController::class, 'bootstrap']);
    Route::get('dashboard', DashboardController::class);
    Route::get('search', SearchController::class);

    Route::get('workspace', [WorkspaceController::class, 'show']);
    Route::put('workspace', [WorkspaceController::class, 'update']);

    // attendance
    Route::get('attendance/today', [AttendanceController::class, 'today']);
    Route::post('attendance/check-in', [AttendanceController::class, 'checkIn']);
    Route::post('attendance/check-out', [AttendanceController::class, 'checkOut']);
    Route::get('attendance/me', [AttendanceController::class, 'mine']);
    Route::get('attendance/users/{user}', [AttendanceController::class, 'user']);
    Route::get('attendance/report', [AttendanceController::class, 'report']);
    Route::get('attendance/export', [AttendanceController::class, 'export']);
    Route::put('attendance/settings', [AttendanceController::class, 'settings']);
    Route::get('attendance/holidays', [HrController::class, 'holidays']);
    Route::post('attendance/holidays', [HrController::class, 'addHoliday']);
    Route::delete('attendance/holidays/{holiday}', [HrController::class, 'deleteHoliday']);
    Route::get('hr/people', [HrController::class, 'people']);
    Route::post('hr/users/{user}/notes', [HrController::class, 'addNote']);
    Route::delete('hr/notes/{note}', [HrController::class, 'deleteNote']);
    Route::get('hr/payroll', [HrController::class, 'payroll']);
    Route::put('hr/users/{user}/salary', [HrController::class, 'setSalary']);
    Route::post('hr/payroll/pay', [HrController::class, 'pay']);

    // projects
    Route::apiResource('projects', ProjectController::class);
    Route::post('projects/{project}/favorite', [MeController::class, 'favorite']);
    Route::post('projects/{project}/files', [ProjectController::class, 'upload']);
    Route::delete('projects/{project}/files/{attachment}', [ProjectController::class, 'deleteFile']);

    // tasks
    Route::post('tasks/move', [TaskController::class, 'move']);
    Route::apiResource('tasks', TaskController::class);
    Route::post('tasks/{task}/duplicate', [TaskController::class, 'duplicate']);
    Route::post('tasks/{task}/subtasks', [TaskController::class, 'addSubtask']);
    Route::patch('tasks/{task}/subtasks/{subtask}', [TaskController::class, 'updateSubtask']);
    Route::delete('tasks/{task}/subtasks/{subtask}', [TaskController::class, 'deleteSubtask']);
    Route::post('tasks/{task}/comments', [TaskController::class, 'comment']);
    Route::delete('tasks/{task}/comments/{comment}', [TaskController::class, 'deleteComment']);
    Route::post('tasks/{task}/files', [TaskController::class, 'upload']);
    Route::post('tasks/{task}/timer/start', [TaskController::class, 'startTimer']);
    Route::post('tasks/{task}/timer/stop', [TaskController::class, 'stopTimer']);
    Route::post('tasks/{task}/time', [TaskController::class, 'logTime']);

    // calendar
    Route::get('calendar', [CalendarController::class, 'index']);
    Route::post('events', [CalendarController::class, 'store']);
    Route::put('events/{event}', [CalendarController::class, 'update']);
    Route::delete('events/{event}', [CalendarController::class, 'destroy']);
    Route::post('events/{event}/rsvp', [CalendarController::class, 'rsvp']);

    // chat
    Route::get('conversations', [ChatController::class, 'index']);
    Route::get('conversations/browse', [ChatController::class, 'browse']);
    Route::post('conversations', [ChatController::class, 'store']);
    Route::post('conversations/direct', [ChatController::class, 'direct']);
    Route::get('conversations/{conversation}', [ChatController::class, 'show']);
    Route::patch('conversations/{conversation}', [ChatController::class, 'update']);
    Route::post('conversations/{conversation}/join', [ChatController::class, 'join']);
    Route::post('conversations/{conversation}/leave', [ChatController::class, 'leave']);
    Route::post('conversations/{conversation}/members', [ChatController::class, 'addMembers']);
    Route::get('conversations/{conversation}/messages', [ChatController::class, 'messages']);
    Route::post('conversations/{conversation}/messages', [ChatController::class, 'send'])->middleware('throttle:120,1');
    Route::get('conversations/{conversation}/pins', [ChatController::class, 'pins']);
    Route::get('conversations/{conversation}/files', [ChatController::class, 'files']);
    Route::get('conversations/{conversation}/search', [ChatController::class, 'search']);
    Route::post('conversations/{conversation}/read', [ChatController::class, 'read']);
    Route::get('messages/{message}/thread', [ChatController::class, 'thread']);
    Route::patch('messages/{message}', [ChatController::class, 'edit']);
    Route::delete('messages/{message}', [ChatController::class, 'destroy']);
    Route::post('messages/{message}/reactions', [ChatController::class, 'react']);
    Route::post('messages/{message}/pin', [ChatController::class, 'pin']);

    // team
    Route::get('users', [TeamController::class, 'users']);
    Route::post('users', [TeamController::class, 'store']);
    Route::get('users/{user}', [TeamController::class, 'profile']);
    Route::put('users/{user}/role', [TeamController::class, 'setRole']);
    Route::delete('users/{user}', [TeamController::class, 'deactivate']);
    Route::get('departments', [TeamController::class, 'departments']);
    Route::post('departments', [TeamController::class, 'saveDepartment']);
    Route::put('departments/{department}', [TeamController::class, 'saveDepartment']);
    Route::delete('departments/{department}', [TeamController::class, 'deleteDepartment']);
    Route::get('permissions', [TeamController::class, 'permissions']);
    Route::put('permissions', [TeamController::class, 'updatePermission']);

    // notifications
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
    Route::delete('notifications/read', [NotificationController::class, 'clearRead']);
    Route::post('notifications/{id}/read', [NotificationController::class, 'read']);
});
