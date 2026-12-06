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
    protected $signature = 'students:sync-source|students:sync-legacy
        {--dry-run : Inspect and report without changing SUG data}
        {--limit= : Limit the number of source students processed}
        {--session= : Use a specific legacy session name instead of the current session}';

    protected $description = 'Safely synchronize existing student-portal accounts into the SUG portal';

    public function handle(): int
    {
        $legacy = $this->resolveSourceConnection();
        if (!$legacy) return self::FAILURE;
        try {
            $legacy->getPdo();
        } catch (\Throwable $e) {
            $this->error('Student source database connection failed: '.$e->getMessage());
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
            ->where('pu.role', 'student')
            ->select([
                'pu.id as source_id', 'pu.first_name', 'pu.middle_name', 'pu.last_name',
                'pu.username', 'pu.phone', 'pu.password_hash', 'pu.matric_number',
                'pu.status as source_status', 'sp.level as profile_level',
                'sp.phone as profile_phone', 'sp.school_id as source_school_id',
                'sp.department_id as source_department_id', 'sp.programme_id as source_programme_id',
                'sch.name as school_name', 'dep.name as department_name', 'prog.name as programme_name',
            ])
            ->orderBy('pu.id');

        if ($this->option('limit')) $query->limit((int) $this->option('limit'));
        $stats = ['seen' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($query->cursor() as $source) {
            $stats['seen']++;
            try {
                $matric = trim((string) $source->matric_number);
                $email = strtolower(trim((string) $source->username));
                $name = trim(implode(' ', array_filter([$source->first_name, $source->middle_name, $source->last_name])));
                $import = $legacy->table('student_imports')
                    ->where(function ($q) use ($matric, $email) {
                        $q->where('matric_number', $matric)->orWhereRaw('LOWER(student_email) = ?', [$email]);
                    })->orderByDesc('id')->first();
                $level = $this->findLevel($source->profile_level ?: ($import->level ?? $import->student_level ?? null));
                $school = $this->findByName(School::query(), $source->school_name ?: ($import->school ?? null));
                $department = $this->findByName(Department::query(), $source->department_name ?: ($import->department ?? null));
                $programme = $this->findByName(Programme::query(), $source->programme_name ?: ($import->programme ?? null));

                if (!$matric || !$email || !$name || !$school || !$department || !$programme || !$level) {
                    $stats['skipped']++;
                    $this->warn("SKIP source #{$source->source_id}: missing matric/email/name or academic mapping");
                    continue;
                }

                if ($this->option('dry-run')) {
                    $this->line("OK {$matric} | {$name} | {$programme->name} | {$level->level_number} | {$session}");
                    continue;
                }

                DB::transaction(function () use ($source, $email, $name, $matric, $school, $department, $programme, $level, $targetSession, &$stats) {
                    $user = User::where('email', $email)->first() ?: User::whereHas('student', fn ($q) => $q->where('matric_no', $matric))->first();
                    $created = !$user;
                    $user ??= new User();
                    $user->fill(['name' => $name, 'email' => $email, 'status' => strtoupper((string) $source->source_status) === 'INACTIVE' ? 'inactive' : 'active']);
                    if (!$user->exists) {
                        $hash = (string) $source->password_hash;
                        $user->password = preg_match('/^\$(2y|2b|argon2i|argon2id)\$/', $hash) ? $hash : Hash::make(Str::random(40));
                    }
                    $user->save();
                    $user->assignRole('student');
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

    private function resolveSourceConnection()
    {
        try {
            if (DB::connection()->getSchemaBuilder()->hasTable('public_users')) return DB::connection();
        } catch (\Throwable) {
            // The source may be the separate existing student portal database.
        }

        $paths = [
            '/home/newportalroot/repos/portal_node_IJERO/.env',
            base_path('../portal_node_IJERO/.env'),
        ];
        foreach ($paths as $path) {
            if (!is_readable($path)) continue;
            $values = [];
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (preg_match('/^\s*(DB_HOST|DB_PORT|DB_NAME|DB_USER|DB_PASS)\s*=\s*["\']?(.*?)["\']?\s*$/', $line, $m)) {
                    $values[$m[1]] = trim($m[2]);
                }
            }
            if (empty($values['DB_NAME']) || empty($values['DB_USER'])) continue;
            config(['database.connections.student_source' => [
                'driver' => 'mysql', 'host' => $values['DB_HOST'] ?? '127.0.0.1',
                'port' => $values['DB_PORT'] ?? '3306', 'database' => $values['DB_NAME'],
                'username' => $values['DB_USER'], 'password' => $values['DB_PASS'] ?? '',
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '', 'strict' => true, 'engine' => null,
            ]]);
            return DB::connection('student_source');
        }
        $this->error('Could not locate the existing student portal database. No new variables are required when its .env is at the normal production path.');
        return null;
    }

    private function findByName($query, ?string $name)
    {
        if (!$name) return null;
        $normalized = preg_replace('/\s+/', ' ', trim($name));
        return $query->whereRaw('LOWER(name) = ?', [strtolower($normalized)])->first()
            ?: $query->where('name', 'like', '%'.$normalized.'%')->first();
    }

    private function findLevel($value)
    {
        if (!$value) return null;
        $value = preg_replace('/[^0-9]/', '', (string) $value);
        return $value === '' ? null : Level::where('level_number', $value)->first();
    }

    private function admissionYear(string $matric): int
    {
        preg_match('/(?:^|[^0-9])(20\d{2})(?:[^0-9]|$)/', $matric, $match);
        return (int) ($match[1] ?? now()->year);
    }
}
