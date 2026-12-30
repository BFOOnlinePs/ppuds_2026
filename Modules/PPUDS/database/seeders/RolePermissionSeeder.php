<?php

namespace Modules\PPUDS\database\seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\UserRole;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (UserRole::cases() as $role) {
            Role::firstOrCreate(['name' => $role->value, 'guard_name' => 'web']);
        }

        $allPermissions = Permission::query()
            ->where('guard_name', 'web')
            ->pluck('name')
            ->all();

        $this->giveNewPermissions(UserRole::SUPER_ADMIN->value, $allPermissions);
        $this->giveNewPermissions(UserRole::ADMIN->value, $allPermissions);

        foreach ($this->rolePermissions() as $role => $permissions) {
            $this->giveNewPermissions($role, $permissions);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * دور موجود من قبل يأخذ الصلاحيات التي أُنشئت الآن فقط، فلا يضيع ما عُدّل من صفحة الأدوار.
     * دور أُنشئ الآن يأخذ قائمته كاملة.
     */
    private function giveNewPermissions(string $roleName, array $permissions): void
    {
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);

        $startedAt = Carbon::createFromTimestamp($_SERVER['REQUEST_TIME'], config('app.timezone'));
        $isNewRole = $role->created_at?->gte($startedAt) ?? false;

        $newPermissions = Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', array_values(array_unique($permissions)))
            ->when(! $isNewRole, fn ($query) => $query->where('created_at', '>=', $startedAt))
            ->pluck('name')
            ->all();

        $role->givePermissionTo($newPermissions);

        $this->command?->info("Role {$roleName} given " . count($newPermissions) . ' new permissions');
    }

    private function rolePermissions(): array
    {
        return [
            UserRole::STUDENT->value => [
                ...$this->read('StudentCompany'),
                'StudentCompany Details',
                ...$this->read('LeaveRequest'),
                'LeaveRequest Create',
                ...$this->read('StudentAttendance'),
                'StudentAttendance Create',
                'StudentAttendance Report List',
                'Attendance Map View',
                'StudentReport View',
                'StudentReport Info',
                ...$this->read('Survey'),
                'Survey Submit',
                ...$this->read('Announcement'),
                'Announcement Details',
                ...$this->read('Alumni Announcement'),
                ...$this->manage('Note'),
                'WorkExperience View List',
                'WorkExperience Create',
                'WorkExperience Update',
                'WorkExperience Delete',
                // تسليم التقرير النهائي مقصور على الطالب، فلا يُمنح لأي دور آخر.
                'FinalReport View List',
                'FinalReport View',
                'FinalReport Create',
                'FinalReport Update',
                'FinalReport Submit',
                ...$this->branchRead(),
            ],

            UserRole::HEAD_OF_DEPARTMENT->value => [
                'Dashboard Statistics Verification View',
                ...$this->read('Student'),
                'Student Details List',
                'Student Export Companies',
                ...$this->read('Supervisor'),
                'Supervisor Details List',
                ...$this->read('Company'),
                'Company Details List',
                ...$this->read('Company Category'),
                ...$this->read('Company Department'),
                ...$this->read('Major'),
                ...$this->read('Course'),
                ...$this->read('Registration'),
                ...$this->read('StudentCompany'),
                'StudentCompany Details',
                ...$this->read('FieldVisit'),
                ...$this->read('LeaveRequest'),
                'LeaveRequest UniversityApprove',
                ...$this->read('StudentAttendance'),
                'StudentAttendance Report List',
                'Attendance Map View',
                'StudentReport View',
                'StudentReport Info',
                ...$this->read('Survey'),
                ...$this->read('Announcement'),
                'Announcement Details',
                ...$this->read('Report'),
                'Supervisor Report View List',
                'Report AcademicFeedback',
                ...$this->read('Alumni Announcement'),
                'Alumni Report View List',
                ...$this->branchRead(),
            ],

            UserRole::ADMINISTRATIVE_ASSISTANT->value => [
                'Dashboard Statistics Verification View',
                ...$this->read('Student'),
                'Student Details List',
                'Student Export Companies',
                ...$this->manage('Company Category'),
                ...$this->manage('Company Department'),
                ...$this->read('Company'),
                'Company Details List',
                ...$this->read('Major'),
                ...$this->read('Course'),
                ...$this->manage('Registration'),
                'Registration Select Supervisor',
                ...$this->manage('StudentCompany'),
                'StudentCompany Details',
                ...$this->manage('LeaveRequest'),
                ...$this->read('StudentAttendance'),
                'StudentAttendance Report List',
                'Attendance Map View',
                'StudentReport View',
                'StudentReport Info',
                ...$this->read('Announcement'),
                'Announcement Details',
                ...$this->read('Survey'),
                ...$this->manage('Note'),
                ...$this->read('Report'),
                'Supervisor Report View List',
                ...$this->read('Alumni Announcement'),
                'Alumni Report View List',
                ...$this->branchRead(),
            ],

            UserRole::M_AND_E_OFFICER->value => [
                'Dashboard Statistics Verification View',
                ...$this->read('Student'),
                'Student Details List',
                'Student Export Companies',
                ...$this->read('Company'),
                'Company Details List',
                ...$this->read('Registration'),
                ...$this->read('StudentCompany'),
                'StudentCompany Details',
                ...$this->read('FieldVisit'),
                ...$this->read('LeaveRequest'),
                ...$this->read('StudentAttendance'),
                'StudentAttendance Report List',
                'Attendance Map View',
                'StudentReport View',
                'StudentReport Info',
                ...$this->manage('Survey'),
                ...$this->read('Announcement'),
                'Announcement Details',
                ...$this->read('Report'),
                'Supervisor Report View List',
                ...$this->read('Alumni Announcement'),
                'Alumni Report View List',
                ...$this->branchRead(),
            ],

            UserRole::CORPORATE_RELATIONS_OFFICER->value => [
                'Dashboard Statistics Verification View',
                'StudentGrade View List',
                ...$this->read('Student'),
                'Student Details List',
                'Student Export Companies',
                ...$this->manage('Company'),
                'Company Details List',
                ...$this->manage('Company Category'),
                ...$this->manage('Company Department'),
                ...$this->read('Major'),
                ...$this->read('Course'),
                ...$this->read('Registration'),
                ...$this->manage('StudentCompany'),
                'StudentCompany Details',
                ...$this->read('FieldVisit'),
                ...$this->read('LeaveRequest'),
                ...$this->read('StudentAttendance'),
                'StudentAttendance Report List',
                'Attendance Map View',
                ...$this->read('Announcement'),
                'Announcement Details',
                ...$this->read('Survey'),
                ...$this->read('Report'),
                'Supervisor Report View List',
                ...$this->read('Alumni Announcement'),
                'Alumni Report View List',
                ...$this->branchRead(),
            ],

            UserRole::PRACTICAL_TRAINING_SUPERVISOR->value => [
                'Dashboard Statistics Verification View',
                ...$this->read('Student'),
                'Student Details List',
                'Student Export Companies',
                ...$this->read('PracticalSupervisorStudent'),
                'PracticalSupervisorStudent Grade',
                ...$this->read('Supervisor'),
                'Supervisor Details List',
                ...$this->read('Company'),
                'Company Details List',
                ...$this->read('Registration'),
                ...$this->read('StudentCompany'),
                'StudentCompany Details',
                'StudentCompany Assign Evaluation Supervisor',
                ...$this->manage('FieldVisit'),
                ...$this->read('LeaveRequest'),
                'LeaveRequest UniversityApprove',
                ...$this->read('StudentAttendance'),
                'StudentAttendance Update',
                'StudentAttendance Report List',
                'Attendance Map View',
                'StudentReport View',
                'StudentReport Info',
                ...$this->read('Survey'),
                ...$this->read('Announcement'),
                'Announcement Details',
                ...$this->manage('Note'),
                ...$this->read('Report'),
                'Report AcademicFeedback',
                ...$this->read('Alumni Announcement'),
                'Alumni Report View List',
                ...$this->branchRead(),
            ],

            UserRole::COMPANY_SUPERVISOR->value => [
                'Company View',
                'Company Info',
                ...$this->read('Student'),
                'Student Details List',
                'Student Export Companies',
                ...$this->read('StudentCompany'),
                'StudentCompany Details',
                'TrainingPlan View',
                ...$this->read('LeaveRequest'),
                'LeaveRequest CompanyApprove',
                ...$this->read('StudentAttendance'),
                'StudentAttendance Report List',
                'Attendance Map View',
                'StudentReport View',
                'StudentReport Info',
                'Report View List',
                'Report CompanyFeedback',
                ...$this->read('Survey'),
                'Survey Submit',
                ...$this->read('Announcement'),
                'Announcement Details',
                ...$this->manage('Note'),
                ...$this->read('Alumni Announcement'),
                'Alumni Report View List',
                ...$this->branchRead(),
            ],

            UserRole::EVALUATION_SUPERVISOR->value => [
                'EvaluationSupervisorStudent View List',
                'EvaluationSupervisorStudent Grade',
                'EvaluationSupervisorStudent Details',
            ],

            UserRole::USER->value => [],
            UserRole::CUSTOMER->value => [],
        ];
    }

    private function read(string $resource): array
    {
        return [
            "{$resource} View List",
            "{$resource} View",
            "{$resource} Info",
        ];
    }

    private function manage(string $resource): array
    {
        return [
            ...$this->read($resource),
            "{$resource} Create",
            "{$resource} Update",
            "{$resource} Delete",
        ];
    }

    private function branchRead(): array
    {
        return [
            'Branch View List',
            'Branch View',
            'Branch Info',
            'Branch View Details',
        ];
    }
}
