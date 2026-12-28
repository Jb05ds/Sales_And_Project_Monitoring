<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Project;
use App\Models\MonthlyTarget;
use App\Models\ProjectHistory;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $manager = User::updateOrCreate(
            ['email' => 'manager@example.com'],
            ['name' => 'Project Manager', 'password' => Hash::make('password'), 'role' => 'manager']
        );

        $agents = collect([
            ['name' => 'Agent A', 'email' => 'agent.a@example.com'],
            ['name' => 'Agent B', 'email' => 'agent.b@example.com'],
            ['name' => 'Agent C', 'email' => 'agent.c@example.com'],
        ]);

        $agentModels = $agents->mapWithKeys(function ($agent) {
            $model = User::updateOrCreate(
                ['email' => $agent['email']],
                ['name' => $agent['name'], 'password' => Hash::make('password'), 'role' => 'agent']
            );

            return [substr($agent['name'], -1) => $model];
        });

        MonthlyTarget::updateOrCreate(
            ['month' => '2026-10'],
            ['target_amount' => 1000000]
        );
        MonthlyTarget::updateOrCreate(
            ['month' => '2026-11'],
            ['target_amount' => 1000000]
        );
        MonthlyTarget::updateOrCreate(
            ['month' => '2026-12'],
            ['target_amount' => 1000000]
        );

        $projects = [
            ['name' => 'Company website', 'client' => 'Northstar Retail', 'description' => 'Corporate website redesign and development', 'price' => 80000, 'status' => 'Completed', 'date_approved' => '2026-10-05', 'start_date' => '2026-10-07', 'deadline' => '2026-11-05', 'progress' => 100, 'agent' => 'A', 'remarks' => null],
            ['name' => 'Inventory system', 'client' => 'Metro Supplies', 'description' => 'Inventory management and reporting system', 'price' => 350000, 'status' => 'Ongoing', 'date_approved' => '2026-10-12', 'start_date' => '2026-10-19', 'deadline' => '2026-12-18', 'progress' => 80, 'agent' => 'B', 'remarks' => null],
            ['name' => 'Office network setup', 'client' => 'Greenfield Office', 'description' => 'Structured network installation and configuration', 'price' => 250000, 'status' => 'Completed', 'date_approved' => '2026-10-20', 'start_date' => '2026-10-26', 'deadline' => '2026-11-27', 'progress' => 100, 'agent' => 'A', 'remarks' => null],
            ['name' => 'Payroll system', 'client' => 'PeopleFirst Co.', 'description' => 'Payroll processing and employee records platform', 'price' => 650000, 'status' => 'Ongoing', 'date_approved' => '2026-11-03', 'start_date' => '2026-11-09', 'deadline' => '2027-02-26', 'progress' => 45, 'agent' => 'B', 'remarks' => null],
            ['name' => 'Logo and branding', 'client' => 'Brightside Cafe', 'description' => 'Brand identity, logo suite and style guide', 'price' => 35000, 'status' => 'Completed', 'date_approved' => '2026-11-09', 'start_date' => '2026-11-11', 'deadline' => '2026-11-27', 'progress' => 100, 'agent' => 'C', 'remarks' => null],
            ['name' => 'CCTV installation', 'client' => 'Central Pharmacy', 'description' => 'CCTV survey, installation and training', 'price' => 95000, 'status' => 'Ongoing', 'date_approved' => '2026-11-16', 'start_date' => '2026-11-18', 'deadline' => '2026-12-11', 'progress' => 90, 'agent' => 'A', 'remarks' => null],
            ['name' => 'Booking app', 'client' => 'Island Tours', 'description' => 'Customer booking and scheduling application', 'price' => 480000, 'status' => 'Ongoing', 'date_approved' => '2026-11-24', 'start_date' => '2026-12-01', 'deadline' => '2027-01-29', 'progress' => 40, 'agent' => 'C', 'remarks' => null],
            ['name' => 'School portal', 'client' => 'Horizon Academy', 'description' => 'School information and student portal', 'price' => 1200000, 'status' => 'Approved', 'date_approved' => '2026-12-01', 'start_date' => '2027-01-04', 'deadline' => '2027-05-28', 'progress' => 0, 'agent' => 'B', 'remarks' => null],
            ['name' => 'Data backup setup', 'client' => 'Lakeside Clinic', 'description' => 'Automated backup system with recovery testing', 'price' => 60000, 'status' => 'Completed', 'date_approved' => '2026-12-07', 'start_date' => '2026-12-09', 'deadline' => '2026-12-18', 'progress' => 100, 'agent' => 'C', 'remarks' => null],
            ['name' => 'Online store', 'client' => 'Urban Lifestyle Shop', 'description' => 'Online catalog and checkout implementation', 'price' => 180000, 'status' => 'For approval', 'date_approved' => null, 'start_date' => null, 'deadline' => null, 'progress' => 0, 'agent' => 'C', 'remarks' => null],
            ['name' => 'Landing page', 'client' => 'Fresh Bites', 'description' => 'Promotional landing page and lead form', 'price' => 25000, 'status' => 'Rejected', 'date_approved' => null, 'start_date' => null, 'deadline' => null, 'progress' => 0, 'agent' => 'A', 'remarks' => 'Proposal did not meet the campaign timeline.'],
            ['name' => 'Branch office system', 'client' => 'Eastside Properties', 'description' => 'Branch operations and reporting system', 'price' => 900000, 'status' => 'Inquiry', 'date_approved' => null, 'start_date' => null, 'deadline' => null, 'progress' => 0, 'agent' => 'B', 'remarks' => null],
        ];

        foreach ($projects as $project) {
            $agentKey = $project['agent'];
            unset($project['agent']);
            $project['agent_id'] = $agentModels[$agentKey]->id;
            $model = Project::updateOrCreate(['name' => $project['name']], $project);
            if (!$model->histories()->exists()) {
                ProjectHistory::create([
                    'project_id' => $model->id,
                    'field' => 'status',
                    'old_value' => null,
                    'new_value' => $model->status,
                    'changed_at' => now(),
                    'user_id' => $agentModels[$agentKey]->id,
                ]);
            }
        }
    }
}
