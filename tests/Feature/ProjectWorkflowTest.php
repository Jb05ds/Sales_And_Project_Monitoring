<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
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

        $this->actingAs($manager)
            ->postJson("/api/projects/{$project->id}/approve", [
                'start_date' => '2026-12-29',
                'deadline' => '2027-01-10',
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
    }
}
