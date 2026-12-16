<?php

namespace App\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Teacher extends Model
{
    use HasFactory;

    protected $table = 'teacher';

    protected $primaryKey = 'teacher_id';

    public $timestamps = false;

    protected $hidden = ['classroom_ai_pending_password'];

    protected $casts = ['classroom_ai_pending_password' => 'encrypted'];

    protected $fillable = [
        'employee_id',
        'name',
        'father_spouse_name',
        'birthday',
        'date_of_joining',
        'sex',
        'religion',
        'blood_group',
        'address',
        'phone',
        'email',
        'designation',
        'academic_qual',
        'professional_qual',
        'special_sub',
        'trained',
        'experience',
        'aadhar_card_no',
        'teacher_image_name',
        'class_id',
        'section_id',
        'isDelete',
        'tc_id',
        'emergency_phone',
        'permanent_address',
        'tc_id'
    ];  // getTeacher

    public function getTeacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }
}
