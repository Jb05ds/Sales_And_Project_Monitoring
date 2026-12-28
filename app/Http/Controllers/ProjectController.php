<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectHistory;
use App\Models\User;
use App\Models\MonthlyTarget;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    private const STATUSES = ['Inquiry', 'For approval', 'Approved', 'Ongoing', 'Completed', 'Rejected'];

    public function index(Request $request)
    {
        $user = $request->user();
        $query = Project::with('agent')->latest();
        if (!$user->isManager()) $query->where('agent_id', $user->id);

        if ($search = $request->string('search')->toString()) {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('client', 'like', "%{$search}%"));
        }
        if ($size = $request->string('size')->toString()) {
            $query->where(function ($q) use ($size) {
                if ($size === 'Small') $q->where('price', '<', 100000);
                if ($size === 'Medium') $q->where('price', '>=', 100000)->where('price', '<', 500000);
                if ($size === 'Large') $q->where('price', '>=', 500000);
            });
        }
        if ($status = $request->string('status')->toString()) $query->where('status', $status);
        if ($agent = $request->integer('agent')) $query->where('agent_id', $agent);
        if ($from = $request->date('from')) $query->whereDate('created_at', '>=', $from);
        if ($to = $request->date('to')) $query->whereDate('created_at', '<=', $to);

        return response()->json([
            'projects' => $query->paginate(20),
            'agents' => $user->isManager() ? User::where('role', 'agent')->get(['id', 'name']) : [],
        ]);
    }

    public function show(Request $request, Project $project)
    {
        $this->authorizeProject($request, $project);
        $project->load(['agent', 'histories.user']);
        return response()->json(['project' => $project]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'client' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'price' => ['required', 'numeric', 'gt:0'],
            'status' => ['sometimes', Rule::in(['Inquiry', 'For approval'])],
            'start_date' => ['nullable', 'date'],
            'deadline' => ['nullable', 'date', 'after_or_equal:start_date'],
            'remarks' => ['nullable', 'string'],
        ]);
        $data['agent_id'] = $request->user()->id;
        $data['status'] = $data['status'] ?? 'Inquiry';
        $data['progress'] = 0;
        $project = Project::create($data);
        $this->recordHistory($project, 'status', null, $project->status, $request->user()->id);
        return response()->json(['project' => $project->load('agent')], 201);
    }

    public function update(Request $request, Project $project)
    {
        $this->authorizeProject($request, $project);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'client' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'price' => ['required', 'numeric', 'gt:0'],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'start_date' => ['nullable', 'date'],
            'deadline' => ['nullable', 'date', 'after_or_equal:start_date'],
            'progress' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'agent_id' => ['sometimes', 'integer', 'exists:users,id'],
            'remarks' => ['nullable', 'string'],
        ]);

        if (!$request->user()->isManager()) {
            unset($data['agent_id']);
            if (isset($data['status']) && !isset($data['progress'])
                && in_array($data['status'], ['Approved', 'Rejected'], true)) {
                return response()->json(['message' => 'Agents cannot approve or reject projects.'], 422);
            }
        }
        if (isset($data['progress'])) {
            if (!in_array($project->status, ['Approved', 'Ongoing', 'Completed'], true)) {
                return response()->json(['message' => 'Progress can only change after approval.'], 422);
            }
            $data['status'] = $data['progress'] == 100 ? 'Completed' : ($data['progress'] > 0 ? 'Ongoing' : 'Approved');
        }
        if (isset($data['status']) && in_array($data['status'], ['Ongoing', 'Completed'], true)
            && !in_array($project->status, ['Approved', 'Ongoing', 'Completed'], true)) {
            return response()->json(['message' => 'Work cannot start before approval.'], 422);
        }

        $old = $project->only(array_keys($data));
        $project->fill($data);
        $project->save();
        foreach ($data as $field => $newValue) {
            $oldValue = $old[$field] ?? null;
            if ((string) $oldValue !== (string) $newValue) {
                $this->recordHistory($project, $field, $oldValue, $newValue, $request->user()->id);
            }
        }
        return response()->json(['project' => $project->fresh(['agent', 'histories.user'])]);
    }

    public function approve(Request $request, Project $project)
    {
        $this->requireManager($request);
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'deadline' => ['required', 'date', 'after_or_equal:start_date'],
        ]);
        $approvalDate = Carbon::today();
        if (Carbon::parse($data['start_date'])->lt($approvalDate)) {
            return response()->json(['message' => 'Start date cannot be earlier than the approval date.'], 422);
        }
        $oldStatus = $project->status;
        $project->update([
            'status' => 'Approved',
            'date_approved' => $approvalDate->toDateString(),
            'start_date' => $data['start_date'],
            'deadline' => $data['deadline'],
            'progress' => 0,
        ]);
        $this->recordHistory($project, 'status', $oldStatus, 'Approved', $request->user()->id);
        $this->recordHistory($project, 'date_approved', null, $approvalDate->toDateString(), $request->user()->id);
        return response()->json(['project' => $project->fresh(['agent', 'histories.user'])]);
    }

    public function reject(Request $request, Project $project)
    {
        $this->requireManager($request);
        $data = $request->validate(['remarks' => ['required', 'string']]);
        $oldStatus = $project->status;
        $project->update(['status' => 'Rejected', 'remarks' => $data['remarks']]);
        $this->recordHistory($project, 'status', $oldStatus, 'Rejected', $request->user()->id);
        return response()->json(['project' => $project->fresh(['agent', 'histories.user'])]);
    }

    public function dashboard(Request $request)
    {
        $user = $request->user();
        $query = $user->isManager() ? Project::query() : Project::where('agent_id', $user->id);
        $month = Carbon::today()->format('Y-m');
        $totalSales = (clone $query)->whereIn('status', ['Approved', 'Ongoing', 'Completed'])->sum('price');
        $monthSales = (clone $query)->whereIn('status', ['Approved', 'Ongoing', 'Completed'])
            ->whereYear('date_approved', substr($month, 0, 4))
            ->whereMonth('date_approved', substr($month, 5, 2))->sum('price');
        $late = (clone $query)->whereIn('status', ['Approved', 'Ongoing'])
            ->whereNotNull('deadline')->whereDate('deadline', '<', Carbon::today())->count();
        $target = \App\Models\MonthlyTarget::where('month', $month)->value('target_amount');
        return response()->json([
            'total_sales' => (float) $totalSales,
            'sales_this_month' => (float) $monthSales,
            'late_projects' => $late,
            'target' => (float) ($target ?? 0),
            'target_percent' => $target ? round(($monthSales / $target) * 100, 2) : 0,
        ]);
    }

    public function updateTarget(Request $request)
    {
        $this->requireManager($request);
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'target_amount' => ['required', 'numeric', 'min:0'],
        ]);
        $target = MonthlyTarget::updateOrCreate(
            ['month' => $data['month']],
            ['target_amount' => $data['target_amount']]
        );
        return response()->json(['target' => $target]);
    }

    private function authorizeProject(Request $request, Project $project): void
    {
        if (!$request->user()->isManager() && $project->agent_id !== $request->user()->id) abort(403);
    }

    private function requireManager(Request $request): void
    {
        if (!$request->user()->isManager()) abort(403);
    }

    private function recordHistory(Project $project, string $field, $oldValue, $newValue, int $userId): void
    {
        ProjectHistory::create([
            'project_id' => $project->id,
            'field' => $field,
            'old_value' => $oldValue === null ? null : (string) $oldValue,
            'new_value' => $newValue === null ? null : (string) $newValue,
            'changed_at' => now(),
            'user_id' => $userId,
        ]);
    }
}
