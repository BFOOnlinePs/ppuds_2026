<?php

namespace Modules\PPUDS\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\PPUDS\Entities\Registration;
use Modules\PPUDS\Entities\StudentCompany;
use Modules\PPUDS\Enums\TrainingStatus;
use Modules\PPUDS\Settings\GeneralSettings;

/**
 * يُسند لكل طالب مسجل في الفصل الحالي (من الإعدادات) وليس له تدريب فيه
 * آخرَ شركة تدرب فيها في تسجيل سابق: نفس الشركة والفرع والقسم بحالة "ساري".
 * الطلاب غير المسجلين في الفصل الحالي لا يُمسّون.
 */
class StudentCompanyCarryOverService
{
    private const CHUNK_SIZE = 500;

    /**
     * أعداد ما سيحدث دون أي كتابة، لعرضها في نافذة التأكيد.
     */
    public function preview(): array
    {
        $stats = $this->emptyStats();

        $this->eachChunk(function (Collection $registrations, Collection $previousPlacements) use (&$stats): void {
            foreach ($registrations as $registration) {
                $previousPlacements->has($registration->student_id)
                    ? $stats['linked']++
                    : $stats['without_previous']++;
            }
        }, $stats);

        return $stats;
    }

    public function carryOver(int $createdBy): array
    {
        $stats = $this->emptyStats();

        DB::transaction(function () use ($createdBy, &$stats): void {
            $this->eachChunk(function (Collection $registrations, Collection $previousPlacements) use ($createdBy, &$stats): void {
                foreach ($registrations as $registration) {
                    $previous = $previousPlacements->get($registration->student_id);

                    if (! $previous) {
                        $stats['without_previous']++;

                        continue;
                    }

                    StudentCompany::create([
                        'registration_id' => $registration->id,
                        'student_id' => $registration->student_id,
                        'company_id' => $previous->company_id,
                        'branch_id' => $previous->branch_id,
                        'department_id' => $previous->department_id,
                        'status' => TrainingStatus::AVAILABLE,
                        'created_by' => $createdBy,
                    ]);

                    $stats['linked']++;
                }
            }, $stats);
        });

        return $stats;
    }

    private function emptyStats(): array
    {
        return [
            'current_registrations' => 0,
            'already_linked' => 0,
            'linked' => 0,
            'without_previous' => 0,
        ];
    }

    /**
     * تسجيلات الفصل الحالي التي بلا تدريب، دفعةً دفعة، مع آخر تدريب سابق لكل طالب فيها.
     */
    private function eachChunk(callable $callback, array &$stats): void
    {
        [$semester, $year] = $this->currentSemester();

        $currentRegistrations = Registration::query()
            ->where('semester', $semester)
            ->where('year', $year);

        $stats['current_registrations'] = (clone $currentRegistrations)->count();
        $stats['already_linked'] = (clone $currentRegistrations)->whereHas('studentCompanies')->count();

        // تُجمع المعرّفات قبل أي إنشاء حتى لا تتغير الدفعات أثناء الإسناد
        $pending = (clone $currentRegistrations)
            ->whereDoesntHave('studentCompanies')
            ->orderBy('id')
            ->pluck('id');

        foreach ($pending->chunk(self::CHUNK_SIZE) as $ids) {
            $registrations = Registration::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->get(['id', 'student_id']);

            $callback($registrations, $this->previousPlacements($registrations->pluck('student_id')->unique(), $semester, $year));
        }
    }

    /**
     * آخر تدريب لكل طالب في تسجيل غير تسجيلات الفصل الحالي: الأحدث سنةً ثم الأحدث إنشاءً.
     * يُتجاهل التدريب المحذوف الحالة أو الذي شركته محذوفة.
     */
    private function previousPlacements(Collection $studentIds, int $semester, int $year): Collection
    {
        $placements = (new StudentCompany())->getTable();
        $registrations = (new Registration())->getTable();

        return StudentCompany::query()
            ->select("{$placements}.*")
            ->join($registrations, "{$registrations}.id", '=', "{$placements}.registration_id")
            ->whereNull("{$registrations}.deleted_at")
            ->whereIn("{$placements}.student_id", $studentIds)
            ->whereNotNull("{$placements}.company_id")
            ->where("{$placements}.status", '!=', TrainingStatus::DELETED->value)
            ->whereHas('company')
            ->where("{$registrations}.year", '<=', $year)
            ->where(fn (Builder $query) => $query
                ->where("{$registrations}.year", '!=', $year)
                ->orWhere("{$registrations}.semester", '!=', $semester))
            ->orderByDesc("{$registrations}.year")
            ->orderByDesc("{$placements}.id")
            ->get()
            ->unique('student_id')
            ->keyBy('student_id');
    }

    private function currentSemester(): array
    {
        $settings = app(GeneralSettings::class);

        return [(int) $settings->semester_type->value, (int) $settings->year];
    }
}
