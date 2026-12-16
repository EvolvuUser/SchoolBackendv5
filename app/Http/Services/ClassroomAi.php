<?php

namespace App\Http\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ClassroomAi
{
    public function syncTeacher(array $teacher): array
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
                $status = in_array($auth->status(), [429, 503], true) ? $auth->status() : 502;
                throw new HttpException($status, 'Classroom AI authentication is currently unavailable.');
            }

            $response = $http->withToken($token)->post('integration/teachers', $teacher);
        } catch (ConnectionException) {
            throw new HttpException(502, 'Could not connect to Classroom AI.');
        }

        if (!$response->successful() || $response->json('success') !== true) {
            [$status, $message] = match ($response->status()) {
                400 => [422, 'Classroom AI rejected the teacher details. First-time sync requires a Classroom AI password.'],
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
}
