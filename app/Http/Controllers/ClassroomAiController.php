<?php

namespace App\Http\Controllers;

use App\Http\Services\ClassroomAiTeacherSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tymon\JWTAuth\Facades\JWTAuth;

class ClassroomAiController extends Controller
{
    public function syncTeacher(Request $request, ClassroomAiTeacherSync $teacherSync, string $teacherId): JsonResponse
    {
        if (!in_array($request->user('api')?->role_id, ['A', 'M', 'U'], true)) {
            return response()->json(['message' => 'School administration access required.'], 403);
        }

        $session = JWTAuth::getPayload();
        $school = $session->get('short_name');
        if (!$teacherSync->enabledForSchool($school)) {
            return response()->json(['message' => 'Classroom AI is not enabled for this school.'], 403);
        }

        if (!$teacherSync->matchesConnectedSchool($school)) {
            return response()->json(['message' => 'The active school database does not match this login session.'], 503);
        }

        $status = $request->validate([
            'status' => ['required', Rule::in([...ClassroomAiTeacherSync::ENABLED_STATUSES, ...ClassroomAiTeacherSync::DISABLED_STATUSES])],
        ])['status'];
        $details = in_array($status, ClassroomAiTeacherSync::ENABLED_STATUSES, true) ? $this->accessDetails($request) : [];

        try {
            return response()->json(['data' => $teacherSync->syncTeacher($school, $teacherId, $status, $session->get('academic_year'), $details)]);
        } catch (HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        }
    }

    private function accessDetails(Request $request): array
    {
        return $request->validate([
            'password' => ['sometimes', 'required', 'string', 'regex:/\A(?:\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}|(?=.*[A-Z])(?=.*[a-z])(?=.*[0-9])(?=.*[!@#$%^&*]).{8,})\z/'],
            'planCourses' => ['sometimes', 'required', 'array', 'list', 'min:1'],
            'planCourses.*' => ['required', 'string', 'distinct'],
            'planStartDate' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'planEndDate' => [
                'sometimes', 'required', 'date_format:Y-m-d',
                Rule::when($request->filled('planStartDate'), ['after_or_equal:planStartDate']),
            ],
        ]);
    }
}
