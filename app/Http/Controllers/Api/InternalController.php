<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/** Called only by the Socket.IO server (shared secret). */
class InternalController extends Controller
{
    private function checkSecret(Request $request): void
    {
        abort_unless(hash_equals((string) config('realtime.secret'), (string) $request->header('X-Realtime-Secret')), 403,
            'REALTIME_SECRET mismatch: the value in realtime/.env must be exactly the same as in backend/.env. Fix it, run "php artisan config:clear", then restart both servers.');
    }

    /** The Socket.IO server calls this on start to confirm both sides share the same secret. */
    public function ping(Request $request)
    {
        $this->checkSecret($request);
        return ['ok' => true];
    }

    public function presence(Request $request)
    {
        $this->checkSecret($request);
        $data = $request->validate(['user_id' => 'required|exists:users,id', 'online' => 'required|boolean']);
        $user = User::find($data['user_id']);
        // keep "busy"/"away" chosen by the person while they are connected
        $status = $data['online'] ? (in_array($user->status, ['busy', 'away'], true) ? $user->status : 'online') : 'offline';
        $user->update(['status' => $status, 'last_seen_at' => now()]);
        return ['user_id' => $user->id, 'status' => $status];
    }
}
