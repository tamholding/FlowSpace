<?php

namespace Database\Seeders;

use App\Models\Activity;
use App\Models\AttendanceRecord;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Event;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\Project;
use App\Models\RolePermission;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\WorkspaceSetting;
use App\Services\Attendance;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Role permissions (always)
        foreach (RolePermission::DEFAULTS as $perm => $flags) {
            foreach (User::ROLES as $i => $role) {
                RolePermission::updateOrCreate(['role' => $role, 'permission' => $perm], ['allowed' => (bool) $flags[$i]]);
            }
        }
        WorkspaceSetting::put('workspace.name', 'Halcyon Studio');

        if (! env('SEED_DEMO_DATA', true)) {
            return;
        }
        $this->demo();
    }

    private function demo(): void
    {
        $people = [
            ['Maya Okafor', 'Head of Product', 'owner', 'Product', 'online'],
            ['Leo Brandt', 'Engineering Manager', 'admin', 'Engineering', 'online'],
            ['Priya Raman', 'Senior Product Designer', 'team_leader', 'Design', 'online'],
            ['Diego Alvarez', 'Senior Frontend Engineer', 'member', 'Engineering', 'away'],
            ['Hana Sato', 'Backend Engineer', 'member', 'Engineering', 'online'],
            ['Tomás Silva', 'Project Manager', 'project_manager', 'Operations', 'busy'],
            ['Amara Nwosu', 'QA Lead', 'team_leader', 'Engineering', 'offline'],
            ['Jonas Weber', 'Data Engineer', 'member', 'Data', 'online'],
            ['Sofia Rossi', 'Marketing Lead', 'project_manager', 'Marketing', 'away'],
            ['Kwame Mensah', 'Customer Success Manager', 'member', 'Customer Success', 'offline'],
            ['Elif Demir', 'HR Manager', 'hr', 'People', 'online'],
            ['Ravi Kapoor', 'Brand Designer (Contractor)', 'guest', 'Design', 'offline'],
        ];
        $colors = ['#0E7469', '#3F5BD9', '#C2410C', '#9D3FB8', '#0369A1', '#B4235A', '#4D7C0F', '#7C4A1E', '#5B4BC4', '#0F766E', '#B45309', '#475569'];
        $depts = [];
        foreach (['Engineering' => 'Platform, web and mobile engineering, plus quality.', 'Design' => 'Product design, research and brand.', 'Product' => 'Roadmap, discovery and product operations.', 'Operations' => 'Delivery management and internal tooling.', 'Data' => 'Analytics engineering and the warehouse.', 'Marketing' => 'Brand, growth and lifecycle marketing.', 'Customer Success' => 'Onboarding, support and renewals.', 'People' => 'Hiring, onboarding and culture.'] as $name => $desc) {
            $depts[$name] = Department::create(['name' => $name, 'description' => $desc]);
        }
        $u = [];
        foreach ($people as $i => [$name, $title, $role, $dept, $status]) {
            $email = Str::of(explode(' ', $name)[0])->ascii()->lower().'@halcyon.studio';
            $u[$i + 1] = User::create(['name' => $name, 'email' => (string) $email, 'password' => 'password', 'title' => $title, 'role' => $role, 'department_id' => $depts[$dept]->id, 'status' => 'offline', 'avatar_color' => $colors[$i], 'weekly_capacity' => $role === 'guest' ? 20 : 40]);
        }
        foreach (['Engineering' => 2, 'Design' => 3, 'Product' => 1, 'Operations' => 6, 'Data' => 8, 'Marketing' => 9, 'Customer Success' => 10, 'People' => 11] as $d => $lead) {
            $depts[$d]->update(['lead_id' => $u[$lead]->id]);
        }

        $projects = [
            ['Atlas Mobile App 2.0', 'ATL', '#0E7469', 6, [6, 1, 2, 3, 4, 5, 7], 'high', 'on_track', -42, 38, 'Rebuild the Atlas companion app with offline sync, a new navigation model and a redesigned task capture flow. Ships to iOS and Android together.'],
            ['Billing Platform Migration', 'BIL', '#3F5BD9', 2, [2, 5, 8, 7, 1], 'urgent', 'at_risk', -60, 12, 'Move subscription billing from the legacy invoicing service to the new metered billing platform with zero downtime and a reconciled ledger.'],
            ['Brand Refresh 2027', 'BRD', '#C2410C', 9, [9, 3, 12, 1], 'medium', 'on_track', -20, 54, 'Evolve the Halcyon identity: wordmark, color system, motion principles and a refreshed marketing site.'],
            ['Customer Onboarding Revamp', 'ONB', '#9D3FB8', 6, [6, 10, 3, 4, 1], 'high', 'on_track', -15, 25, 'Cut time-to-first-value for new workspaces from 3 days to under 1 hour with guided setup, templates and in-app checklists.'],
            ['Data Warehouse v3', 'DWH', '#0369A1', 8, [8, 5, 2], 'medium', 'on_track', -30, 80, 'Consolidate event pipelines into a single modeled warehouse with documented metrics and freshness alerts.'],
            ['Spring Hiring Cohort', 'HIR', '#B4235A', 11, [11, 1, 2, 3], 'low', 'on_hold', -10, 96, 'Hire 6 engineers and 2 designers for the spring cohort with a consistent interview loop.'],
        ];
        $p = [];
        foreach ($projects as [$name, $key, $color, $mgr, $members, $prio, $health, $start, $end, $desc]) {
            $proj = Project::create(['name' => $name, 'key' => $key, 'color' => $color, 'manager_id' => $u[$mgr]->id, 'priority' => $prio, 'health' => $health, 'start_date' => now()->addDays($start), 'deadline' => now()->addDays($end), 'description' => $desc, 'created_by' => $u[$mgr]->id]);
            $proj->members()->sync(collect($members)->mapWithKeys(fn ($m) => [$u[$m]->id => ['is_favorite' => in_array($key, ['ATL', 'BIL', 'ONB'], true)]])->all());
            $p[$key] = $proj;
        }

        // key, title, status, priority, assignee, collaborators, start, due, tags, estimate, logged minutes, subtasks [title, done]
        $tasks = [
            ['ATL', 'Offline sync conflict resolution UI', 'in_progress', 'urgent', 4, [3, 5, 1], -6, 2, ['Mobile', 'Sync'], 16, 610, [['Design conflict sheet states', 1], ['Implement field-level merge', 1], ['Telemetry for conflict outcomes', 0], ['QA on low-end Android', 0]]],
            ['ATL', 'New bottom navigation with 5 tabs', 'review', 'high', 3, [4, 1], -10, 1, ['Mobile', 'Design'], 10, 540, [['Tab icons', 1], ['Badge states', 1], ['Motion spec', 1]]],
            ['ATL', 'Quick capture widget for iOS home screen', 'todo', 'medium', 4, [], 3, 12, ['iOS'], 12, 0, [['Widget timeline provider', 0], ['Deep link into capture', 0]]],
            ['ATL', 'Push notification permission priming screen', 'todo', 'low', 1, [3], 1, 9, ['Mobile', 'Growth'], 4, 0, []],
            ['ATL', 'Background sync battery profiling', 'done', 'high', 5, [7], -18, -5, ['Performance'], 8, 470, []],
            ['ATL', 'Regression suite for sync edge cases', 'in_progress', 'high', 7, [5], -3, 4, ['QA'], 14, 300, [['Airplane mode toggles', 1], ['Clock skew', 0], ['Large attachments', 0]]],
            ['ATL', 'Accessibility pass on task capture', 'todo', 'medium', 3, [7], 5, 15, ['A11y'], 6, 0, []],
            ['BIL', 'Dual-write invoices to new ledger', 'in_progress', 'urgent', 5, [2, 8], -8, -1, ['Backend', 'Migration'], 20, 1180, [['Flag plumbing', 1], ['Drift alerting', 1], ['Backfill job', 0], ['Runbook update', 0]]],
            ['BIL', 'Reconcile November ledger differences', 'review', 'urgent', 8, [2, 1], -4, 0, ['Finance', 'Data'], 8, 420, []],
            ['BIL', 'Cutover rehearsal in staging', 'todo', 'high', 2, [5, 7], 2, 6, ['Migration'], 6, 0, []],
            ['BIL', 'Proration rules for mid-cycle upgrades', 'done', 'high', 5, [], -20, -7, ['Backend'], 10, 640, []],
            ['BIL', 'Customer comms for invoice format change', 'todo', 'medium', 1, [10], 0, 8, ['Comms'], 3, 0, []],
            ['BIL', 'Load test metered usage ingestion', 'in_progress', 'high', 7, [5], -2, 3, ['QA', 'Performance'], 8, 180, []],
            ['BRD', 'Wordmark exploration round 2', 'review', 'high', 12, [3, 9], -7, 3, ['Brand'], 12, 600, []],
            ['BRD', 'Color system with accessible pairs', 'in_progress', 'medium', 3, [12], -2, 10, ['Brand', 'A11y'], 8, 150, []],
            ['BRD', 'Marketing site information architecture', 'todo', 'medium', 9, [1], 4, 18, ['Web'], 6, 0, []],
            ['BRD', 'Brand audit and competitor review', 'done', 'medium', 9, [3], -20, -10, ['Research'], 10, 560, []],
            ['ONB', 'Guided setup checklist component', 'in_progress', 'high', 4, [3], -4, 5, ['Web', 'Growth'], 12, 380, [['Checklist data model', 1], ['Dismiss and resume', 0]]],
            ['ONB', 'Template gallery for new workspaces', 'todo', 'medium', 3, [10], 2, 14, ['Design'], 8, 0, []],
            ['ONB', 'Activation metrics dashboard', 'todo', 'high', 6, [8], -5, -2, ['Data'], 6, 0, []],
            ['ONB', 'Welcome email sequence copy', 'review', 'low', 10, [9], -5, 2, ['Comms'], 4, 200, []],
            ['DWH', 'Model subscription facts table', 'in_progress', 'medium', 8, [5], -6, 7, ['dbt'], 10, 330, []],
            ['DWH', 'Freshness alerts for event pipelines', 'todo', 'medium', 5, [8], 6, 20, ['Alerting'], 6, 0, []],
            ['DWH', 'Metric definitions glossary', 'done', 'low', 8, [1], -20, -4, ['Docs'], 4, 240, []],
            ['HIR', 'Structured interview rubric for frontend', 'in_progress', 'medium', 11, [2, 4], -3, 9, ['Hiring'], 5, 90, []],
        ];
        $t = [];
        foreach ($tasks as $i => [$key, $title, $status, $prio, $as, $collab, $start, $due, $tags, $est, $logged, $subs]) {
            $proj = $p[$key];
            $proj->increment('task_counter');
            $task = Task::create(['project_id' => $proj->id, 'number' => $proj->fresh()->task_counter, 'title' => $title, 'description' => "Context and acceptance criteria for “{$title}”. Keep the discussion in this task so decisions stay with the work.", 'status' => $status, 'priority' => $prio, 'assignee_id' => $u[$as]->id, 'start_date' => now()->addDays($start), 'due_date' => now()->addDays($due), 'tags' => $tags, 'category' => $tags[0], 'estimate_hours' => $est, 'position' => $i, 'completed_at' => $status === 'done' ? now()->addDays($due) : null, 'created_by' => $proj->manager_id, 'created_at' => now()->addDays($start - 2)]);
            $task->collaborators()->sync(collect($collab)->map(fn ($c) => $u[$c]->id)->all());
            foreach ($subs as $j => [$st, $done]) $task->subtasks()->create(['title' => $st, 'is_done' => (bool) $done, 'position' => $j]);
            if ($logged) TimeEntry::create(['task_id' => $task->id, 'user_id' => $u[$as]->id, 'started_at' => now()->subDays(2), 'ended_at' => now()->subDays(2)->addMinutes($logged), 'minutes' => $logged]);
            Activity::create(['subject_type' => $task->getMorphClass(), 'subject_id' => $task->id, 'project_id' => $proj->id, 'user_id' => $proj->manager_id, 'action' => 'task.created', 'description' => 'created this task', 'created_at' => now()->addDays($start - 2)]);
            if ($status !== 'todo') Activity::create(['subject_type' => $task->getMorphClass(), 'subject_id' => $task->id, 'project_id' => $proj->id, 'user_id' => $u[$as]->id, 'action' => 'task.status', 'description' => 'moved this task to '.ucwords(str_replace('_', ' ', $status)), 'created_at' => now()->subHours(3 + $i)]);
            $t[$i] = $task;
        }
        // completed tasks spread over past weeks for the productivity chart
        foreach (range(1, 60) as $n) {
            $proj = collect($p)->random();
            $proj->increment('task_counter');
            $when = now()->subDays(rand(1, 84));
            Task::create(['project_id' => $proj->id, 'number' => $proj->fresh()->task_counter, 'title' => collect(['Fix flaky test in', 'Polish empty state for', 'Write docs for', 'Review copy for', 'Instrument analytics for', 'Refactor'])->random().' '.collect(['task list', 'settings', 'invoices', 'sync queue', 'search', 'onboarding'])->random(), 'status' => 'done', 'priority' => collect(Task::PRIORITIES)->random(), 'assignee_id' => $u[rand(2, 11)]->id, 'start_date' => $when->copy()->subDays(4), 'due_date' => $when->copy()->addDays(rand(-2, 3)), 'tags' => [], 'estimate_hours' => rand(2, 8), 'position' => 100 + $n, 'completed_at' => $when, 'created_by' => $proj->manager_id, 'created_at' => $when->copy()->subDays(rand(1, 6))]);
        }
        $t[0]->comments()->createMany([
            ['user_id' => $u[3]->id, 'body' => 'Uploaded the v2 conflict sheet. Field-level merge now shows a diff per field, with "Keep both" for notes.', 'created_at' => now()->subHours(26)],
            ['user_id' => $u[4]->id, 'body' => 'Looks great. Do we auto-resolve when only timestamps differ? I would rather not show a sheet for that.', 'created_at' => now()->subHours(25)],
            ['user_id' => $u[5]->id, 'body' => 'Yes, the sync engine already drops timestamp-only conflicts server-side.', 'created_at' => now()->subHours(24)],
            ['user_id' => $u[1]->id, 'body' => '@Diego can we have a build on TestFlight by Friday so support can try it?', 'created_at' => now()->subMinutes(95)],
        ]);

        // channels
        $all = collect($u)->pluck('id')->all();
        $staff = collect($u)->reject(fn ($x) => $x->role === 'guest')->pluck('id')->all();
        $ch = fn ($name, $type, $topic, $members, $extra = []) => tap(Conversation::create(['type' => 'channel', 'name' => $name, 'channel_type' => $type, 'topic' => $topic, 'created_by' => $u[1]->id, 'last_message_at' => now()] + $extra), fn ($c) => $c->members()->sync($members));
        $c = [
            'general' => $ch('general', 'company', 'Company-wide news and questions', $all),
            'announcements' => $ch('announcements', 'company', 'Updates from leadership', $all),
            'atlas' => $ch('proj-atlas-mobile', 'project', 'Atlas 2.0 · Beta soon · Standup 10:00', $p['ATL']->members()->pluck('users.id')->all(), ['project_id' => $p['ATL']->id]),
            'billing' => $ch('proj-billing-migration', 'project', 'Cutover window is locked. Escalations to Leo.', $p['BIL']->members()->pluck('users.id')->all(), ['project_id' => $p['BIL']->id]),
            'design' => $ch('design', 'department', 'Critiques on Tuesdays and Thursdays', [$u[3]->id, $u[12]->id, $u[1]->id, $u[9]->id], ['department_id' => $depts['Design']->id]),
            'engineering' => $ch('engineering', 'department', 'Deploys, incidents and RFCs', [$u[2]->id, $u[4]->id, $u[5]->id, $u[7]->id, $u[8]->id, $u[1]->id], ['department_id' => $depts['Engineering']->id]),
            'leadership' => $ch('leadership', 'company', 'Planning and headcount', [$u[1]->id, $u[2]->id, $u[6]->id, $u[9]->id], ['is_private' => true]),
            'random' => $ch('random', 'company', 'Pets, playlists and lunch spots', $staff),
        ];
        foreach (['BRD' => 'proj-brand-refresh', 'ONB' => 'proj-onboarding', 'DWH' => 'proj-data-warehouse', 'HIR' => 'proj-hiring'] as $k => $name) {
            $ch($name, 'project', $p[$k]->name, $p[$k]->members()->pluck('users.id')->all(), ['project_id' => $p[$k]->id]);
        }
        $say = function (Conversation $conv, int $who, int $minsAgo, string $body, array $react = [], bool $pin = false) use ($u) {
            $m = $conv->messages()->create(['user_id' => $u[$who]->id, 'body' => $body, 'type' => 'text', 'created_at' => now()->subMinutes($minsAgo), 'pinned_at' => $pin ? now()->subMinutes($minsAgo) : null, 'pinned_by' => $pin ? $u[$who]->id : null]);
            foreach ($react as $emoji => $ids) foreach ($ids as $id) MessageReaction::create(['message_id' => $m->id, 'user_id' => $u[$id]->id, 'emoji' => $emoji]);
            $conv->update(['last_message_at' => now()->subMinutes($minsAgo)]);
            return $m;
        };
        $say($c['atlas'], 6, 1560, 'Morning team. Beta build 2.0.0 (412) is on TestFlight. Release notes are in the PRD.', ['🎉' => [3, 4, 5], '👍' => [1]], true);
        $say($c['atlas'], 3, 1540, 'New bottom nav designs are ready for review. Final call on the Inbox icon today please.');
        $crash = $say($c['atlas'], 7, 300, 'Heads up: two crashes on Android 12 when toggling airplane mode mid-sync. Repro steps in ATL-6.');
        foreach ([[5, 280, 'Looking. Probably the WorkManager constraint.'], [7, 260, 'Confirmed it only happens with more than 50 pending ops.'], [5, 240, 'Fix pushed to the branch, can you re-run the suite?']] as [$w, $m, $b]) {
            $c['atlas']->messages()->create(['user_id' => $u[$w]->id, 'parent_id' => $crash->id, 'body' => $b, 'created_at' => now()->subMinutes($m)]);
        }
        $crash->update(['reply_count' => 3]);
        $say($c['atlas'], 5, 180, 'Sync engine 0.9 is merged. Conflicts that differ only by timestamp no longer reach the client.', ['🚀' => [4, 6, 1], '🙌' => [7]]);
        $say($c['atlas'], 1, 140, 'Great progress. @Tomás can we confirm the beta invite list by Thursday? Support wants 40 seats.');
        $say($c['atlas'], 4, 38, '@Maya quick one: the TestFlight build for the conflict sheet will be ready Friday morning.');
        $say($c['general'], 11, 1680, 'Please welcome Ana and Joon who join Engineering on Monday! 👋', ['👋' => [1, 2, 4, 5, 8], '🎉' => [3, 9]]);
        $say($c['general'], 2, 360, 'Reminder: the office wifi upgrade happens Saturday 9:00 to 13:00.');
        $say($c['announcements'], 1, 1800, 'Q1 planning starts on the 9th. Each team lead gets a planning template by Friday.', ['👍' => [2, 3, 6, 9]], true);
        $say($c['billing'], 2, 420, 'Cutover rehearsal is booked. Runbook is pinned.', [], true);
        $say($c['billing'], 8, 180, 'November diff is down to 6 open mismatches, all manual credits.', ['🙏' => [2, 1]]);
        $say($c['billing'], 5, 75, 'Dual-write flag is at 50% in production. Drift is at 0.002%.');
        $say($c['design'], 12, 1200, 'Round 2 wordmarks are in Figma. Direction B is my favorite.');
        $say($c['design'], 3, 1140, 'B reads best at small sizes. Can we try a tighter "a"?', ['👍' => [9]]);
        $say($c['engineering'], 4, 120, 'RFC: moving the web app to the new router. Comments by Monday please.');
        $say($c['engineering'], 7, 50, 'Nightly suite is green again after the flaky date-picker fix.', ['✅' => [2, 4]]);
        $say($c['random'], 5, 480, 'Lunch recommendation: the new ramen place on Elm St. Get the yuzu shio.', ['🍜' => [4, 8, 11]]);
        $dm = function (array $ids, ?string $name = null) use ($u) {
            $conv = Conversation::create(['type' => count($ids) === 2 ? 'dm' : 'group', 'name' => $name, 'created_by' => $u[$ids[0]]->id, 'last_message_at' => now()]);
            $conv->members()->sync(collect($ids)->map(fn ($i) => $u[$i]->id)->all());
            return $conv;
        };
        $d1 = $dm([1, 3]);
        $say($d1, 3, 1620, 'Hey! Do you have 10 minutes to look at the bottom nav before crit?');
        $say($d1, 1, 1600, 'The Inbox badge is great. I would drop the label on Profile so the bar breathes.', ['👍' => [3]]);
        $say($d1, 3, 25, 'Can you approve ATL-2 when you get a sec? It is in Review.');
        $d2 = $dm([1, 2]);
        $say($d2, 2, 360, 'Rehearsal is booked. I added you as an optional attendee.');
        $say($d2, 1, 350, 'Perfect, I will join the first hour.');
        $say($d2, 2, 55, 'FYI the reconciliation is almost done. Hana and Jonas did great work.');
        $g = $dm([1, 3, 4, 6], 'Atlas design sync');
        $say($g, 6, 240, 'Design sync moved to 14:30.');
        $say($g, 4, 90, 'Same. I will demo the conflict sheet.', ['🔥' => [1, 3]]);
        // mark everything read except the latest few for Maya
        foreach (Conversation::with('members')->get() as $conv) {
            $max = (int) $conv->messages()->max('id');
            foreach ($conv->members as $m) {
                $conv->members()->updateExistingPivot($m->id, ['last_read_message_id' => $m->id === $u[1]->id ? max(0, $max - (in_array($conv->id, [$c['atlas']->id, $d1->id], true) ? 2 : 0)) : $max]);
            }
        }

        // events
        $ev = function ($title, $type, $day, $h, $dur, $who, $loc) use ($u) {
            $e = Event::create(['title' => $title, 'type' => $type, 'starts_at' => now()->startOfDay()->addDays($day)->addMinutes((int) ($h * 60)), 'ends_at' => now()->startOfDay()->addDays($day)->addMinutes((int) (($h + $dur) * 60)), 'location' => $loc, 'created_by' => $u[$who[0]]->id]);
            $e->attendees()->sync(collect($who)->mapWithKeys(fn ($i, $k) => [$u[$i]->id => ['rsvp' => $k === 0 ? 'yes' : collect(['yes', 'yes', 'maybe', 'pending'])->random()]])->all());
        };
        $ev('Atlas standup', 'meeting', 0, 10, .25, [6, 1, 3, 4, 5, 7], 'Huddle in #proj-atlas-mobile');
        $ev('Atlas design sync', 'meeting', 0, 14.5, .5, [6, 1, 3, 4], 'Video call');
        $ev('Design critique', 'meeting', 0, 15, 1, [3, 12, 1, 9], 'Studio room 2');
        $ev('1:1 Maya / Leo', 'meeting', 1, 11, .5, [1, 2], 'Video call');
        $ev('Customer advisory board', 'meeting', 2, 16, 1, [1, 10, 6], 'Video call');
        $ev('Engineering all-hands', 'team', 3, 16, 1, [2, 4, 5, 7, 8, 1], 'Main room');
        $ev('Billing cutover rehearsal', 'meeting', 6, 9, 3, [2, 5, 7, 8, 1], 'War room bridge');
        $ev('Q1 planning kickoff', 'team', 7, 13, 2, [1, 2, 3, 6, 9], 'Main room');
        $ev('Holiday party', 'team', 15, 18, 4, array_keys($u), 'Rooftop, Level 9');

        // salaries (demo) and a public holiday
        foreach ($u as $i => $person) {
            if ($person->role !== 'guest') $person->forceFill(['salary' => [1 => 45000, 2 => 38000][$i] ?? 18000 + ($i * 1500)])->save();
        }
        \App\Models\Holiday::updateOrCreate(['date' => now()->year.'-01-25'], ['name' => 'Police Day / Revolution Day']);
        \App\Models\Holiday::updateOrCreate(['date' => (now()->year + 1).'-01-07'], ['name' => 'Coptic Christmas']);
        WorkspaceSetting::put('attendance.office_lat', 30.0444);
        WorkspaceSetting::put('attendance.office_lng', 31.2357);

        // attendance history (last 30 days) for staff
        foreach (collect($u)->reject(fn ($x) => $x->role === 'guest') as $person) {
            for ($i = 30; $i >= 1; $i--) {
                $day = now()->subDays($i);
                if (! Attendance::isWorkday($day) || rand(1, 100) <= 4) continue;
                $in = $day->copy()->setTime(9, 0)->addMinutes(rand(-20, 110));
                $out = $day->copy()->setTime(17, 30)->addMinutes(rand(0, 120));
                $late = Attendance::at(Attendance::settings()['late_after'], $day);
                $eod = Attendance::at(Attendance::settings()['end_of_day'], $day);
                if (rand(1, 100) <= 8) $out = $eod->copy()->subMinutes(rand(30, 150)); // sometimes leaves early, with a reason
                $early = $out->lt($eod) ? (int) $out->diffInMinutes($eod) : 0;
                AttendanceRecord::create(['user_id' => $person->id, 'work_date' => $day->toDateString(), 'check_in_at' => $in, 'check_out_at' => $out, 'is_late' => $in->gt($late), 'late_minutes' => $in->gt($late) ? (int) $late->diffInMinutes($in) : 0, 'worked_minutes' => (int) $in->diffInMinutes($out),
                    'early_leave_minutes' => $early, 'early_leave_reason' => $early ? collect(['Doctor appointment', 'Picking up my kids', 'Family emergency', 'Bank errand before it closes'])->random() : null]);
            }
        }
        // a few people already in today (not Maya, so the demo user can try checking in)
        if (Attendance::isWorkday()) {
            foreach ([2, 3, 5, 8, 11] as $i) {
                $in = now()->startOfDay()->setTime(8, 40)->addMinutes(rand(0, 60));
                if ($in->lt(now())) AttendanceRecord::create(['user_id' => $u[$i]->id, 'work_date' => now()->toDateString(), 'check_in_at' => $in]);
            }
        }


        // a few notifications for Maya
        $n = fn ($event, $actor, $title, $body, $link) => \App\Services\Notifier::send($u[1], $event, $title, $body, $link, $u[$actor]);
        $n('mention', 4, 'Diego Alvarez mentioned you in #proj-atlas-mobile', '@Maya quick one: the TestFlight build for the conflict sheet will be ready Friday morning.', "/chat/{$c['atlas']->id}");
        $n('task_assigned', 3, 'Priya Raman asked you to review '.$t[1]->key.' '.$t[1]->title, '', "/tasks/{$t[1]->id}");
        $n('message', 3, 'Priya Raman sent you a message', 'Can you approve ATL-2 when you get a sec?', "/chat/{$d1->id}");
        $n('task_status', 8, 'Jonas Weber moved '.$t[8]->key.' to Review', $t[8]->title, "/tasks/{$t[8]->id}");
        $n('project', 2, 'Billing Platform Migration is now at risk', '', "/projects/{$p['BIL']->id}");
    }
}
