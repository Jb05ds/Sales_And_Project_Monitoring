<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ProjectWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    public function test_seed_style_credentials_can_log_in(): void
    {
        $manager = User::factory()->create([
            'email' => 'manager@example.com',
            'password' => bcrypt('password'),
            'role' => 'manager',
        ]);

        $this->postJson('/api/login', [
            'email' => $manager->email,
            'password' => 'password',
        ])->assertOk()->assertJsonStructure(['user', 'csrf_token']);
    }

    public function test_manager_can_create_a_project_for_an_agent(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $agent = User::factory()->create(['role' => 'agent']);

        $this->actingAs($manager)->postJson('/api/projects', [
            'name' => 'Manager-created project',
            'client' => 'Client',
            'description' => 'Created and assigned by the manager.',
            'price' => 100000,
            'status' => 'For approval',
            'agent_id' => $agent->id,
        ])->assertCreated()
            ->assertJsonPath('project.agent_id', $agent->id)
            ->assertJsonPath('project.status', 'For approval')
            ->assertJsonPath('project.size', 'Medium');
    }

    public function test_agent_project_dates_persist_as_the_selected_calendar_days(): void
    {
        $agent = User::factory()->create(['role' => 'agent']);

        $this->actingAs($agent)->postJson('/api/projects', [
            'name' => 'Date persistence project',
            'client' => 'Client',
            'description' => 'Check calendar date persistence.',
            'price' => 10000,
            'status' => 'Inquiry',
            'start_date' => '2026-12-28',
            'deadline' => '2027-01-03',
        ])->assertCreated()
            ->assertJsonPath('project.start_date', '2026-12-28')
            ->assertJsonPath('project.deadline', '2027-01-03');

        $project = Project::where('name', 'Date persistence project')->firstOrFail();
        $this->assertSame('2026-12-28', $project->start_date->toDateString());
        $this->assertSame('2027-01-03', $project->deadline->toDateString());
    }

    public function test_dashboard_returns_the_server_calendar_date_for_approval_forms(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);

        $this->actingAs($manager)
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('today', now()->toDateString());
    }

    public function test_project_dates_are_serialized_as_calendar_date_strings(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $agent = User::factory()->create(['role' => 'agent']);
        Project::create([
            'name' => 'Calendar serialization project',
            'client' => 'Client',
            'description' => 'Date-only API values must not shift by timezone.',
            'price' => 10000,
            'status' => 'Approved',
            'date_approved' => '2026-12-28',
            'start_date' => '2026-12-28',
            'deadline' => '2027-01-03',
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);

        $this->actingAs($manager)->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('projects.data.0.date_approved', '2026-12-28')
            ->assertJsonPath('projects.data.0.start_date', '2026-12-28')
            ->assertJsonPath('projects.data.0.deadline', '2027-01-03');
    }

    public function test_manager_project_list_includes_projects_from_every_agent(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $agentA = User::factory()->create(['role' => 'agent']);
        $agentB = User::factory()->create(['role' => 'agent']);

        foreach ([$agentA, $agentB] as $index => $agent) {
            Project::create([
                'name' => "Project {$index}",
                'client' => 'Client',
                'description' => 'Visible to the manager.',
                'price' => 10000,
                'status' => $index === 0 ? 'Inquiry' : 'For approval',
                'agent_id' => $agent->id,
                'progress' => 0,
            ]);
        }

        $this->actingAs($manager)
            ->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('projects.total', 2);
    }

    public function test_agents_may_submit_their_project_for_manager_approval(): void
    {
        $agent = User::factory()->create(['role' => 'agent']);
        $project = Project::create([
            'name' => 'Proposal',
            'client' => 'Client',
            'description' => 'Awaiting submission.',
            'price' => 10000,
            'status' => 'Inquiry',
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);

        $this->actingAs($agent)->putJson("/api/projects/{$project->id}", [
            'name' => $project->name,
            'client' => $project->client,
            'description' => $project->description,
            'price' => $project->price,
            'status' => 'For approval',
        ])->assertOk()->assertJsonPath('project.status', 'For approval');

        $this->assertDatabaseHas('project_histories', [
            'project_id' => $project->id,
            'field' => 'status',
            'old_value' => 'Inquiry',
            'new_value' => 'For approval',
        ]);
    }

    public function test_agent_cannot_assign_or_approve_a_project_by_changing_status(): void
    {
        $agent = User::factory()->create(['role' => 'agent']);
        $otherAgent = User::factory()->create(['role' => 'agent']);

        $this->actingAs($agent)->postJson('/api/projects', [
            'name' => 'Agent project',
            'client' => 'Client',
            'description' => 'Project created by an agent.',
            'price' => 1000,
            'status' => 'Approved',
            'agent_id' => $otherAgent->id,
        ])->assertUnprocessable();
    }

    public function test_agent_can_edit_a_pending_project_without_sending_progress(): void
    {
        $agent = User::factory()->create(['role' => 'agent']);
        $project = Project::create([
            'name' => 'Pending project',
            'client' => 'Client',
            'description' => 'Waiting for approval.',
            'price' => 20000,
            'status' => 'For approval',
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);

        $this->actingAs($agent)->putJson("/api/projects/{$project->id}", [
            'name' => 'Pending project revised',
            'client' => 'Client',
            'description' => 'Updated while waiting for approval.',
            'price' => 20000,
            'status' => 'For approval',
        ])->assertOk();

        $this->assertSame('For approval', $project->fresh()->status);
        $this->assertSame(0, $project->fresh()->progress);
    }

    public function test_agent_can_only_access_their_own_projects(): void
    {
        $agentA = User::factory()->create(['role' => 'agent']);
        $agentB = User::factory()->create(['role' => 'agent']);
        $otherProject = Project::create([
            'name' => 'Private project',
            'client' => 'Client',
            'description' => 'Description',
            'price' => 100000,
            'status' => 'Inquiry',
            'agent_id' => $agentB->id,
            'progress' => 0,
        ]);

        $this->actingAs($agentA)
            ->getJson("/api/projects/{$otherProject->id}")
            ->assertForbidden();
    }

    public function test_manager_can_approve_project_and_history_is_recorded(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $agent = User::factory()->create(['role' => 'agent']);
        $project = Project::create([
            'name' => 'Approved project',
            'client' => 'Client',
            'description' => 'Description',
            'price' => 250000,
            'status' => 'For approval',
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);
        $startDate = now()->addDay()->toDateString();
        $deadline = now()->addDays(13)->toDateString();

        $this->actingAs($manager)
            ->postJson("/api/projects/{$project->id}/approve", [
                'start_date' => $startDate,
                'deadline' => $deadline,
            ])
            ->assertOk();

        $project->refresh();
        $this->assertSame('Approved', $project->status);
        $this->assertSame('Medium', $project->size);
        $this->assertDatabaseHas('project_histories', [
            'project_id' => $project->id,
            'field' => 'status',
            'new_value' => 'Approved',
        ]);
        $this->assertDatabaseHas('project_histories', [
            'project_id' => $project->id,
            'field' => 'start_date',
            'new_value' => $startDate,
        ]);
    }

    public function test_manager_cannot_approve_a_project_before_it_is_submitted_for_approval(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $agent = User::factory()->create(['role' => 'agent']);
        $project = Project::create([
            'name' => 'Inquiry project',
            'client' => 'Client',
            'description' => 'Still an inquiry.',
            'price' => 10000,
            'status' => 'Inquiry',
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);

        $this->actingAs($manager)
            ->postJson("/api/projects/{$project->id}/approve", [
                'start_date' => now()->addDay()->toDateString(),
                'deadline' => now()->addDays(10)->toDateString(),
            ])
            ->assertUnprocessable();

        $this->assertSame('Inquiry', $project->fresh()->status);
    }

    public function test_approved_project_dates_cannot_be_cleared_or_made_inconsistent(): void
    {
        $agent = User::factory()->create(['role' => 'agent']);
        $project = Project::create([
            'name' => 'Scheduled project',
            'client' => 'Client',
            'description' => 'Approved with scheduled work.',
            'price' => 100000,
            'status' => 'Approved',
            'date_approved' => '2026-12-28',
            'start_date' => '2026-12-29',
            'deadline' => '2027-01-15',
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);

        $this->actingAs($agent)
            ->putJson("/api/projects/{$project->id}", ['deadline' => null])
            ->assertUnprocessable();

        $this->actingAs($agent)
            ->putJson("/api/projects/{$project->id}", ['deadline' => '2026-12-28'])
            ->assertUnprocessable();

        $this->actingAs($agent)
            ->putJson("/api/projects/{$project->id}", ['start_date' => '2027-01-16'])
            ->assertUnprocessable();
    }

    public function test_progress_edits_allow_unchanged_legacy_dates_before_approval(): void
    {
        $agent = User::factory()->create(['role' => 'agent']);
        $approvedDate = now()->toDateString();
        $startDate = now()->subDay()->toDateString();
        $deadline = now()->addDays(10)->toDateString();
        $project = Project::create([
            'name' => 'Legacy date project',
            'client' => 'Client',
            'description' => 'Imported dates precede approval.',
            'price' => 100000,
            'status' => 'Approved',
            'date_approved' => $approvedDate,
            'start_date' => $startDate,
            'deadline' => $deadline,
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);

        $this->actingAs($agent)->putJson("/api/projects/{$project->id}", [
            'name' => $project->name,
            'client' => $project->client,
            'description' => $project->description,
            'price' => $project->price,
            'status' => 'Approved',
            'start_date' => $startDate,
            'deadline' => $deadline,
            'progress' => 50,
        ])->assertOk()
            ->assertJsonPath('project.progress', 50)
            ->assertJsonPath('project.status', 'Ongoing');
    }

    public function test_progress_after_approval_updates_status(): void
    {
        $agent = User::factory()->create(['role' => 'agent']);
        $project = Project::create([
            'name' => 'Ongoing project',
            'client' => 'Client',
            'description' => 'Description',
            'price' => 500000,
            'status' => 'Approved',
            'date_approved' => '2026-12-28',
            'start_date' => '2026-12-29',
            'deadline' => '2027-01-15',
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);

        $this->actingAs($agent)
            ->putJson("/api/projects/{$project->id}", [
                'name' => $project->name,
                'client' => $project->client,
                'description' => $project->description,
                'price' => $project->price,
                'status' => 'Completed',
            ])
            ->assertUnprocessable();

        $this->actingAs($agent)
            ->putJson("/api/projects/{$project->id}", [
                'name' => $project->name,
                'client' => $project->client,
                'description' => $project->description,
                'price' => $project->price,
                'status' => 'Approved',
                'progress' => 100,
                'start_date' => '2026-12-29',
                'deadline' => '2027-01-15',
            ])
            ->assertOk();

        $project->refresh();
        $this->assertSame('Completed', $project->status);
        $this->assertSame(100, $project->progress);
        $this->assertSame('Large', $project->size);
        $this->assertDatabaseHas('project_histories', [
            'project_id' => $project->id,
            'field' => 'progress',
            'new_value' => '100',
        ]);
    }

    public function test_late_calculation_excludes_completed_projects_and_counts_days_from_dates(): void
    {
        $agent = User::factory()->create(['role' => 'agent']);
        $overdue = Project::create([
            'name' => 'Overdue work',
            'client' => 'Client',
            'description' => 'Still in progress.',
            'price' => 10000,
            'status' => 'Ongoing',
            'deadline' => now()->subDay()->toDateString(),
            'progress' => 50,
            'agent_id' => $agent->id,
        ]);
        $completed = Project::create([
            'name' => 'Completed late',
            'client' => 'Client',
            'description' => 'Done after deadline.',
            'price' => 10000,
            'status' => 'Completed',
            'deadline' => now()->subDay()->toDateString(),
            'progress' => 100,
            'agent_id' => $agent->id,
        ]);

        $this->assertTrue($overdue->is_late);
        $this->assertSame(1, $overdue->days_late);
        $this->assertFalse($completed->is_late);
        $this->assertSame(0, $completed->days_late);
    }

    public function test_analytics_are_computed_from_filtered_project_records(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $agent = User::factory()->create(['name' => 'Sales Agent', 'role' => 'agent']);
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        Project::create([
            'name' => 'Approved analytics project',
            'client' => 'Client A',
            'description' => 'An approved project.',
            'price' => 500000,
            'status' => 'Completed',
            'date_approved' => $today,
            'start_date' => $today,
            'deadline' => $tomorrow,
            'progress' => 100,
            'agent_id' => $agent->id,
        ]);
        Project::create([
            'name' => 'Rejected analytics project',
            'client' => 'Client B',
            'description' => 'A rejected proposal.',
            'price' => 25000,
            'status' => 'Rejected',
            'progress' => 0,
            'agent_id' => $agent->id,
        ]);
        Project::create([
            'name' => 'Outside date range project',
            'client' => 'Client C',
            'description' => 'Approved before the selected period.',
            'price' => 1000000,
            'status' => 'Ongoing',
            'date_approved' => now()->subMonth()->toDateString(),
            'start_date' => now()->subMonth()->toDateString(),
            'deadline' => now()->subMonth()->addDays(30)->toDateString(),
            'progress' => 50,
            'agent_id' => $agent->id,
        ]);

        $this->actingAs($manager)->getJson('/api/analytics?from='.$today.'&to='.$today)
            ->assertOk()
            ->assertJsonPath('sales_by_size.Large', 500000)
            ->assertJsonPath('sales_by_agent.Sales Agent', 500000)
            ->assertJsonPath('projects_by_status.Completed', 1)
            ->assertJsonPath('projects_by_status.Rejected', 1)
            ->assertJsonPath('win_rate', 50)
            ->assertJsonPath('average_duration.Large', 2);
    }

    public function test_sales_export_total_matches_filtered_sales_rows(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $agent = User::factory()->create(['role' => 'agent']);
        Project::create([
            'name' => 'Sales export row',
            'client' => 'Client',
            'description' => 'Approved sale.',
            'price' => 123456,
            'status' => 'Approved',
            'date_approved' => now()->toDateString(),
            'start_date' => now()->addDay()->toDateString(),
            'deadline' => now()->addDays(2)->toDateString(),
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);
        Project::create([
            'name' => 'Excluded pending row',
            'client' => 'Client',
            'description' => 'Not a sale.',
            'price' => 999999,
            'status' => 'For approval',
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);

        $response = $this->actingAs($manager)->get('/api/reports/export?type=sales');

        $response->assertOk();
        $csv = $response->streamedContent();
        $lines = array_map('str_getcsv', preg_split('/\r\n|\n|\r/', trim($csv)));
        $this->assertSame('TOTAL SALES', $lines[2][0]);
        $this->assertEquals(123456, $lines[2][3]);
        $this->assertSame(3, count($lines));
    }

    public function test_agent_report_includes_agents_with_zero_filtered_sales(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $activeAgent = User::factory()->create(['name' => 'Active agent', 'role' => 'agent']);
        $quietAgent = User::factory()->create(['name' => 'Quiet agent', 'role' => 'agent']);
        Project::create([
            'name' => 'Active agent sale',
            'client' => 'Client',
            'description' => 'Approved sale.',
            'price' => 100000,
            'status' => 'Approved',
            'date_approved' => now()->toDateString(),
            'start_date' => now()->addDay()->toDateString(),
            'deadline' => now()->addDays(2)->toDateString(),
            'agent_id' => $activeAgent->id,
            'progress' => 0,
        ]);
        Project::create([
            'name' => 'Active agent late sale',
            'client' => 'Client',
            'description' => 'Ongoing and overdue.',
            'price' => 150000,
            'status' => 'Ongoing',
            'date_approved' => now()->toDateString(),
            'start_date' => now()->subDays(10)->toDateString(),
            'deadline' => now()->subDay()->toDateString(),
            'agent_id' => $activeAgent->id,
            'progress' => 50,
        ]);
        Project::create([
            'name' => 'Active agent rejection',
            'client' => 'Client',
            'description' => 'Rejected proposal.',
            'price' => 50000,
            'status' => 'Rejected',
            'agent_id' => $activeAgent->id,
            'progress' => 0,
        ]);

        $this->actingAs($manager)->getJson('/api/reports?type=agent&from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('rows.0.agent', 'Active agent')
            ->assertJsonPath('rows.0.sales_count', 2)
            ->assertJsonPath('rows.0.total_sales', 250000)
            ->assertJsonPath('rows.0.win_rate', 66.67)
            ->assertJsonPath('rows.0.late_projects', 1)
            ->assertJsonPath('rows.1.agent', 'Quiet agent')
            ->assertJsonPath('rows.1.sales_count', 0)
            ->assertJsonPath('rows.1.total_sales', 0)
            ->assertJsonPath('rows.1.win_rate', 0)
            ->assertJsonPath('rows.1.late_projects', 0);
    }

    public function test_agent_report_can_be_downloaded_as_a_real_xlsx_workbook(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $agent = User::factory()->create(['name' => 'Workbook agent', 'role' => 'agent']);
        Project::create([
            'name' => 'Workbook sale',
            'client' => 'Client',
            'description' => 'Approved sale.',
            'price' => 150000,
            'status' => 'Approved',
            'date_approved' => now()->toDateString(),
            'start_date' => now()->addDay()->toDateString(),
            'deadline' => now()->addDays(3)->toDateString(),
            'agent_id' => $agent->id,
            'progress' => 0,
        ]);

        $response = $this->actingAs($manager)
            ->get('/api/reports/export?type=agent&format=xlsx');

        $response->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertHeader('content-disposition', 'attachment; filename=agent-report.xlsx');

        $path = $response->baseResponse->getFile()->getPathname();
        $workbook = null;
        try {
            $workbook = IOFactory::load($path);
            $sheet = $workbook->getActiveSheet();
            $this->assertSame('Agent', $sheet->getCell('A1')->getValue());
            $this->assertSame('Sales', $sheet->getCell('B1')->getValue());
            $this->assertSame('Total Sales', $sheet->getCell('C1')->getValue());
            $this->assertSame('Win Rate (%)', $sheet->getCell('D1')->getValue());
            $this->assertSame('Late Projects', $sheet->getCell('E1')->getValue());
            $this->assertSame('Workbook agent', $sheet->getCell('A2')->getValue());
            $this->assertEquals(1, $sheet->getCell('B2')->getValue());
            $this->assertEquals(150000, $sheet->getCell('C2')->getValue());
            $this->assertEquals(100, $sheet->getCell('D2')->getValue());
            $this->assertEquals(0, $sheet->getCell('E2')->getValue());
        } finally {
            if ($workbook) {
                $workbook->disconnectWorksheets();
            }
            if (is_file($path) && ! unlink($path)) {
                throw new \RuntimeException('Unable to clean up the test workbook.');
            }
        }
    }
}
