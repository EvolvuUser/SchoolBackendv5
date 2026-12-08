<?php

namespace App\Http\Controllers;

use App\Http\Services\RemarkCommentWriter;
use App\Models\RemarkCommentDetail;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tymon\JWTAuth\Facades\JWTAuth;

class StudentRemarkCommentController extends Controller
{
    public function store(Request $request, int $remark_id, RemarkCommentWriter $writer)
    {
        $user = JWTAuth::parseToken()->authenticate();
        abort_if(JWTAuth::getPayload()->get('impersonation') === true, 403);
        $validated = $request->validate(RemarkCommentWriter::rules());
        $remark = $this->accessibleRemark($remark_id, $user);
        [$savedRemark] = $writer->writeForRemarks($user, $validated['comments'], function () use ($remark, $remark_id) {
            abort_unless($remark->lockForUpdate()->first(), 404);

            return [['remark_id' => $remark_id]];
        });

        return response()->json([
            'status' => 201,
            'success' => true,
            'data' => array_map(fn (RemarkCommentDetail $comment) => $comment->toApiArray(), $savedRemark['comments']),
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
