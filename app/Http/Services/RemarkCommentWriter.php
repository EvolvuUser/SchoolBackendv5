<?php

namespace App\Http\Services;

use App\Models\RemarkCommentDetail;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class RemarkCommentWriter
{
    public static function rules(bool $required = true): array
    {
        return [
            'comments' => [$required ? 'required' : 'sometimes', 'array'],
            'comments.*' => ['required', 'array:comment,attachments'],
            'comments.*.comment' => ['required', 'string', 'max:5000'],
            'comments.*.attachments' => ['sometimes', 'array'],
            'comments.*.attachments.*' => ['required', 'file', 'max:10240'],
        ];
    }

    public function writeForRemarks(User $user, array $entries, Closure $resolveRemarks): array
    {
        $authorId = $user->getRawOriginal('user_id');
        $disk = Storage::disk('local');
        $storedPaths = [];

        try {
            return DB::transaction(function () use ($resolveRemarks, $entries, $authorId, $disk, &$storedPaths) {
                $remarks = $resolveRemarks();

                foreach ($remarks as $index => $remark) {
                    $remarks[$index]['comments'] = [];
                    foreach ($entries as $entry) {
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

                        $remarks[$index]['comments'][] = RemarkCommentDetail::create([
                            'remark_id' => $remark['remark_id'],
                            'comment' => $entry['comment'],
                            'attachments' => $attachments,
                            'created_by' => $authorId,
                        ]);
                    }
                }

                return $remarks;
            });
        } catch (Throwable $exception) {
            if ($storedPaths) {
                $disk->delete($storedPaths);
            }

            throw $exception;
        }
    }
}
