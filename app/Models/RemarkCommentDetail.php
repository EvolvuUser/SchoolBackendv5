<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RemarkCommentDetail extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'remark_comment_detail';
    protected $primaryKey = 'comment_id';
    protected $fillable = ['remark_id', 'comment', 'attachments', 'created_by'];
    protected $casts = ['attachments' => 'array'];

    public static function attachmentPath(string $attachmentId): string
    {
        return 'remark-comment-attachments/' . $attachmentId;
    }

    public function toApiArray(): array
    {
        $comment = $this->toArray();
        $comment['attachments'] = array_map(function ($attachment) {
            return $attachment + [
                'file_url' => route('student-remark-comments.attachments.download', [
                    'remark_id' => $this->remark_id,
                    'comment_id' => $this->comment_id,
                    'attachment_id' => $attachment['attachment_id'],
                ]),
            ];
        }, $this->attachments);

        return $comment;
    }
}
