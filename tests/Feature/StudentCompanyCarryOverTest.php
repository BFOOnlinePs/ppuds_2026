<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Core\Entities\User;
use Modules\Core\Livewire\Pages\Settings\Index as SettingsIndex;
use Modules\PPUDS\Entities\Company;
use Modules\PPUDS\Entities\Course;
use Modules\PPUDS\Entities\Registration;
use Modules\PPUDS\Entities\StudentCompany;
use Modules\PPUDS\Enums\SemesterType;
use Modules\PPUDS\Enums\TrainingStatus;
use Modules\PPUDS\Services\StudentCompanyCarryOverService;
use Modules\PPUDS\Settings\GeneralSettings;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StudentCompanyCarryOverTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Course $course;

    protected function setUp(): void
    {
        // مثل TrainingPlanTest: يحتاج قاعدة MySQL مخصصة للاختبارات
        // DB_CONNECTION=mysql DB_DATABASE=ppuds_2026_test vendor/bin/phpunit --filter StudentCompanyCarryOverTest
        if (! str_ends_with((string) getenv('DB_DATABASE'), '_test')) {
            $this->markTestSkipped('Requires a dedicated MySQL test database.');
        }

        parent::setUp();

        GeneralSettings::fake(['semester_type' => SemesterType::SECOND, 'year' => 2026]);

        $this->admin = $this->user();
        $this->course = Course::create([
            'course_code' => 'STAGE-1',
            'hours' => 3,
            'name' => 'STAGE-1',
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_current_student_gets_the_last_company_of_a_previous_registration(): void
    {
        $student = $this->user();
        $older = $this->company('Older');
        $latest = $this->company('Latest');
        $this->placement($this->registration($student, SemesterType::FIRST, 2025), $older);
        $this->placement($this->registration($student, SemesterType::FIRST, 2026), $latest);
        $current = $this->registration($student, SemesterType::SECOND, 2026);

        $stats = app(StudentCompanyCarryOverService::class)->carryOver($this->admin->id);

        $placement = StudentCompany::query()->where('registration_id', $current->id)->sole();
        $this->assertSame($latest->id, $placement->company_id);
        $this->assertSame(TrainingStatus::AVAILABLE, $placement->status);
        $this->assertSame(1, $stats['linked']);
    }

    public function test_student_not_registered_in_the_current_semester_is_untouched(): void
    {
        $student = $this->user();
        $old = $this->registration($student, SemesterType::FIRST, 2026);
        $this->placement($old, $this->company('Old'));

        $stats = app(StudentCompanyCarryOverService::class)->carryOver($this->admin->id);

        $this->assertSame(1, StudentCompany::query()->count());
        $this->assertSame(0, $stats['current_registrations']);
    }

    public function test_current_registration_that_already_has_a_company_is_kept(): void
    {
        $student = $this->user();
        $this->placement($this->registration($student, SemesterType::FIRST, 2026), $this->company('Old'));
        $current = $this->registration($student, SemesterType::SECOND, 2026);
        $chosen = $this->company('Chosen');
        $this->placement($current, $chosen);

        $stats = app(StudentCompanyCarryOverService::class)->carryOver($this->admin->id);

        $this->assertSame($chosen->id, StudentCompany::query()->where('registration_id', $current->id)->sole()->company_id);
        $this->assertSame(1, $stats['already_linked']);
        $this->assertSame(0, $stats['linked']);
    }

    public function test_deleted_previous_placement_is_ignored(): void
    {
        $student = $this->user();
        $kept = $this->company('Kept');
        $this->placement($this->registration($student, SemesterType::FIRST, 2025), $kept);
        $this->placement($this->registration($student, SemesterType::FIRST, 2026), $this->company('Cancelled'), TrainingStatus::DELETED);
        $current = $this->registration($student, SemesterType::SECOND, 2026);

        app(StudentCompanyCarryOverService::class)->carryOver($this->admin->id);

        $this->assertSame($kept->id, StudentCompany::query()->where('registration_id', $current->id)->sole()->company_id);
    }

    public function test_preview_counts_without_writing(): void
    {
        $withHistory = $this->user();
        $this->placement($this->registration($withHistory, SemesterType::FIRST, 2026), $this->company('Old'));
        $this->registration($withHistory, SemesterType::SECOND, 2026);
        $this->registration($this->user(), SemesterType::SECOND, 2026);

        $stats = app(StudentCompanyCarryOverService::class)->preview();

        $this->assertSame(['current_registrations' => 2, 'already_linked' => 0, 'linked' => 1, 'without_previous' => 1], $stats);
        $this->assertSame(1, StudentCompany::query()->count());
    }

    public function test_settings_button_links_current_students(): void
    {
        $student = $this->user();
        $company = $this->company('Old');
        $this->placement($this->registration($student, SemesterType::FIRST, 2026), $company);
        $current = $this->registration($student, SemesterType::SECOND, 2026);

        $this->admin->givePermissionTo(Permission::findOrCreate('Setting Update', 'web'));
        $this->actingAs($this->admin);

        Livewire::test(SettingsIndex::class)
            ->callFormComponentAction('carryOverCompaniesAction', 'carryOverCompanies')
            ->assertHasNoFormComponentActionErrors();

        $this->assertSame($company->id, StudentCompany::query()->where('registration_id', $current->id)->sole()->company_id);
    }

    private function user(): User
    {
        static $sequence = 0;
        $sequence++;

        return User::query()->forceCreate([
            'name' => "Carry {$sequence}",
            'email' => "carry{$sequence}@example.test",
            'password' => 'secret',
            'email_verified_at' => now(),
        ]);
    }

    private function registration(User $student, SemesterType $semester, int $year): Registration
    {
        return Registration::create([
            'student_id' => $student->id,
            'course_id' => $this->course->id,
            'semester' => $semester,
            'year' => $year,
            'created_by' => $this->admin->id,
        ]);
    }

    private function company(string $name): Company
    {
        Schema::disableForeignKeyConstraints();

        $company = Company::create([
            'name' => $name,
            'company_category_id' => 1,
            'created_by' => $this->admin->id,
        ]);

        Schema::enableForeignKeyConstraints();

        return $company;
    }

    private function placement(Registration $registration, Company $company, TrainingStatus $status = TrainingStatus::AVAILABLE): StudentCompany
    {
        return StudentCompany::create([
            'registration_id' => $registration->id,
            'student_id' => $registration->student_id,
            'company_id' => $company->id,
            'status' => $status,
            'created_by' => $this->admin->id,
        ]);
    }
}
