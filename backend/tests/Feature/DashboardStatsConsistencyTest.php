<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Incident;
use App\Models\Patient;
use App\Models\PepSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardStatsConsistencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_stats_keeps_case_completion_and_dose_compliance_mathematically_consistent(): void
    {
        $user = User::factory()->create([
            'role' => 'clinic_admin',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        Sanctum::actingAs($user);

        $barangay = Barangay::create([
            'name' => 'Aplaya',
            'latitude' => 6.74253724,
            'longitude' => 125.37262805,
        ]);

        $patient = Patient::create([
            'full_name' => 'Dashboard Test Patient',
            'age' => 30,
            'sex' => 'Male',
            'address' => 'Purok 1',
            'sms_consent' => false,
        ]);

        $completedIncident = Incident::create([
            'patient_id' => $patient->id,
            'barangay_id' => $barangay->id,
            'incident_date' => today()->toDateString(),
            'animal_type' => 'Dog',
            'bite_site' => 'Leg',
            'who_category' => 'III',
            'status' => 'Completed',
        ]);

        $activeIncident = Incident::create([
            'patient_id' => $patient->id,
            'barangay_id' => $barangay->id,
            'incident_date' => today()->toDateString(),
            'animal_type' => 'Cat',
            'bite_site' => 'Hand',
            'who_category' => 'II',
            'status' => 'Active',
        ]);

        // 2 Done + 1 Rescheduled (future) + 1 Pending (future) + 1 Missed = 5 doses (40% dose compliance)
        PepSchedule::create(['incident_id' => $completedIncident->id, 'dose_day' => 0, 'scheduled_date' => today()->toDateString(), 'status' => 'Done']);
        PepSchedule::create(['incident_id' => $completedIncident->id, 'dose_day' => 3, 'scheduled_date' => today()->toDateString(), 'status' => 'Completed']);
        PepSchedule::create(['incident_id' => $activeIncident->id, 'dose_day' => 0, 'scheduled_date' => today()->toDateString(), 'status' => 'Rescheduled']);
        PepSchedule::create(['incident_id' => $activeIncident->id, 'dose_day' => 3, 'scheduled_date' => today()->addDays(2)->toDateString(), 'status' => 'Pending']);
        PepSchedule::create(['incident_id' => $activeIncident->id, 'dose_day' => 7, 'scheduled_date' => today()->subDay()->toDateString(), 'status' => 'Pending']);

        $response = $this->getJson('/api/dashboard/stats')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('stats.totalCases', 2)
            ->assertJsonPath('stats.completedVaccinations', 1)
            ->assertJsonPath('stats.caseCompletionRate', 50)
            ->assertJsonPath('stats.completedDoses', 2)
            ->assertJsonPath('stats.totalDoses', 5)
            ->assertJsonPath('stats.pendingDoses', 2)
            ->assertJsonPath('stats.overdueDoses', 1)
            ->assertJsonPath('stats.complianceRate', 40);

        $compliance = $response->json('vaccinationCompliance');
        $this->assertSame(5, array_sum(array_column($compliance, 'value')));
    }
}
