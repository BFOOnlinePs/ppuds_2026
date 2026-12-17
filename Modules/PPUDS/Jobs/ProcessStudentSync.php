<?php

namespace Modules\PPUDS\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Modules\Core\Entities\User;
use Modules\Core\Enums\UserRole;
use Modules\PPUDS\Entities\Major;
use Modules\PPUDS\Entities\StudentProfile;
use Modules\PPUDS\Enums\StudentGender;
use Modules\PPUDS\Services\PpuApiService;

class ProcessStudentSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $data;

    protected $initiatorId;

    public function __construct(array $data, ?int $initiatorId = null)
    {
        $this->data = $data;
        $this->initiatorId = $initiatorId;
    }

    public function handle()
    {
        $data = $this->data;
        $studentId = $data['studentNo'] ?? null;

        if (!$studentId) return;

        try {
            DB::transaction(function () use ($data, $studentId) {
                $email = $studentId . '@ppu.edu.ps';

                // الرقم الجامعي هو هوية الطالب: قد يكون ملفه موجوداً على حساب بإيميل آخر
                // (أُنشئ يدوياً أو بالدخول الموحد) أو محذوفاً حذفاً ناعماً، وفي الحالتين كان
                // البحث بالإيميل وحده يُنشئ حساباً جديداً ثم يفشل على فهرس student_number الفريد.
                $profile = StudentProfile::withTrashed()->where('student_number', $studentId)->first();
                $user = $profile ? User::withTrashed()->find($profile->user_id) : null;

                if ($user?->trashed()) {
                    throw new \RuntimeException("حساب الطالب {$studentId} محذوف في النظام (المستخدم رقم {$user->id})، استرجعه من صفحة المستخدمين ثم أعد المزامنة.");
                }

                $user ??= User::firstOrNew(['email' => $email]);

                $user->fill([
                    'name'      => $data['studentNameArabic'],
                    'name_en'   => $data['studentNameEnglish'],
                    'phone'     => $this->sanitizePhone($data['studentMobile'] ?? '00000000'),
                    'password'  => Hash::make($studentId),
                ]);

                if (! $user->exists) {
                    $user->email = $email;
                }

                $user->save();

                if (method_exists($user, 'assignRole')) {
                    $user->assignRole(UserRole::STUDENT->value);
                }

                if (method_exists($user, 'removeRole') && $user->hasRole(UserRole::SUPER_ADMIN->value)) {
                    $user->removeRole(UserRole::SUPER_ADMIN->value);
                }

                if ($user->wasRecentlyCreated && method_exists($user, 'generateAvatar')) {
                    $user->generateAvatar();
                }

                $localMajor = Major::where('reference_code', $data['majorNo'])->first();

                $profileData = [
                    'dob'             => isset($data['studentBirthDate']) ? substr($data['studentBirthDate'], 0, 10) : null,
                    'gender'          => ($data['studentSex'] ?? 0) == 0 ? StudentGender::MALE->value : StudentGender::FEMALE->value,
                    'tawjihi_gpa'     => $data['studentTawjihiGrade'],
                    'enrollment_year' => $data['admissionYear'],
                    'semester_level'  => $data['levelSem'],
                    'major_id'        => $localMajor?->id,
                ];

                if (! $profile) {
                    $user->studentProfile()->create($profileData + ['student_number' => $studentId]);

                    return;
                }

                if ($profile->trashed()) {
                    $profile->restore();
                }

                $profile->fill($profileData + ['user_id' => $user->id])->save();
            });

            $studentName = $data['studentNameArabic'] ?? $data['studentNameEnglish'] ?? $studentId;
            PpuApiService::logToTerminal("✓ تمت مزامنة الطالب {$studentName}", $this->initiatorId);

        } catch (\Exception $e) {
            $studentName = $data['studentNameArabic'] ?? $data['studentNameEnglish'] ?? $studentId;
            PpuApiService::logToTerminal("✗ فشلت مزامنة الطالب {$studentName}: " . $e->getMessage(), $this->initiatorId);
            Log::error("ProcessStudentSync Error for {$studentId}: " . $e->getMessage());
            throw $e;
        }
    }

    private function sanitizePhone($phone)
    {
        if (!$phone) return '00000000';
        $westernArray = ['0','1','2','3','4','5','6','7','8','9'];
        $easternArray = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $phone = str_replace($easternArray, $westernArray, $phone);
        return preg_replace('/[^0-9]/', '', $phone);
    }
}
