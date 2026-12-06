<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\AppNotification;

class Notifier
{
    /**
     * @param  iterable<User>|User  $users
     * @param  string  $event  one of NotificationPreference::EVENTS keys
     */
    public static function send($users, string $event, string $title, string $body = '', string $link = '', ?User $actor = null, array $extra = []): void
    {
        $users = $users instanceof User ? collect([$users]) : collect($users);
        foreach ($users as $user) {
            if (! $user || ($actor && $actor->id === $user->id)) {
                continue;
            }
            $user->loadMissing('notificationPreferences');
            if (! $user->wantsNotification($event, 'in_app')) {
                continue;
            }
            $payload = array_merge([
                'event' => $event,
                'title' => $title,
                'body' => $body,
                'link' => $link,
                'actor' => $actor ? ['id' => $actor->id, 'name' => $actor->name, 'initials' => $actor->initials, 'avatar_color' => $actor->avatar_color] : null,
            ], $extra);
            $user->notify(new AppNotification($payload, $user->wantsNotification($event, 'email') && config('mail.default') !== 'log'));
            $n = $user->notifications()->latest()->first();
            Realtime::emit("user:{$user->id}", 'notification', [
                'id' => $n?->id,
                'data' => $payload,
                'read_at' => null,
                'created_at' => $n?->created_at,
                'push' => $user->wantsNotification($event, 'push'),
            ]);
        }
    }
}
