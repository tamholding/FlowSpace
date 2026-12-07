<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pushes events to the Socket.IO server. Rooms: "user:{id}", "conversation:{id}", "project:{id}", "workspace".
 */
class Realtime
{
    public static function emit(array|string $rooms, string $event, array $data = []): void
    {
        if (! config('realtime.enabled')) {
            return;
        }
        try {
            $res = Http::timeout(2)
                ->withHeaders(['X-Realtime-Secret' => config('realtime.secret')])
                ->post(rtrim(config('realtime.url'), '/').'/emit', [
                    'rooms' => (array) $rooms,
                    'event' => $event,
                    'data' => $data,
                ]);
            if ($res->status() === 403) {
                Log::error('Realtime rejected the event: REALTIME_SECRET in backend/.env does not match realtime/.env. Make them identical, run "php artisan config:clear" and restart both servers.');
            }
        } catch (\Throwable $e) {
            Log::warning('Realtime emit failed: '.$e->getMessage());
        }
    }

    public static function toUsers(iterable $userIds, string $event, array $data = []): void
    {
        $rooms = collect($userIds)->filter()->unique()->map(fn ($id) => "user:$id")->values()->all();
        if ($rooms) {
            static::emit($rooms, $event, $data);
        }
    }
}
