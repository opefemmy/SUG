<?php

namespace App\Console\Commands;

use App\Models\AcademicSession;
use App\Models\Department;
use App\Models\Level;
use App\Models\Programme;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SyncLegacyStudents extends Command
{
    protected $signature = 'students:sync-source
        {--dry-run : Inspect and report without changing SUG data}
        {--limit= : Limit the number of source students processed}
        {--session= : Use a specific legacy session name instead of the current session}';

    protected $description = 'Safely synchronize existing student-portal accounts into the SUG portal';

    protected $aliases = ['students:sync-legacy'];

    public function handle(): int
    {
        $lockHandle = fopen(storage_path('framework/student-source-sync.lock'), 'c');
        if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            $this->line('Another student source sync is already running; skipping this run.');
            if (is_resource($lockHandle)) fclose($lockHandle);
            return self::SUCCESS;
        }
        register_shutdown_function(static function () use ($lockHandle): void {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        });

        $legacy = DB::connection('student_source');
        if (!config('database.connections.student_source.database') || !config('database.connections.student_source.username')) {
            $this->error('Student source read-only connection is not configured. Set STUDENT_SOURCE_DB_* in the SUG shared .env.');
            return self::FAILURE;
        }
        try {
            $legacy->getPdo();
        } catch (\Throwable $e) {
            $this->error('Student source read-only database connection failed: '.$e->getMessage());
            return self::FAILURE;
        }

        $session = $this->resolveLegacySession($legacy);
        if (!$session) {
            $this->error('No legacy session could be resolved.');
            return self::FAILURE;
        }
        $semester = $legacy->table('semesters')->where('is_current', 1)->value('name') ?: 'Unknown';
        $targetSession = AcademicSession::where('session_name', $session)->first();
        if (!$targetSession) {
            $this->error("SUG academic session '{$session}' does not exist. Create it before importing.");
            return self::FAILURE;
        }

        $this->info("Source context: session {$session}; semester {$semester}");
        $query = $legacy->table('public_users as pu')
            ->leftJoin('student_profiles as sp', 'sp.user_id', '=', 'pu.id')
            ->leftJoin('schools as sch', 'sch.id', '=', 'sp.school_id')
            ->leftJoin('departments as dep', 'dep.id', '=', 'sp.department_id')
            ->leftJoin('programmes as prog', 'prog.id', '=', 'sp.programme_id')
            ->leftJoin('student_imports as si', function ($join) {
                $join->on('si.id', '=', DB::raw("COALESCE(
                    (SELECT MAX(si2.id) FROM student_imports si2 WHERE si2.matric_number = pu.matric_number),
                    (SELECT MAX(si3.id) FROM student_imports si3 WHERE si3.student_email = pu.username)
                )"));
            })
            ->where('pu.role', 'student')
            ->select([
                'pu.id as source_id', 'pu.first_name', 'pu.middle_name', 'pu.last_name',
                'pu.username', 'pu.phone', 'pu.password_hash', 'pu.matric_number',
                'pu.status as source_status', 'sp.level as profile_level',
                'sp.phone as profile_phone', 'sp.school_id as source_school_id',
                'sp.department_id as source_department_id', 'sp.programme_id as source_programme_id',
                'sch.name as school_name', 'dep.name as department_name', 'prog.name as programme_name',
                'si.school as import_school', 'si.department as import_department',
                'si.programme as import_programme', 'si.student_level as import_student_level',
                'si.level as import_level', 'si.year_of_entry as import_year_of_entry',
            ])
            ->orderBy('pu.id');

        if ($this->option('limit')) $query->limit((int) $this->option('limit'));
        $stats = ['seen' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $schools = School::all();
        $departments = Department::all();
        $programmes = Programme::all();
        $levels = Level::all();
        $studentRoleId = null;
        if (!$this->option('dry-run')) {
            $studentRoleId = DB::table('roles')->where('name', 'student')->where('guard_name', 'web')->value('id');
            if (!$studentRoleId) {
                $studentRoleId = DB::table('roles')->insertGetId([
                    'name' => 'student', 'guard_name' => 'web',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        foreach ($query->cursor() as $source) {
            $stats['seen']++;
            try {
                $matric = trim((string) $source->matric_number);
                $email = strtolower(trim((string) $source->username));
                $name = trim(implode(' ', array_filter([$source->first_name, $source->middle_name, $source->last_name])));
                $level = $this->findLevel($levels, $source->profile_level ?: ($source->import_level ?: $source->import_student_level));
                $school = $this->findByName($schools, $source->school_name ?: $source->import_school);
                $department = $this->findByName($departments, $source->department_name ?: $source->import_department);
                $programme = $this->findByName($programmes, $source->programme_name ?: $source->import_programme);

                $missing = array_filter([
                    !$matric ? 'matric' : null,
                    !$email ? 'email' : null,
                    !$name ? 'name' : null,
                    !$school ? 'school' : null,
                    !$department ? 'department' : null,
                    !$programme ? 'programme' : null,
                    !$level ? 'level' : null,
                ]);
                if ($missing) {
                    $stats['skipped']++;
                    $this->warn("SKIP source #{$source->source_id}: missing ".implode(',', $missing));
                    continue;
                }

                if ($this->option('dry-run')) {
                    $this->line("OK {$matric} | {$name} | {$programme->name} | {$level->level_number} | {$session}");
                    continue;
                }

                DB::transaction(function () use ($source, $email, $name, $matric, $school, $department, $programme, $level, $targetSession, $studentRoleId, &$stats) {
                    $user = User::where('email', $email)->first() ?: User::whereHas('student', fn ($q) => $q->where('matric_no', $matric))->first();
                    $created = !$user;
                    $user ??= new User();
                    $user->fill(['name' => $name, 'email' => $email, 'status' => strtoupper((string) $source->source_status) === 'INACTIVE' ? 'inactive' : 'active']);
                    if (!$user->exists) {
                        $hash = (string) $source->password_hash;
                        $user->password = preg_match('/^\$(2y|2b|argon2i|argon2id)\$/', $hash) ? $hash : Hash::make(Str::random(40));
                    }
                    $user->save();
                    DB::table('model_has_roles')->insertOrIgnore([
                        'role_id' => $studentRoleId,
                        'model_type' => User::class,
                        'model_id' => $user->id,
                    ]);
                    $student = Student::updateOrCreate(['user_id' => $user->id], [
                        'matric_no' => $matric,
                        'school_id' => $school->id,
                        'department_id' => $department->id,
                        'programme_id' => $programme->id,
                        'current_level_id' => $level->id,
                        'session_id' => $targetSession->id,
                        'admission_year' => $this->admissionYear($matric),
                        'status' => $user->status === 'active' ? 'active' : 'inactive',
                    ]);
                    $created ? $stats['created']++ : $stats['updated']++;
                });
            } catch (\Throwable $e) {
                $stats['failed']++;
                $this->error("FAIL source #{$source->source_id}: {$e->getMessage()}");
            }
        }

        $this->table(['Seen', 'Created', 'Updated', 'Skipped', 'Failed'], [[$stats['seen'], $stats['created'], $stats['updated'], $stats['skipped'], $stats['failed']]]);
        return $stats['failed'] ? self::FAILURE : self::SUCCESS;
    }

    private function resolveLegacySession($legacy): ?string
    {
        return $this->option('session') ?: $legacy->table('sessions')->where('is_current', 1)->value('name');
    }

    private function findByName($models, ?string $name)
    {
        if (!$name) return null;
        // Source labels may include an abbreviation, e.g. "Allied Health Sciences (SAHS)".
        $normalized = preg_replace('/\s*\([^)]*\)/', '', trim($name));
        $normalized = preg_replace('/\s+/', ' ', $normalized);
        $lower = strtolower($normalized);
        return $models->first(fn ($model) => strtolower($model->name) === $lower)
            ?: $models->first(fn ($model) => str_contains(strtolower($model->name), $lower));
    }

    private function findLevel($models, $value)
    {
        if (!$value) return null;
        $value = preg_replace('/[^0-9]/', '', (string) $value);
        return $value === '' ? null : $models->first(fn ($model) => str_starts_with((string) $model->level_number, $value));
    }

    private function admissionYear(string $matric): int
    {
        preg_match('/(?:^|[^0-9])(20\d{2})(?:[^0-9]|$)/', $matric, $match);
        return (int) ($match[1] ?? now()->year);
    }
}
