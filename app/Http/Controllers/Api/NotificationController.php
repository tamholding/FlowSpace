<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Realtime;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $q = $request->user()->notifications()->latest();
        if ($request->input('filter') === 'unread') $q->whereNull('read_at');
        elseif ($request->filled('filter') && $request->input('filter') !== 'all') $q->where('data', 'like', '%"event":"'.$request->input('filter').'"%');
        $page = $q->paginate(30);
        return [
            'data' => collect($page->items())->map(fn ($n) => ['id' => $n->id, 'data' => $n->data, 'read_at' => $n->read_at, 'created_at' => $n->created_at]),
            'has_more' => $page->hasMorePages(),
            'unread' => $request->user()->unreadNotifications()->count(),
            'counts' => $request->user()->notifications()->get(['data', 'read_at'])->groupBy(fn ($n) => $n->data['event'] ?? 'other')->map->count(),
        ];
    }

    public function read(Request $request, string $id)
    {
        $request->user()->notifications()->whereKey($id)->update(['read_at' => now()]);
        Realtime::emit("user:{$request->user()->id}", 'notifications.count', ['unread' => $request->user()->unreadNotifications()->count()]);
        return response()->noContent();
    }

    public function readAll(Request $request)
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);
        Realtime::emit("user:{$request->user()->id}", 'notifications.count', ['unread' => 0]);
        return response()->noContent();
    }

    public function clearRead(Request $request)
    {
        $n = $request->user()->readNotifications()->delete();
        return ['deleted' => $n];
    }
}
