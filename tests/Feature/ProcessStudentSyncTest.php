<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Entities\User;
use Modules\Core\Enums\UserRole;
use Modules\PPUDS\Entities\StudentProfile;
use Modules\PPUDS\Jobs\ProcessStudentSync;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProcessStudentSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        // مثل TrainingPlanTest: يحتاج قاعدة MySQL مخصصة للاختبارات
        // DB_CONNECTION=mysql DB_DATABASE=ppuds_2026_test vendor/bin/phpunit --filter ProcessStudentSyncTest
        if (! str_ends_with((string) getenv('DB_DATABASE'), '_test')) {
            $this->markTestSkipped('Requires a dedicated MySQL test database.');
        }

        parent::setUp();

        Storage::fake('media');
        Role::findOrCreate(UserRole::STUDENT->value, 'web');
    }

    public function test_new_student_gets_an_account_and_a_profile(): void
    {
        ProcessStudentSync::dispatchSync($this->universityStudent(228065));

        $profile = StudentProfile::query()->where('student_number', 228065)->sole();
        $this->assertSame('228065@ppu.edu.ps', $profile->user->email);
        $this->assertSame(5, (int) $profile->semester_level);
    }

    /**
     * الحالة التي ظهرت في السجل: ملف الطالب على حساب بإيميل غير بريده الجامعي.
     */
    public function test_profile_on_an_account_with_another_email_is_updated_in_place(): void
    {
        $owner = $this->user('yasin@example.test');
        $profile = $this->profile($owner, 228065);
        $usersBefore = User::query()->count();

        ProcessStudentSync::dispatchSync($this->universityStudent(228065));

        $this->assertSame($usersBefore, User::query()->count());
        $this->assertSame(1, StudentProfile::withTrashed()->where('student_number', 228065)->count());
        $this->assertSame(5, (int) $profile->fresh()->semester_level);
        $this->assertSame('yasin@example.test', $owner->fresh()->email);
        $this->assertSame('ياسين بلال خالد حسين', $owner->fresh()->name);
    }

    public function test_soft_deleted_profile_is_restored_on_its_account(): void
    {
        $owner = $this->user('nehad@example.test');
        $profile = $this->profile($owner, 238092);
        $profile->delete();

        ProcessStudentSync::dispatchSync($this->universityStudent(238092));

        $this->assertFalse($profile->fresh()->trashed());
        $this->assertSame($owner->id, (int) $profile->fresh()->user_id);
    }

    public function test_deleted_account_stops_with_a_clear_message_and_creates_nothing(): void
    {
        $owner = $this->user('deleted@example.test');
        $this->profile($owner, 238092);
        $owner->delete();
        $usersBefore = User::withTrashed()->count();

        try {
            ProcessStudentSync::dispatchSync($this->universityStudent(238092));
            $this->fail('The sync should stop for a deleted account.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('محذوف', $exception->getMessage());
        }

        $this->assertSame($usersBefore, User::withTrashed()->count());
    }

    private function universityStudent(int $number): array
    {
        return [
            'studentNo' => $number,
            'studentNameEnglish' => 'YASIN BILAL KHALED HUSSAIN',
            'studentNameArabic' => 'ياسين بلال خالد حسين',
            'studentTawjihiGrade' => 85.4,
            'admissionYear' => 2022,
            'studentBirthDate' => '2005-01-01T00:00:00',
            'studentMobile' => '0569496758',
            'levelSem' => 5,
            'studentSex' => 0,
            'majorNo' => 29101,
        ];
    }

    private function user(string $email): User
    {
        return User::query()->forceCreate([
            'name' => $email,
            'email' => $email,
            'password' => 'secret',
            'email_verified_at' => now(),
        ]);
    }

    private function profile(User $user, int $number): StudentProfile
    {
        return StudentProfile::query()->forceCreate([
            'user_id' => $user->id,
            'student_number' => (string) $number,
            'semester_level' => 1,
        ]);
    }
}
