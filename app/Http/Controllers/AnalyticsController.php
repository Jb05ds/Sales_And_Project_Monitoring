<?php

namespace App\Http\Controllers;

use App\Models\MonthlyTarget;
use App\Models\Project;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Project::with('agent');
        if (! $user->isManager()) {
            $query->where('agent_id', $user->id);
        }
        $from = $request->string('from')->toString();
        $to = $request->string('to')->toString();
        $query->inReportDateRange($from ?: null, $to ?: null);
        $projects = $query->get();

        $salesProjects = $projects->whereIn('status', ['Approved', 'Ongoing', 'Completed']);
        $salesByMonth = $salesProjects->groupBy(fn ($p) => $p->date_approved?->format('Y-m'))->map->sum('price');
        $salesBySize = $salesProjects->groupBy('size')->map->sum('price');
        $salesByAgent = $salesProjects->groupBy(fn ($p) => $p->agent->name)->map->sum('price');
        $projectsByStatus = $projects->groupBy('status')->map->count();
        $approvedCount = $projects->whereIn('status', ['Approved', 'Ongoing', 'Completed'])->count();
        $rejectedCount = $projects->where('status', 'Rejected')->count();
        $winRate = ($approvedCount + $rejectedCount) ? round(($approvedCount / ($approvedCount + $rejectedCount)) * 100, 2) : 0;
        $approvedDurations = $projects->whereIn('status', ['Approved', 'Ongoing', 'Completed'])
            ->filter(fn ($p) => $p->duration !== null);
        $averageDuration = $approvedDurations->groupBy('size')->map(fn ($items) => round($items->avg('duration'), 1));

        $targets = MonthlyTarget::query();
        if ($from) {
            $targets->where('month', '>=', substr($from, 0, 7));
        }
        if ($to) {
            $targets->where('month', '<=', substr($to, 0, 7));
        }

        return response()->json([
            'sales_by_month' => $salesByMonth,
            'sales_by_size' => $salesBySize,
            'sales_by_agent' => $salesByAgent,
            'projects_by_status' => $projectsByStatus,
            'win_rate' => $winRate,
            'average_duration' => $averageDuration,
            'targets' => $targets->orderBy('month')->get(['month', 'target_amount']),
        ]);
    }
}
