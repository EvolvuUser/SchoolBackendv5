<?php

namespace Tests\Feature;

use App\Models\Teacher;
use App\Models\UserMaster;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ClassroomAiIntegrationTest extends TestCase
{
    private const URL = 'https://classroom-ai.test/api/v1';

    private const SYNC = '/api/classroom-ai/teachers/7';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            'database.default' => 'classroom_ai_test',
            'database.connections.classroom_ai_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'services.classroom_ai' => [
                'base_url' => self::URL,
                'client_id' => 'fake-client',
                'client_secret' => 'fake-secret',
                'schools' => ['DEMO'],
            ],
        ]);
        Http::preventStrayRequests();
        DB::statement('CREATE TABLE school_settings (short_name TEXT, is_active TEXT)');
        DB::insert("INSERT INTO school_settings VALUES ('DEMO', 'Y')");
        DB::statement('CREATE TABLE settings (academic_yr TEXT, academic_yr_from TEXT, academic_yr_to TEXT, active TEXT)');
        DB::table('settings')->insert([
            ['academic_yr' => '2025-2026', 'academic_yr_from' => '2025-04-01', 'academic_yr_to' => '2026-03-31', 'active' => 'N'],
            ['academic_yr' => '2026-2027', 'academic_yr_from' => '2026-04-01', 'academic_yr_to' => '2027-03-31', 'active' => 'Y'],
        ]);
        DB::statement('CREATE TABLE teacher (teacher_id INTEGER PRIMARY KEY, name TEXT, email TEXT, phone TEXT, IsDelete TEXT)');
        (require database_path('migrations/2026_12_17_120000_add_classroom_ai_access_to_teacher_table.php'))->up();
        DB::statement('CREATE TABLE subject (teacher_id INTEGER, academic_yr TEXT, class_id INTEGER, section_id INTEGER, sm_id INTEGER)');
        DB::statement('CREATE TABLE class (class_id INTEGER, name TEXT)');
        DB::statement('CREATE TABLE section (section_id INTEGER, name TEXT)');
        DB::statement('CREATE TABLE subject_master (sm_id INTEGER, name TEXT)');
        DB::insert("INSERT INTO teacher (teacher_id, name, email, phone, IsDelete) VALUES (7, 'Test Teacher', 'teacher@example.test', '9876543210', 'N')");
        DB::insert("INSERT INTO class VALUES (1, '10'), (2, '11')");
        DB::insert("INSERT INTO section VALUES (1, 'A'), (2, 'B')");
        DB::insert("INSERT INTO subject_master VALUES (1, 'Maths'), (2, 'Physics')");
        DB::insert("INSERT INTO subject VALUES (7, '2026-2027', 1, 1, 1), (7, '2026-2027', 1, 1, 1), (7, '2025-2026', 2, 2, 2), (8, '2026-2027', 2, 2, 2)");

        $this->signIn('A');
        JWTAuth::shouldReceive('getPayload')->andReturn(collect([
            'short_name' => 'DEMO', 'academic_year' => '2026-2027',
        ]));
    }

    public function test_admin_syncs_a_teacher_using_the_current_school_profile_and_assignments(): void
    {
        $this->fakeVendor('enabled');
        $request = ['status' => 'Active', 'planCourses' => ['CLASS_10']];
        $this->putJson(self::SYNC, $request + ['password' => 'Dummy!123'])
            ->assertOk()
            ->assertExactJson(['data' => [
                'externalTeacherId' => 'DEMO:7', 'teacherId' => 'provider-7', 'access' => 'enabled', 'emailSent' => true,
            ]]);
        $this->putJson(self::SYNC, ['status' => 'Active'])->assertOk();

        $requests = Http::recorded()->pluck(0);
        $this->assertSame([
            'grant_type' => 'client_credentials', 'client_id' => 'fake-client', 'client_secret' => 'fake-secret',
        ], $requests[0]->data());
        $this->assertTrue($requests[1]->hasHeader('Authorization', 'Bearer fake-access-token'));
        $this->assertSame([
            'externalTeacherId' => 'DEMO:7', 'status' => 'Active',
            'name' => 'Test Teacher', 'email' => 'teacher@example.test', 'grade' => ['10'],
            'section' => ['A'], 'subject' => ['Maths'], 'board' => 'CBSE', 'phone' => '9876543210',
            'password' => 'Dummy!123', 'planCourses' => ['CLASS_10'],
            'planStartDate' => '2026-04-01', 'planEndDate' => '2027-03-31',
        ], $requests[1]->data());
        $this->assertArrayNotHasKey('password', $requests[3]->data());
        $this->assertArrayNotHasKey('planCourses', $requests[3]->data());
        $this->assertSame('DEMO:7', $requests[3]['externalTeacherId']);
    }

    public function test_admin_can_disable_access_for_a_deleted_teacher_without_sending_profile_data(): void
    {
        DB::table('teacher')->where('teacher_id', 7)->update(['IsDelete' => 'Y']);
        $this->fakeVendor('none');

        $this->putJson(self::SYNC, ['status' => 'Cancelled'])
            ->assertOk()->assertJsonPath('data.access', 'none')->assertJsonPath('data.teacherId', null);

        Http::assertSent(fn (Request $request) => $request->url() === self::URL . '/integration/teachers'
            && $request->data() === ['externalTeacherId' => 'DEMO:7', 'status' => 'Cancelled']);
    }

    public function test_staff_endpoints_show_the_last_confirmed_teacher_access(): void
    {
        (require database_path('migrations/2026_12_16_120000_add_classroom_ai_onboarding_to_teacher_table.php'))->up();
        DB::statement('ALTER TABLE teacher ADD COLUMN teacher_image_name TEXT');
        DB::statement("ALTER TABLE teacher ADD COLUMN designation TEXT DEFAULT 'Teacher'");
        DB::statement('CREATE TABLE user_master (reg_id INTEGER, role_id TEXT)');
        DB::statement('CREATE TABLE class_teachers (teacher_id INTEGER, class_id INTEGER, section_id INTEGER, academic_yr TEXT)');
        $this->app->instance('global_variables', ['parent_app_url' => '', 'codeigniter_app_url' => '']);
        JWTAuth::shouldReceive('parseToken')->andReturnSelf();
        JWTAuth::shouldReceive('authenticate')->andReturn((object) ['role_id' => 'A']);
        $teacher = Teacher::findOrFail(7);
        $teacher->classroom_ai_pending_password = 'ExampleOnly!438';
        $teacher->save();

        $this->getJson('/api/teachers/7')->assertOk()->assertJsonPath('teacher.classroom_ai_access', null)
            ->assertJsonMissingPath('teacher.classroom_ai_pending_password');
        $this->getJson('/api/staff_list')->assertOk()->assertJsonPath('0.classroom_ai_access', null)
            ->assertJsonMissingPath('0.classroom_ai_pending_password');

        $vendorTeacher = ['externalTeacherId' => 'DEMO:7', 'teacherId' => 'provider-7'];
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::sequence()
                ->push(['success' => true, 'teacher' => $vendorTeacher + ['access' => 'enabled']])
                ->push(['success' => true, 'teacher' => $vendorTeacher + ['access' => 'disabled']]),
        ]);
        $this->putJson(self::SYNC, ['status' => 'Active'])->assertOk();
        $this->getJson('/api/teachers/7')->assertOk()->assertJsonPath('teacher.classroom_ai_access', 'enabled');
        $this->getJson('/api/staff_list')->assertOk()->assertJsonPath('0.classroom_ai_access', 'enabled');

        $this->putJson(self::SYNC, ['status' => 'Cancelled'])->assertOk();
        $this->getJson('/api/staff_list')->assertOk()->assertJsonPath('0.classroom_ai_access', 'disabled');
    }

    public function test_teacher_role_and_schools_without_the_integration_cannot_sync(): void
    {
        $this->signIn('T');
        $this->putJson(self::SYNC, ['status' => 'Active'])->assertForbidden();

        $this->signIn('A');
        config(['services.classroom_ai.schools' => []]);
        $this->putJson(self::SYNC, ['status' => 'Active'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_session_exposes_manual_sync_permission_for_enabled_school_admins(): void
    {
        JWTAuth::swap(\Mockery::mock(\Tymon\JWTAuth\JWTAuth::class));
        $claims = collect(['short_name' => 'DEMO']);
        JWTAuth::shouldReceive('parseToken')->andReturnSelf();
        JWTAuth::shouldReceive('authenticate')->andReturnUsing(fn () => auth('api')->user());
        JWTAuth::shouldReceive('getPayload')->andReturn($claims);

        $this->getJson('/api/sessionData')->assertOk()->assertJsonPath('can_sync_classroom_ai_teachers', true);

        $this->signIn('T');
        $this->getJson('/api/sessionData')->assertOk()->assertJsonPath('can_sync_classroom_ai_teachers', false);

        $this->signIn('A');
        $claims->put('short_name', 'HSCS');
        $this->getJson('/api/sessionData')->assertOk()->assertJsonPath('can_sync_classroom_ai_teachers', false);

        $claims->put('short_name', 'DEMO')->put('impersonation', true);
        $this->getJson('/api/sessionData')->assertOk()->assertJsonPath('can_sync_classroom_ai_teachers', false);
    }

    public function test_sync_stops_when_the_connected_database_belongs_to_a_different_school(): void
    {
        DB::table('school_settings')->update(['short_name' => 'JPS']);

        $this->putJson(self::SYNC, ['status' => 'Active'])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_vendor_errors_do_not_echo_credentials_or_vendor_error_details(): void
    {
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::response(['message' => 'Vendor debug data'], 409),
        ]);

        $this->putJson(self::SYNC, ['status' => 'Active', 'planCourses' => ['CLASS_10']])
            ->assertConflict()
            ->assertExactJson(['message' => 'The teacher email already belongs to another Classroom AI account.']);
    }

    public function test_invalid_vendor_credentials_are_reported_without_sending_teacher_data(): void
    {
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['code' => 'INVALID_AUTHENTICATION'], 401),
        ]);

        $this->putJson(self::SYNC, ['status' => 'Active'])
            ->assertStatus(502)
            ->assertExactJson([
                'message' => 'Classroom AI rejected the backend client credentials. Verify the client ID and secret for the configured Classroom AI environment.',
            ]);

        Http::assertSentCount(1);
    }

    public function test_teacher_validation_errors_distinguish_a_missing_password_from_invalid_profile_data(): void
    {
        DB::table('teacher')->where('teacher_id', 7)->update(['classroom_ai_access' => 'disabled']);
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::sequence()
                ->push(['code' => 'MISSING_REQUIRED_FIELDS', 'message' => 'Password is required on first create.'], 400)
                ->push(['code' => 'INVALID_PAYLOAD', 'message' => 'Invalid phone: 9876543210'], 400),
        ]);

        $this->putJson(self::SYNC, ['status' => 'Active'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Classroom AI requires a setup password for this teacher. Include password in the sync request.']);

        $this->putJson(self::SYNC, ['status' => 'Active', 'password' => 'ExampleOnly!438'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Classroom AI rejected the teacher profile phone. Check the teacher record and retry.']);
    }

    public function test_manual_first_sync_generates_a_password_only_when_classroom_ai_requires_it(): void
    {
        $teacher = ['externalTeacherId' => 'DEMO:7', 'teacherId' => 'provider-7', 'access' => 'enabled'];
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::sequence()
                ->push(['code' => 'MISSING_REQUIRED_FIELDS', 'message' => 'Password is required on first create.'], 400)
                ->push(['success' => true, 'teacher' => $teacher, 'emailSent' => true])
                ->push(['success' => true, 'teacher' => $teacher]),
        ]);

        $this->putJson(self::SYNC, ['status' => 'Active'])
            ->assertOk()->assertJsonPath('data.emailSent', true)->assertJsonMissingPath('data.password');
        $this->putJson(self::SYNC, ['status' => 'Active'])->assertOk();

        $requests = Http::recorded(fn (Request $request) => $request->url() === self::URL . '/integration/teachers')->pluck(0);
        $this->assertCount(3, $requests);
        $this->assertArrayNotHasKey('password', $requests[0]->data());
        $this->assertMatchesRegularExpression('/^Aa1![a-f0-9]{32}$/', $requests[1]['password']);
        $this->assertArrayNotHasKey('password', $requests[2]->data());
    }

    public function test_plan_date_rejections_identify_omitted_dates(): void
    {
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::response([
                'code' => 'INVALID_PAYLOAD', 'message' => 'Invalid planEndDate.',
            ], 400),
        ]);

        $this->putJson(self::SYNC, ['status' => 'Active', 'planStartDate' => '2026-12-17'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Classroom AI rejected the plan dates. Include planEndDate in YYYY-MM-DD format and retry.']);

        $this->putJson(self::SYNC, ['status' => 'Active', 'planStartDate' => '2026-12-17', 'planEndDate' => '2027-03-31'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Classroom AI rejected planEndDate. Verify this date against the Classroom AI plan for this teacher.']);
    }

    public function test_sync_retries_missing_plan_dates_using_the_selected_school_year(): void
    {
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::sequence()
                ->push(['code' => 'INVALID_PAYLOAD', 'message' => 'planStartDate and planEndDate are required.'], 400)
                ->push(['success' => true, 'teacher' => [
                    'externalTeacherId' => 'DEMO:7', 'teacherId' => 'provider-7', 'access' => 'enabled',
                ]]),
        ]);

        $this->putJson(self::SYNC, ['status' => 'Active', 'password' => 'ExampleOnly!438'])
            ->assertOk()->assertJsonPath('data.access', 'enabled');

        $requests = Http::recorded()->pluck(0);
        $this->assertCount(3, $requests);
        $this->assertArrayNotHasKey('planStartDate', $requests[1]->data());
        $this->assertSame($requests[1]->data() + [
            'planStartDate' => '2026-04-01', 'planEndDate' => '2027-03-31',
        ], $requests[2]->data());
        $this->assertTrue($requests[2]->hasHeader('Authorization', 'Bearer fake-access-token'));
    }

    public function test_first_sync_sends_configured_courses_and_dates_for_the_teachers_school_and_grade(): void
    {
        config(['services.classroom_ai.courses_by_grade' => [
            'DEMO' => ['10' => ['DEMO_GRADE_10'], '11' => ['DEMO_GRADE_11']],
            'SACS' => ['10' => ['SACS_GRADE_10']],
        ]]);
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::sequence()
                ->push(['success' => true, 'teacher' => [
                    'externalTeacherId' => 'DEMO:7', 'teacherId' => 'provider-7', 'access' => 'enabled',
                ]])
                ->push(['code' => 'INVALID_PAYLOAD', 'message' => 'Invalid planCourses.'], 400),
        ]);

        $dates = ['planStartDate' => '2026-04-01', 'planEndDate' => '2027-03-31'];
        $this->putJson(self::SYNC, ['status' => 'Active'])
            ->assertOk()->assertJsonPath('data.access', 'enabled');
        $this->putJson(self::SYNC, ['status' => 'Active', 'planCourses' => ['EXPLICIT_CODE']] + $dates)
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Classroom AI rejected the selected course codes. Use course codes issued by Classroom AI.']);

        $requests = Http::recorded(fn (Request $request) => $request->url() === self::URL . '/integration/teachers')->pluck(0);
        $this->assertCount(2, $requests);
        $this->assertSame(['DEMO_GRADE_10'], $requests[0]['planCourses']);
        $this->assertSame($dates, array_intersect_key($requests[0]->data(), $dates));
        $this->assertSame(['EXPLICIT_CODE'], $requests[1]['planCourses']);
    }

    public function test_missing_course_mapping_identifies_the_school_and_assigned_classes(): void
    {
        config(['services.classroom_ai.courses_by_grade' => ['DEMO' => ['11' => ['DEMO_GRADE_11']]]]);
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::response([
                'code' => 'MISSING_REQUIRED_FIELDS', 'message' => 'planCourses is required.',
            ], 400),
        ]);

        $this->putJson(self::SYNC, ['status' => 'Active'])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'Classroom AI requires course codes for the assigned classes in DEMO (10).'
                    . ' Send planCourses or configure approved course codes for these classes.',
            ]);

        Http::assertSentCount(2);
    }

    public function test_school_course_fallback_applies_to_every_unmapped_class_and_its_subjects(): void
    {
        config(['services.classroom_ai.courses_by_grade' => [
            'DEMO' => ['*' => ['CLASS_10'], '10' => ['SPECIFIC_CODE']],
            'SACS' => ['*' => ['OTHER_SCHOOL_CODE']],
        ]]);
        DB::table('class')->insert(['class_id' => 3, 'name' => '5']);
        DB::table('subject')->insert([
            ['teacher_id' => 7, 'academic_yr' => '2026-2027', 'class_id' => 2, 'section_id' => 2, 'sm_id' => 2],
            ['teacher_id' => 7, 'academic_yr' => '2026-2027', 'class_id' => 3, 'section_id' => 2, 'sm_id' => 1],
        ]);
        $this->fakeVendor('enabled');

        $this->putJson(self::SYNC, ['status' => 'Active', 'password' => 'ExampleOnly!438'])->assertOk();

        $requests = Http::recorded(fn (Request $request) => $request->url() === self::URL . '/integration/teachers');
        $this->assertCount(1, $requests);
        $payload = $requests->first()[0]->data();
        $this->assertEqualsCanonicalizing(['10', '11', '5'], $payload['grade']);
        $this->assertEqualsCanonicalizing(['Maths', 'Physics'], $payload['subject']);
        $this->assertEqualsCanonicalizing(['SPECIFIC_CODE', 'CLASS_10'], $payload['planCourses']);
    }

    public function test_new_teacher_syncs_after_subject_assignment_and_retries_with_the_same_password(): void
    {
        (require database_path('migrations/2026_12_16_120000_add_classroom_ai_onboarding_to_teacher_table.php'))->up();
        foreach (['employee_id', 'birthday', 'date_of_joining', 'sex', 'address', 'teacher_image_name', 'created_by'] as $column) {
            DB::statement('ALTER TABLE teacher ADD COLUMN ' . $column . ' TEXT');
        }
        foreach (['subject_id', 'created_at', 'updated_at'] as $column) {
            DB::statement('ALTER TABLE subject ADD COLUMN ' . $column . ' TEXT');
        }
        DB::table('subject')->where('teacher_id', 8)->delete();
        DB::insert("INSERT INTO subject (subject_id, academic_yr, class_id, section_id, sm_id) VALUES ('30', '2026-2027', 2, 2, 2)");
        foreach (['staffuser_suffix', 'default_pwd', 'institute_name', 'website_url'] as $column) {
            DB::statement('ALTER TABLE school_settings ADD COLUMN ' . $column . ' TEXT');
        }
        DB::table('school_settings')->update([
            'staffuser_suffix' => 'demo', 'default_pwd' => 'EvolvU-only!42',
            'institute_name' => 'Demo School', 'website_url' => 'https://school.example.test',
        ]);
        DB::statement('CREATE TABLE user_master (user_id TEXT PRIMARY KEY, name TEXT, password TEXT, reg_id INTEGER, role_id TEXT, IsDelete TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE emails_smtp_details (email_smtp_id INTEGER, active TEXT, priority INTEGER, last_sent_date TEXT, emails_sent_today INTEGER, daily_limit INTEGER, mail_host TEXT, mail_port INTEGER, mail_encryption TEXT, mail_username TEXT, mail_password TEXT)');
        DB::insert("INSERT INTO emails_smtp_details VALUES (1, 'Y', 1, NULL, 0, 10, 'smtp.example.test', 587, NULL, NULL, NULL)");
        Mail::shouldReceive('mailer')->with('smtp')->andReturnSelf();
        Mail::shouldReceive('send')->once();
        JWTAuth::shouldReceive('parseToken')->andReturnSelf();
        JWTAuth::shouldReceive('authenticate')->andReturn((object) ['role_id' => 'A', 'reg_id' => 1]);
        JWTAuth::shouldReceive('setToken')->with('school-token')->andReturnSelf();
        config(['externalapis.EVOLVU_URL' => 'https://evolvu.example.test']);

        Http::fake([
            'https://evolvu.example.test/create_staff_userid' => Http::response(['success' => true]),
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::sequence()
                ->push(['success' => false], 503)
                ->push(['success' => true, 'teacher' => [
                    'externalTeacherId' => 'DEMO:8', 'teacherId' => 'provider-8', 'access' => 'enabled',
                ], 'emailSent' => true]),
        ]);

        $this->postJson('/api/store_staff', [
            'employee_id' => 'NEW8', 'name' => 'New Teacher', 'birthday' => '1990-01-01',
            'date_of_joining' => '2026-12-16', 'sex' => 'F', 'address' => 'Test address',
            'phone' => '9876543208', 'email' => 'newteacher@example.test', 'role' => 'T', 'teacher_image_name' => 'null',
        ])->assertCreated()->assertJsonMissingPath('teacher.classroom_ai_pending_password');
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), self::URL));

        $password = Teacher::findOrFail(8)->classroom_ai_pending_password;
        $this->assertMatchesRegularExpression('/^Aa1![a-f0-9]{32}$/', $password);
        $this->assertNotSame($password, DB::table('teacher')->where('teacher_id', 8)->value('classroom_ai_pending_password'));

        $this->withToken('school-token');
        $this->putJson('/api/update_subject_Alloted/30', ['teacher_id' => 8])->assertOk();
        $this->assertSame($password, Teacher::findOrFail(8)->classroom_ai_pending_password);
        $this->assertNull(Teacher::findOrFail(8)->classroom_ai_access);
        $this->putJson('/api/update_subject_Alloted/30', ['teacher_id' => 8])->assertOk();
        $this->assertNull(Teacher::findOrFail(8)->classroom_ai_pending_password);
        $this->assertSame('enabled', Teacher::findOrFail(8)->classroom_ai_access);
        $this->putJson('/api/update_subject_Alloted/30', ['teacher_id' => 8])->assertOk();

        $requests = Http::recorded(fn (Request $request) => $request->url() === self::URL . '/integration/teachers')->pluck(0);
        $this->assertCount(2, $requests);
        $this->assertSame(['Physics'], $requests[0]['subject']);
        $this->assertSame($password, $requests[0]['password']);
        $this->assertSame($requests[0]->data(), $requests[1]->data());
    }

    private function signIn(string $role): void
    {
        $this->actingAs(new UserMaster(['user_id' => 'integration-test', 'role_id' => $role]), 'api');
    }

    private function fakeVendor(string $access): void
    {
        $teacher = $access === 'none' ? [] : ['externalTeacherId' => 'DEMO:7', 'teacherId' => 'provider-7'];
        Http::fake([
            self::URL . '/integration/oauth/token' => Http::response(['access_token' => 'fake-access-token']),
            self::URL . '/integration/teachers' => Http::response([
                'success' => true, 'teacher' => $teacher + ['access' => $access], 'emailSent' => $access === 'enabled',
            ]),
        ]);
    }
}
