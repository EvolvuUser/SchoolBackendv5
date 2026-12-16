<?php

namespace App\Http\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class StudentAchievementQuery
{
    public function count(?string $academicYear, ?int $teacherId = null): int
    {
        if (!$academicYear || $teacherId === 0) {
            return 0;
        }

        // The achievement module is installed separately in each school's database.
        $db = DB::connection();
        if (!$db->getSchemaBuilder()->hasTable('student_achievements')) {
            return 0;
        }

        $achievements = $db->table('student_achievements as a')
            ->where('a.academic_year', $academicYear);

        if ($teacherId === null) {
            return $achievements->count();
        }

        $students = $this->studentsForYear($academicYear, $teacherId)
            ->selectRaw('1')
            ->whereColumn('s.student_id', 'a.student_id');

        return $achievements->whereExists($students)->count();
    }

    public function studentsForYear(string $academicYear, ?int $teacherId = null): Builder
    {
        $students = DB::table('student as s')->where('s.academic_yr', $academicYear);
        if ($teacherId === null) {
            return $students;
        }

        if ($teacherId === 0) {
            return $students->whereRaw('1 = 0');
        }

        $classTeacherAssignments = DB::table('class_teachers as ct')
            ->selectRaw('1')
            ->whereColumn('ct.class_id', 's.class_id')
            ->whereColumn('ct.section_id', 's.section_id')
            ->where('ct.academic_yr', $academicYear)
            ->where('ct.teacher_id', $teacherId);

        $subjectAssignments = DB::table('subject as sub')
            ->selectRaw('1')
            ->whereColumn('sub.class_id', 's.class_id')
            ->whereColumn('sub.section_id', 's.section_id')
            ->where('sub.academic_yr', $academicYear)
            ->where('sub.teacher_id', $teacherId);

        return $students->where(function ($assignments) use ($classTeacherAssignments, $subjectAssignments) {
            $assignments->whereExists($classTeacherAssignments)->orWhereExists($subjectAssignments);
        });
    }
}
