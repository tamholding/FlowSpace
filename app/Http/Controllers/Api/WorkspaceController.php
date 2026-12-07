<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WorkspaceSetting;
use App\Services\Attendance;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    public function show(Request $request)
    {
        return [
            'name' => WorkspaceSetting::get('workspace.name', config('app.name')),
            'week_start' => WorkspaceSetting::get('workspace.week_start', 6),
            'allow_public_channels' => WorkspaceSetting::get('workspace.allow_public_channels', true),
            'attendance' => ($request->user()->can_('manage_attendance') ? Attendance::settings() : Attendance::publicSettings()),
        ];
    }

    public function update(Request $request)
    {
        abort_unless($request->user()->can_('manage_workspace'), 403, 'Only admins can change workspace settings.');
        $data = $request->validate(['name' => 'sometimes|required|string|max:80', 'week_start' => 'sometimes|integer|between:0,6', 'allow_public_channels' => 'sometimes|boolean']);
        foreach ($data as $k => $v) WorkspaceSetting::put("workspace.$k", $v);
        return $this->show();
    }
}
