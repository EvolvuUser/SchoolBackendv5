<?php

namespace App\Http\Services;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ClassroomAi
{
    public function syncTeacher(array $teacher, ?Closure $planFallback = null, ?Closure $setupPassword = null): array
    {
        $config = config('services.classroom_ai');
        $url = rtrim((string) $config['base_url'], '/');
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !parse_url($url, PHP_URL_HOST)
            || !$config['client_id'] || !$config['client_secret']) {
            throw new HttpException(503, 'Classroom AI credentials or API URL are not configured.');
        }

        $http = Http::baseUrl($url)->asJson()->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(15);

        try {
            $auth = $http->post('integration/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
            ]);

            $token = $auth->json('access_token');
            if (!$auth->successful() || !is_string($token) || trim($token) === '') {
                if ($auth->status() === 401) {
                    throw new HttpException(502, 'Classroom AI rejected the backend client credentials. Verify the client ID and secret for the configured Classroom AI environment.');
                }
                $status = in_array($auth->status(), [429, 503], true) ? $auth->status() : 502;
                throw new HttpException($status, 'Classroom AI authentication is currently unavailable.');
            }

            $http->withToken($token);
            $response = $http->post('integration/teachers', $teacher);
            for ($retry = 0; $retry < 2 && $response->status() === 400; $retry++) {
                $field = $this->teacherValidationField($response);
                if ($setupPassword !== null && !isset($teacher['password']) && $field === 'password'
                    && $response->json('code') === 'MISSING_REQUIRED_FIELDS') {
                    $defaults = ['password' => $setupPassword()];
                } else {
                    $defaults = $planFallback !== null ? $planFallback($field, $teacher) : [];
                }
                if (!array_diff_key($defaults, $teacher)) {
                    break;
                }
                $teacher += $defaults;
                $response = $http->post('integration/teachers', $teacher);
            }
        } catch (ConnectionException) {
            throw new HttpException(502, 'Could not connect to Classroom AI.');
        }

        if (!$response->successful() || $response->json('success') !== true) {
            [$status, $message] = match ($response->status()) {
                400 => [422, $this->teacherValidationMessage($response, $teacher)],
                409 => [409, 'The teacher email already belongs to another Classroom AI account.'],
                429 => [429, 'Classroom AI rate limit reached. Try again later.'],
                503 => [503, 'Classroom AI is temporarily unavailable.'],
                default => [502, 'Classroom AI did not confirm the teacher sync.'],
            };
            throw new HttpException($status, $message);
        }

        $access = $response->json('teacher.access');
        $teacherId = $response->json('teacher.teacherId');
        $externalId = $response->json('teacher.externalTeacherId');
        if (!in_array($access, ['enabled', 'disabled', 'none'], true)
            || ($externalId !== $teacher['externalTeacherId'] && !($access === 'none' && $externalId === null))
            || ($access !== 'none' && (!is_string($teacherId) || $teacherId === ''))) {
            throw new HttpException(502, 'Classroom AI returned an unexpected teacher sync response.');
        }

        return [
            'externalTeacherId' => $teacher['externalTeacherId'],
            'teacherId' => $access === 'none' ? null : $teacherId,
            'access' => $access,
            'emailSent' => $response->json('emailSent') === true,
        ];
    }

    private function teacherValidationField(Response $response): ?string
    {
        $vendorMessage = $response->json('message');
        return is_string($vendorMessage) && preg_match(
            '/\b(password|name|email|phone|grade|section|subject|board|planCourses|planStartDate|planEndDate)\b/i',
            $vendorMessage,
            $matches,
        ) ? strtolower($matches[1]) : null;
    }

    private function teacherValidationMessage(Response $response, array $teacher): string
    {
        $field = $this->teacherValidationField($response);
        return match ($field) {
            'password' => isset($teacher['password'])
                ? 'Classroom AI rejected the setup password. Use at least 8 characters with uppercase, lowercase, a number, and a supported special character such as !.'
                : 'Classroom AI requires a setup password for this teacher. Include password in the sync request.',
            'name', 'email', 'phone' => 'Classroom AI rejected the teacher profile ' . $field . '. Check the teacher record and retry.',
            'grade', 'section', 'subject' => 'Classroom AI rejected the teacher ' . $field . '. Check the subject allotment and retry.',
            'board' => 'Classroom AI rejected the teacher curriculum board.',
            'plancourses' => isset($teacher['planCourses'])
                ? 'Classroom AI rejected the selected course codes. Use course codes issued by Classroom AI.'
                : $this->missingPlanCoursesMessage($teacher),
            'planstartdate' => $this->planDateValidationMessage($teacher, 'planStartDate'),
            'planenddate' => $this->planDateValidationMessage($teacher, 'planEndDate'),
            default => $response->json('code') === 'MISSING_REQUIRED_FIELDS'
                ? 'Classroom AI requires additional teacher details. Check the teacher profile, subject allotment, and first-time setup password.'
                : 'Classroom AI rejected the teacher details. Check the teacher profile, subject allotment, and any selected plan.',
        };
    }

    private function missingPlanCoursesMessage(array $teacher): string
    {
        $school = explode(':', $teacher['externalTeacherId'], 2)[0];
        $classes = implode(', ', $teacher['grade'] ?? []);

        return "Classroom AI requires course codes for the assigned classes in {$school} ({$classes})."
            . ' Send planCourses or configure approved course codes for these classes.';
    }

    private function planDateValidationMessage(array $teacher, string $field): string
    {
        $missing = array_diff(['planStartDate', 'planEndDate'], array_keys($teacher));

        if ($missing) {
            return 'Classroom AI rejected the plan dates. Include ' . implode(' and ', $missing) . ' in YYYY-MM-DD format and retry.';
        }

        return 'Classroom AI rejected ' . $field . '. Verify this date against the Classroom AI plan for this teacher.';
    }
}
