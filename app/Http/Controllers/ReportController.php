<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request)
    {
        $type = $request->string('type')->toString();
        $projects = $this->filtered($request);

        return response()->json(match ($type) {
            'sales' => ['rows' => $projects->whereIn('status', ['Approved', 'Ongoing', 'Completed'])->values(),
                'total' => $projects->whereIn('status', ['Approved', 'Ongoing', 'Completed'])->sum('price')],
            'status' => ['rows' => $projects->values(), 'total' => $projects->count()],
            'late' => ['rows' => $projects->filter(fn ($p) => $p->is_late)->values(), 'total' => $projects->filter(fn ($p) => $p->is_late)->count()],
            'agent' => ['rows' => $this->agentReport($projects, $request), 'total' => $projects->whereIn('status', ['Approved', 'Ongoing', 'Completed'])->sum('price')],
            default => ['rows' => [], 'total' => 0],
        });
    }

    public function export(Request $request)
    {
        $type = $request->string('type', 'status')->toString();
        $projects = $this->filtered($request);
        $rows = match ($type) {
            'sales' => $projects->whereIn('status', ['Approved', 'Ongoing', 'Completed'])->map(fn ($p) => [
                'Project' => $p->name, 'Client' => $p->client, 'Size' => $p->size, 'Price' => $p->price,
                'Status' => $p->status, 'Date Approved' => $p->date_approved?->toDateString(), 'Agent' => $p->agent->name,
            ]),
            'late' => $projects->filter(fn ($p) => $p->is_late)->map(fn ($p) => [
                'Project' => $p->name, 'Deadline' => $p->deadline?->toDateString(),
                'Days Late' => $p->days_late,
                'Progress' => $p->progress, 'Agent' => $p->agent->name,
            ]),
            'agent' => collect($this->agentReport($projects, $request))->map(fn ($row) => $row),
            default => $projects->map(fn ($p) => [
                'Project' => $p->name, 'Status' => $p->status, 'Progress' => $p->progress,
                'Start Date' => $p->start_date?->toDateString(), 'Deadline' => $p->deadline?->toDateString(),
                'Duration' => $p->duration,
            ]),
        };
        if ($type === 'sales') {
            $rows->push([
                'Project' => 'TOTAL SALES',
                'Client' => '',
                'Size' => '',
                'Price' => $projects->whereIn('status', ['Approved', 'Ongoing', 'Completed'])->sum('price'),
                'Status' => '',
                'Date Approved' => '',
                'Agent' => '',
            ]);
        }

        $response = new StreamedResponse(function () use ($rows) {
            $output = fopen('php://output', 'w');
            if ($rows->isNotEmpty()) {
                fputcsv($output, array_keys($rows->first()));
            }
            foreach ($rows as $row) {
                fputcsv($output, array_values($row));
            }
            fclose($output);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$type.'-report.csv"');

        return $response;
    }

    private function filtered(Request $request)
    {
        $user = $request->user();
        $query = Project::with('agent');
        if (! $user->isManager()) {
            $query->where('agent_id', $user->id);
        }

        $from = $request->string('from')->toString();
        $to = $request->string('to')->toString();
        $query->inReportDateRange($from ?: null, $to ?: null);
        if ($size = $request->string('size')->toString()) {
            $query->where(function ($q) use ($size) {
                if ($size === 'Small') {
                    $q->where('price', '<', 100000);
                }
                if ($size === 'Medium') {
                    $q->where('price', '>=', 100000)->where('price', '<', 500000);
                }
                if ($size === 'Large') {
                    $q->where('price', '>=', 500000);
                }
            });
        }
        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }
        if ($agent = $request->integer('agent')) {
            $query->where('agent_id', $agent);
        }

        return $query->get();
    }

    private function agentReport($projects, Request $request)
    {
        $agents = User::where('role', 'agent');
        if (! $request->user()->isManager()) {
            $agents->whereKey($request->user()->id);
        } elseif ($agentId = $request->integer('agent')) {
            $agents->whereKey($agentId);
        }

        return $agents->orderBy('name')->get()->map(function ($agent) use ($projects) {
            $items = $projects->where('agent_id', $agent->id);
            $approved = $items->whereIn('status', ['Approved', 'Ongoing', 'Completed']);
            $rejected = $items->where('status', 'Rejected');
            $late = $items->filter(fn ($p) => $p->is_late)->count();
            $denominator = $approved->count() + $rejected->count();

            return [
                'agent' => $agent->name,
                'sales_count' => $approved->count(),
                'total_sales' => $approved->sum('price'),
                'win_rate' => $denominator ? round(($approved->count() / $denominator) * 100, 2) : 0,
                'late_projects' => $late,
            ];
        })->values();
    }
}
