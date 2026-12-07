<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RolePermission extends Model
{
    public $timestamps = false;
    protected $fillable = ['role', 'permission', 'allowed'];
    protected function casts(): array { return ['allowed' => 'boolean']; }

    public const PERMISSIONS = [
        'manage_billing' => 'Manage billing and plan',
        'manage_workspace' => 'Manage workspace settings',
        'invite_members' => 'Invite and remove members',
        'change_roles' => 'Change member roles',
        'create_projects' => 'Create projects',
        'manage_projects' => 'Edit and delete projects',
        'manage_tasks' => 'Create and assign tasks',
        'comment' => 'Comment and react',
        'create_public_channels' => 'Create public channels',
        'create_private_channels' => 'Create private channels',
        'view_workload' => 'View team workload',
        'view_attendance_report' => 'View team attendance',
        'export_data' => 'Export data',
        'manage_attendance' => 'Manage attendance, work hours, holidays and HR notes',
        'manage_payroll' => 'See salaries and pay them',
    ];

    public const DEFAULTS = [
        //                         owner admin hr pm lead member guest
        'manage_billing' =>          [1, 0, 0, 0, 0, 0, 0],
        'manage_workspace' =>        [1, 1, 0, 0, 0, 0, 0],
        'invite_members' =>          [1, 1, 1, 1, 0, 0, 0],
        'change_roles' =>            [1, 1, 0, 0, 0, 0, 0],
        'create_projects' =>         [1, 1, 0, 1, 1, 0, 0],
        'manage_projects' =>         [1, 1, 0, 1, 0, 0, 0],
        'manage_tasks' =>            [1, 1, 1, 1, 1, 1, 0],
        'comment' =>                 [1, 1, 1, 1, 1, 1, 1],
        'create_public_channels' =>  [1, 1, 1, 1, 1, 1, 0],
        'create_private_channels' => [1, 1, 1, 1, 1, 0, 0],
        'view_workload' =>           [1, 1, 0, 1, 1, 0, 0],
        'view_attendance_report' =>  [1, 1, 1, 1, 1, 0, 0],
        'export_data' =>             [1, 1, 1, 0, 0, 0, 0],
        'manage_attendance' =>       [1, 1, 1, 0, 0, 0, 0],
        'manage_payroll' =>          [1, 0, 1, 0, 0, 0, 0],
    ];

}
