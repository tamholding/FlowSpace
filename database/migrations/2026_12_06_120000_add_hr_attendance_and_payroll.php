<?php

use App\Models\RolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HR: office location check, early-leave reasons, holidays, HR notes, salaries and payslips,
 * the HR role and its permissions. Safe to run on a live database: it only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->decimal('check_in_lat', 10, 7)->nullable();
            $table->decimal('check_in_lng', 10, 7)->nullable();
            $table->unsignedInteger('check_in_distance')->nullable(); // meters from the office
            $table->decimal('check_out_lat', 10, 7)->nullable();
            $table->decimal('check_out_lng', 10, 7)->nullable();
            $table->unsignedInteger('check_out_distance')->nullable();
            $table->unsignedInteger('early_leave_minutes')->default(0);
            $table->text('early_leave_reason')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->decimal('salary', 12, 2)->nullable();
        });

        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name', 120);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('attendance_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('work_date')->nullable();
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('payslips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('month', 7); // YYYY-MM
            $table->decimal('base_salary', 12, 2);
            $table->unsignedInteger('workdays')->default(0);
            $table->unsignedInteger('present_days')->default(0);
            $table->unsignedInteger('absent_days')->default(0);
            $table->unsignedInteger('worked_minutes')->default(0);
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('early_leave_minutes')->default(0);
            $table->decimal('late_deduction', 12, 2)->default(0);
            $table->decimal('early_deduction', 12, 2)->default(0);
            $table->decimal('absence_deduction', 12, 2)->default(0);
            $table->decimal('net_salary', 12, 2);
            $table->string('currency', 8)->default('EGP');
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('emailed_at')->nullable();
            $table->string('email_error')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'month']);
        });

        // Permissions for the new HR role and the new HR permissions. Existing rows are left as they are.
        $roles = ['owner', 'admin', 'hr', 'project_manager', 'team_leader', 'member', 'guest'];
        foreach (RolePermission::DEFAULTS as $perm => $flags) {
            foreach ($roles as $i => $role) {
                $exists = DB::table('role_permissions')->where('role', $role)->where('permission', $perm)->exists();
                if (! $exists) {
                    DB::table('role_permissions')->insert(['role' => $role, 'permission' => $perm, 'allowed' => (bool) $flags[$i]]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payslips');
        Schema::dropIfExists('attendance_notes');
        Schema::dropIfExists('holidays');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('salary'));
        Schema::table('attendance_records', fn (Blueprint $t) => $t->dropColumn(['check_in_lat', 'check_in_lng', 'check_in_distance', 'check_out_lat', 'check_out_lng', 'check_out_distance', 'early_leave_minutes', 'early_leave_reason']));
        DB::table('role_permissions')->whereIn('permission', ['manage_attendance', 'manage_payroll'])->orWhere('role', 'hr')->delete();
    }
};
