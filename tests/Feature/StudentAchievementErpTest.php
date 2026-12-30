<?php

namespace Tests\Feature;

use App\Http\Services\StudentAchievementQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class StudentAchievementErpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        config(['database.default' => 'achievement_test', 'database.connections.achievement_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::statement('CREATE TABLE student (student_id INTEGER, class_id INTEGER, section_id INTEGER, academic_yr TEXT, first_name TEXT, mid_name TEXT, last_name TEXT, roll_no INTEGER)');
        DB::statement('CREATE TABLE class (class_id INTEGER, name TEXT)');
        DB::statement('CREATE TABLE section (section_id INTEGER, name TEXT)');
        DB::statement('CREATE TABLE student_achievements (id INTEGER, student_id INTEGER, academic_year TEXT, title TEXT, achievement_date TEXT, is_verified INTEGER, is_external INTEGER)');
        DB::statement('CREATE TABLE achievement_files (id INTEGER, achievement_id INTEGER, file_url TEXT, file_type TEXT)');

        DB::table('class')->insert(['class_id' => 1, 'name' => 'Class 1']);
        DB::table('section')->insert(['section_id' => 2, 'name' => 'A']);
        foreach ([[10, 1, 2, '2026-2027'], [11, 1, 2, '2026-2027'], [12, 1, 3, '2026-2027'], [13, 2, 2, '2026-2027'], [14, 1, 2, '2025-2026']] as [$id, $class, $section, $year]) {
            DB::table('student')->insert([
                'student_id' => $id, 'class_id' => $class, 'section_id' => $section,
                'academic_yr' => $year, 'first_name' => 'Student', 'mid_name' => null,
                'last_name' => (string) $id, 'roll_no' => $id,
            ]);
        }
        foreach ([[1, 10, '2026-2027', '2026-09-01'], [2, 10, '2026-2027', '2026-10-01'], [3, 11, '2026-2027', '2026-10-02'], [4, 12, '2026-2027', '2026-10-01'], [5, 13, '2026-2027', '2026-10-01'], [6, 14, '2025-2026', '2025-10-01'], [7, 10, '2025-2026', '2025-10-01']] as [$id, $student, $year, $date]) {
            DB::table('student_achievements')->insert([
                'id' => $id, 'student_id' => $student, 'academic_year' => $year,
                'title' => 'Achievement ' . $id, 'achievement_date' => $date,
                'is_verified' => 0, 'is_external' => 1,
            ]);
        }
        DB::table('achievement_files')->insert([
            'id' => 1, 'achievement_id' => 2, 'file_url' => 'school/achievements/certificate.pdf', 'file_type' => 'pdf',
        ]);
        $this->token();
    }

    private function token(string $role = 'A', ?string $year = '2026-2027', int $regId = 1): void
    {
        JWTAuth::swap(\Mockery::mock(\Tymon\JWTAuth\JWTAuth::class));
        JWTAuth::shouldReceive('parseToken')->andReturnSelf();
        JWTAuth::shouldReceive('authenticate')->andReturn((object) ['role_id' => $role, 'reg_id' => $regId]);
        JWTAuth::shouldReceive('getPayload')->andReturn(collect(['role_id' => $role, 'academic_year' => $year]));
    }

    public function test_class_and_section_filters_are_independently_optional(): void
    {
        $response = $this->getJson('/api/student/achievements/erp')
            ->assertOk()->assertJsonPath('meta.total', 5)
            ->assertJsonPath('filters.class_id', null)
            ->assertJsonPath('filters.section_id', null);
        $this->assertSame([3, 5, 4, 2, 1], array_column($response->json('data'), 'id'));
        $this->getJson('/api/student/achievements/erp?class_id=2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.student_id', 13);
        $this->getJson('/api/student/achievements/erp?section_id=3')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.student_id', 12);
    }

    public function test_erp_listing_is_limited_to_the_teachers_assignments_for_the_selected_year(): void
    {
        $this->seedTeacherAchievementAssignments();
        $this->token('T', '2026-2027', 7);

        $response = $this->getJson('/api/student/achievements/erp?teacher_id=99')
            ->assertOk()->assertJsonPath('meta.total', 5);
        $this->assertSame([3, 5, 4, 2, 1], array_column($response->json('data'), 'id'));
        $this->getJson('/api/student/achievements/erp?student_id=15')
            ->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/student/achievements/erp?academic_year=2025-2026')
            ->assertOk()->assertJsonPath('data', []);

        $this->token('T', '2026-2027', 8);
        $this->getJson('/api/student/achievements/erp')
            ->assertOk()->assertJsonPath('data', []);
    }

    public function test_supplied_filters_are_validated(): void
    {
        $this->getJson('/api/student/achievements/erp?class_id=0&section_id=abc')
            ->assertStatus(422)->assertJsonValidationErrors(['class_id', 'section_id']);
        $this->getJson('/api/student/achievements/erp?class_id=1&section_id=2&student_id=abc')
            ->assertStatus(422)->assertJsonValidationErrors(['student_id']);
    }

    public function test_listing_is_scoped_sorted_and_enriched_with_attachments(): void
    {
        $response = $this->getJson('/api/student/achievements/erp?class_id=1&section_id=2')
            ->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonPath('filters.academic_year', '2026-2027')
            ->assertJsonPath('data.0.student_name', 'Student 11')
            ->assertJsonPath('data.0.class_name', 'Class 1')
            ->assertJsonPath('data.0.section_name', 'A')
            ->assertJsonPath('data.0.is_external', true)
            ->assertJsonPath('data.0.is_verified', false)
            ->assertJsonPath('data.0.files', [])
            ->assertJsonPath('data.1.files_count', 1)
            ->assertJsonPath('data.1.files.0.file_url', asset('storage/school/achievements/certificate.pdf'));
        $this->assertSame([3, 2, 1], array_column($response->json('data'), 'id'));
    }

    public function test_optional_student_filter_returns_all_matches_and_empty_results(): void
    {
        $this->getJson('/api/student/achievements/erp?class_id=1&section_id=2&student_id=10&per_page=1&page=2')
            ->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonMissingPath('meta.current_page')->assertJsonMissingPath('meta.per_page')
            ->assertJsonMissingPath('meta.last_page')
            ->assertJsonPath('data.0.id', 2)->assertJsonPath('data.1.id', 1)->assertJsonCount(2, 'data');
        $this->getJson('/api/student/achievements/erp?class_id=1&section_id=2&student_id=12')
            ->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('data', []);
    }

    public function test_academic_year_can_be_selected_explicitly(): void
    {
        $this->getJson('/api/student/achievements/erp?class_id=1&section_id=2&academic_year=2025-2026')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', 6);
    }

    public function test_parent_and_student_tokens_cannot_access_erp_listing(): void
    {
        foreach (['P', 'S'] as $role) {
            $this->token($role);
            $this->getJson('/api/student/achievements/erp?class_id=1&section_id=2')->assertForbidden();
        }
    }

    public function test_missing_academic_year_does_not_return_all_years(): void
    {
        $this->token('A', null);
        $this->getJson('/api/student/achievements/erp?class_id=1&section_id=2')
            ->assertStatus(422)->assertJsonValidationErrors(['academic_year']);
    }

    public function test_students_with_achievements_are_listed_once_for_the_token_year(): void
    {
        DB::table('student')->insert([
            'student_id' => 15, 'class_id' => 1, 'section_id' => 2, 'academic_yr' => '2026-2027',
        ]);
        DB::table('student_achievements')->insert([
            ['id' => 8, 'student_id' => 15, 'academic_year' => '2025-2026'],
            ['id' => 9, 'student_id' => 14, 'academic_year' => '2026-2027'],
        ]);

        $response = $this->getJson('/api/student/achievements/students?academic_year=2025-2026')
            ->assertOk();

        $this->assertSame([10, 11, 12, 13], array_column($response->json('data'), 'student_id'));
        $this->assertSame([
            'student_id' => 10,
            'first_name' => 'Student',
            'mid_name' => null,
            'last_name' => '10',
            'class_id' => 1,
            'section_id' => 2,
            'classname' => 'Class 1',
            'sectionname' => 'A',
        ], $response->json('data.0'));
    }

    public function test_students_with_achievements_require_an_erp_token_with_an_academic_year(): void
    {
        foreach (['P', 'S'] as $role) {
            $this->token($role);
            $this->getJson('/api/student/achievements/students')->assertForbidden();
        }

        $this->token('A', null);
        $this->getJson('/api/student/achievements/students')
            ->assertStatus(422)->assertJsonValidationErrors(['academic_year']);
    }

    public function test_students_with_achievements_are_scoped_to_the_logged_in_teacher(): void
    {
        $this->seedTeacherAchievementAssignments();
        $this->token('T', '2026-2027', 7);

        $response = $this->getJson('/api/student/achievements/students?teacher_id=99')
            ->assertOk();
        $this->assertSame([10, 11, 12, 13], array_column($response->json('data'), 'student_id'));

        $this->token('T', '2026-2027', 8);
        $this->getJson('/api/student/achievements/students')->assertOk()->assertJsonPath('data', []);

        $this->token();
        $response = $this->getJson('/api/student/achievements/students')->assertOk();
        $this->assertSame([10, 11, 12, 13, 15], array_column($response->json('data'), 'student_id'));
    }

    public function test_dashboard_counts_achievements_for_the_logged_in_teachers_assignments(): void
    {
        DB::statement('ALTER TABLE student ADD COLUMN isDelete TEXT DEFAULT \'N\'');
        DB::statement('ALTER TABLE student ADD COLUMN dob TEXT');
        DB::statement('CREATE TABLE attendance (only_date TEXT, attendance_status INTEGER, class_id INTEGER, section_id INTEGER)');
        DB::statement('CREATE TABLE teacher (IsDelete TEXT, birthday TEXT)');
        DB::statement('CREATE TABLE view_student_fees_category (student_id INTEGER, academic_yr TEXT, class_id INTEGER, installment TEXT, installment_fees INTEGER)');
        DB::statement('CREATE TABLE view_student_fees_payment (student_id INTEGER, installment TEXT, fees_paid INTEGER)');
        DB::statement('CREATE TABLE fee_concession_details (student_id INTEGER, installment TEXT, amount INTEGER)');
        DB::statement('CREATE TABLE homework (homework_id INTEGER, academic_yr TEXT, publish TEXT, class_id INTEGER, section_id INTEGER, end_date TEXT)');
        DB::statement('CREATE TABLE homework_comments (homework_id INTEGER, homework_status TEXT)');
        DB::statement('CREATE TABLE class_teacher_substitute (start_date TEXT, end_date TEXT, academic_yr TEXT, teacher_id INTEGER)');
        $this->seedTeacherAchievementAssignments();

        $this->token('T', '2026-2027', 7);
        $this->getJson('/api/teachers/99/dashboard/summary')
            ->assertOk()->assertJsonPath('data.achievement_count', 5);
        $this->token('T', '2026-2027', 8);
        $this->getJson('/api/teachers/8/dashboard/summary')
            ->assertOk()->assertJsonPath('data.achievement_count', 0);

        $this->assertSame(7, app(StudentAchievementQuery::class)->count('2026-2027'));
    }

    public function test_dashboard_count_is_zero_for_schools_without_the_achievement_module(): void
    {
        Schema::drop('student_achievements');

        $achievementQuery = app(StudentAchievementQuery::class);
        $this->assertSame(0, $achievementQuery->count('2026-2027'));
        $this->assertSame(0, $achievementQuery->count('2026-2027', 7));
    }

    private function seedTeacherAchievementAssignments(): void
    {
        DB::statement('CREATE TABLE class_teachers (teacher_id INTEGER, academic_yr TEXT, class_id INTEGER, section_id INTEGER)');
        DB::statement('CREATE TABLE subject (teacher_id INTEGER, academic_yr TEXT, class_id INTEGER, section_id INTEGER)');
        DB::insert("INSERT INTO class_teachers VALUES (7, '2026-2027', 1, 2), (7, '2026-2027', 2, 2), (7, '2025-2026', 2, 3)");
        DB::insert("INSERT INTO subject VALUES (7, '2026-2027', 1, 3), (7, '2026-2027', 2, 2), (7, '2026-2027', 2, 2), (7, '2025-2026', 2, 3), (99, '2026-2027', 2, 3)");
        DB::insert("INSERT INTO student (student_id, class_id, section_id, academic_yr) VALUES (15, 2, 3, '2026-2027')");
        DB::insert("INSERT INTO student_achievements (id, student_id, academic_year) VALUES (8, 15, '2026-2027'), (9, 14, '2026-2027')");
    }
}
