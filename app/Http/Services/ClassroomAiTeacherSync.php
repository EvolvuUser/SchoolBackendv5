<?php

namespace App\Http\Services;

use App\Models\Setting;
use App\Models\Teacher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ClassroomAiTeacherSync
{
    public const ENABLED_STATUSES = ['Trial', 'Active', 'Retrying', 'Completed'];

    public const DISABLED_STATUSES = ['Halted', 'Cancelled', 'Expired'];

    public function __construct(private ClassroomAi $classroomAi) {}

    public function enabledForSchool(?string $school): bool
    {
        return in_array($school, config('services.classroom_ai.schools'), true);
    }

    public function canManageTeachers(?string $role): bool
    {
        return in_array($role, ['A', 'M', 'U'], true);
    }

    public function matchesConnectedSchool(string $school): bool
    {
        return $school === DB::table('school_settings')->where('is_active', 'Y')->value('short_name');
    }

    public function prepareNewTeacher(Teacher $teacher, ?string $school, ?string $role, ?string $actorRole): void
    {
        if ($role !== 'T' || !$this->canManageTeachers($actorRole)
            || !$this->enabledForSchool($school) || !$this->matchesConnectedSchool($school)) {
            return;
        }

        if (!Schema::hasColumn('teacher', 'classroom_ai_pending_password')) {
            Log::warning('Classroom AI teacher onboarding migration is missing.', ['school' => $school]);
            return;
        }

        $teacher->classroom_ai_pending_password = $this->newSetupPassword();
    }

    public function syncPending(?string $school, ?string $academicYear, iterable $teacherIds): void
    {
        if (!$academicYear || !$this->enabledForSchool($school)) {
            return;
        }

        $teacherIds = collect($teacherIds)->filter()->unique();
        if ($teacherIds->isEmpty()) {
            return;
        }

        try {
            if (!$this->matchesConnectedSchool($school)) {
                return;
            }

            foreach ($teacherIds as $teacherId) {
                try {
                    $this->syncTeacher($school, $teacherId, 'Active', $academicYear, pendingOnly: true);
                } catch (ValidationException) {
                    // Wait for a valid teacher profile and subject assignment.
                } catch (\Throwable $exception) {
                    Log::warning('Automatic Classroom AI teacher sync failed.', [
                        'school' => $school,
                        'teacher_id' => $teacherId,
                        'status' => $exception instanceof HttpException ? $exception->getStatusCode() : null,
                    ]);
                }
            }
        } catch (\Throwable) {
            Log::warning('Could not verify the school for automatic Classroom AI sync.', ['school' => $school]);
        }
    }

    public function syncTeacher(
        string $school,
        string $teacherId,
        string $status,
        ?string $academicYear,
        array $details = [],
        bool $pendingOnly = false,
    ): ?array {
        return DB::transaction(function () use ($school, $teacherId, $status, $academicYear, $details, $pendingOnly) {
            $teacher = Teacher::query()->select('teacher.*', 'isDelete as deleted_flag')->lockForUpdate()->findOrFail($teacherId);
            $pending = $teacher->classroom_ai_pending_password;
            if ($pendingOnly && $pending === null) {
                return null;
            }
            if (!array_key_exists('classroom_ai_access', $teacher->getAttributes())) {
                throw new HttpException(503, 'Classroom AI access tracking is not installed for this school.');
            }

            $payload = ['externalTeacherId' => $school . ':' . $teacher->getKey(), 'status' => $status];
            $enable = in_array($status, self::ENABLED_STATUSES, true);
            $firstSync = $enable && in_array($teacher->classroom_ai_access, [null, 'none'], true);
            if ($enable) {
                $payload += $this->profile($teacher, $academicYear) + $details;
                if ($firstSync) {
                    $payload += $this->initialPlanDetails($school, $academicYear, $payload);
                }
                if ($pending !== null && !isset($payload['password'])) {
                    $payload['password'] = $pending;
                }
            }

            $result = $this->classroomAi->syncTeacher(
                $payload,
                $enable ? fn (?string $field, array $sent) => $this->planFallback($field, $school, $academicYear, $sent) : null,
                $firstSync ? fn () => $this->newSetupPassword() : null,
            );
            if ($enable !== ($result['access'] === 'enabled')) {
                throw new HttpException(502, 'Classroom AI did not confirm the requested access state.');
            }
            $teacher->classroom_ai_access = $result['access'];
            if ($pending !== null) {
                $teacher->classroom_ai_pending_password = null;
            }
            $teacher->save();

            return $result;
        });
    }

    private function newSetupPassword(): string
    {
        return 'Aa1!' . bin2hex(random_bytes(16));
    }

    private function initialPlanDetails(string $school, string $academicYear, array $payload): array
    {
        $courses = $payload['planCourses'] ?? $this->configuredPlanCourses($school, $payload['grade']);
        if (!$courses) {
            return [];
        }

        $dates = !isset($payload['planStartDate']) && !isset($payload['planEndDate'])
            ? $this->academicYearPlanDates($academicYear)
            : [];

        return ['planCourses' => $courses] + $dates;
    }

    private function planFallback(?string $field, string $school, string $academicYear, array $payload): array
    {
        $datesOmitted = !isset($payload['planStartDate']) && !isset($payload['planEndDate']);
        $coursesOmitted = !isset($payload['planCourses']);
        $vendorNeedsDates = in_array($field, ['planstartdate', 'planenddate'], true) && $datesOmitted;
        $vendorNeedsCourses = $field === 'plancourses' && $coursesOmitted;

        if (!$vendorNeedsDates && !$vendorNeedsCourses) {
            return [];
        }

        $defaults = [];
        if ($coursesOmitted) {
            $courses = $this->configuredPlanCourses($school, $payload['grade']);
            if ($courses) {
                $defaults['planCourses'] = $courses;
            } elseif ($vendorNeedsCourses) {
                return [];
            }
        }

        $dates = $datesOmitted ? $this->academicYearPlanDates($academicYear) : [];
        if ($vendorNeedsDates && !$dates) {
            return [];
        }

        return $defaults + $dates;
    }

    private function configuredPlanCourses(string $school, array $grades): array
    {
        $schoolCourses = config('services.classroom_ai.courses_by_grade', [])[$school] ?? [];

        return collect($grades)
            ->flatMap(static fn ($grade) => (array) ($schoolCourses[$grade] ?? $schoolCourses['*'] ?? []))
            ->filter(static fn ($code) => is_string($code) && trim($code) !== '')
            ->map(static fn (string $code) => trim($code))
            ->unique()->values()->all();
    }

    private function academicYearPlanDates(string $academicYear): array
    {
        $settings = Setting::query()->where('academic_yr', $academicYear)
            ->orderByDesc('active')->first(['academic_yr_from', 'academic_yr_to']);
        $dates = [
            'planStartDate' => $settings?->academic_yr_from,
            'planEndDate' => $settings?->academic_yr_to,
        ];

        $validator = Validator::make($dates, [
            'planStartDate' => ['required', 'date_format:Y-m-d'],
            'planEndDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:planStartDate'],
        ]);

        return $validator->passes() ? $dates : [];
    }

    private function profile(Teacher $teacher, ?string $academicYear): array
    {
        if ($teacher->deleted_flag !== 'N' || !filter_var($teacher->email, FILTER_VALIDATE_EMAIL) || !$teacher->name) {
            throw ValidationException::withMessages([
                'teacher' => 'An active teacher with a name and a valid profile email is required.',
            ]);
        }
        if (!$academicYear) {
            throw ValidationException::withMessages(['academic_year' => 'The login session needs an academic year.']);
        }

        $assignments = DB::table('subject as s')
            ->join('class as c', 'c.class_id', '=', 's.class_id')
            ->join('section as sec', 'sec.section_id', '=', 's.section_id')
            ->join('subject_master as sm', 'sm.sm_id', '=', 's.sm_id')
            ->where('s.teacher_id', $teacher->getKey())
            ->where('s.academic_yr', $academicYear)
            ->select('c.name as grade', 'sec.name as section', 'sm.name as subject')
            ->distinct()
            ->get();

        $subjects = $assignments->pluck('subject')->filter()->unique()->values()->all();
        if (!$subjects) {
            throw ValidationException::withMessages(['teacher' => 'Assign the teacher a subject in this academic year first.']);
        }

        $profile = [
            'name' => $teacher->name,
            'email' => $teacher->email,
            'grade' => $assignments->pluck('grade')->unique()->values()->all(),
            'section' => $assignments->pluck('section')->unique()->values()->all(),
            'subject' => $subjects,
            'board' => 'CBSE',
        ];
        if (trim((string) $teacher->phone) !== '') {
            $profile['phone'] = trim((string) $teacher->phone);
        }

        return $profile;
    }
}
