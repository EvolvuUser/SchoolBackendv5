<?php

namespace App\Http\Controllers;

use App\Models\RemarkCommentDetail;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use Tymon\JWTAuth\Facades\JWTAuth;

class StudentRemarkCommentController extends Controller
{
    public function store(Request $request, int $remark_id)
    {
        $user = JWTAuth::parseToken()->authenticate();
        abort_if(JWTAuth::getPayload()->get('impersonation') === true, 403);

        $validated = $request->validate([
            'comments' => ['required', 'array', 'min:1'],
            'comments.*' => ['required', 'array:comment,attachments'],
            'comments.*.comment' => ['required', 'string', 'max:5000'],
            'comments.*.attachments' => ['sometimes', 'array'],
            'comments.*.attachments.*' => ['required', 'file', 'max:10240'],
        ]);

        $remark = $this->accessibleRemark($remark_id, $user);
        $authorId = $user->getRawOriginal('user_id');
        $disk = Storage::disk('local');
        $storedPaths = [];

        try {
            $comments = DB::transaction(function () use ($remark, $remark_id, $validated, $authorId, $disk, &$storedPaths) {
                abort_unless($remark->lockForUpdate()->first(), 404);

                $comments = [];
                foreach ($validated['comments'] as $entry) {
                    $attachments = [];
                    foreach ($entry['attachments'] ?? [] as $file) {
                        $attachmentId = (string) Str::uuid();
                        $path = RemarkCommentDetail::attachmentPath($attachmentId);
                        $storedPaths[] = $path;

                        if (!$disk->putFileAs(dirname($path), $file, basename($path))) {
                            throw new RuntimeException('Unable to store the remark comment attachment.');
                        }

                        $attachments[] = [
                            'attachment_id' => $attachmentId,
                            'file_name' => $file->getClientOriginalName(),
                            'file_size' => $file->getSize(),
                            'created_by' => $authorId,
                            'created_at' => now()->toISOString(),
                        ];
                    }

                    $comments[] = RemarkCommentDetail::create([
                        'remark_id' => $remark_id,
                        'comment' => $entry['comment'],
                        'attachments' => $attachments,
                        'created_by' => $authorId,
                    ]);
                }

                return $comments;
            });
        } catch (Throwable $exception) {
            if ($storedPaths) {
                $disk->delete($storedPaths);
            }

            throw $exception;
        }

        return response()->json([
            'status' => 201,
            'success' => true,
            'data' => array_map(fn (RemarkCommentDetail $comment) => $comment->toApiArray(), $comments),
        ], 201);
    }

    public function download(int $remark_id, int $comment_id, string $attachment_id)
    {
        $user = JWTAuth::parseToken()->authenticate();
        abort_unless($this->accessibleRemark($remark_id, $user)->exists(), 404);

        $comment = RemarkCommentDetail::where('remark_id', $remark_id)->findOrFail($comment_id);
        $attachment = collect($comment->attachments)->firstWhere('attachment_id', $attachment_id);
        abort_unless($attachment, 404);

        $disk = Storage::disk('local');
        $path = RemarkCommentDetail::attachmentPath($attachment['attachment_id']);
        abort_unless($disk->exists($path), 404);

        return $disk->download($path, $attachment['file_name'], [
            'Content-Type' => 'application/octet-stream',
        ]);
    }

    private function accessibleRemark(int $remarkId, User $user): Builder
    {
        abort_if(in_array($user->role_id, ['P', 'S'], true), 404);

        return DB::table('remark')
            ->where('remark_id', $remarkId)
            ->where('teacher_id', $user->reg_id)
            ->where('academic_yr', JWTAuth::getPayload()->get('academic_year'))
            ->where('isDelete', 'N');
    }
}
