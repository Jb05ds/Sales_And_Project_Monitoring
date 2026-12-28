<?php

namespace App\Http\Controllers;

use App\Models\MonthlyTarget;
use App\Models\Project;
use App\Models\ProjectHistory;
use App\Models\User;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    private const STATUSES = ['Inquiry', 'For approval', 'Approved', 'Ongoing', 'Completed', 'Rejected'];

    public function index(Request $request)
    {
        $user = $request->user();
        $query = Project::with('agent')->latest();
        if (! $user->isManager()) {
            $query->where('agent_id', $user->id);
        }

        if ($search = $request->string('search')->toString()) {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('client', 'like', "%{$search}%"));
        }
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
        $from = $request->string('from')->toString();
        $to = $request->string('to')->toString();
        $query->inReportDateRange($from ?: null, $to ?: null);
        if ($request->boolean('sales_only')) {
            $query->whereIn('status', ['Approved', 'Ongoing', 'Completed']);
        }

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
        $manager = $request->user()->isManager();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'client' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'price' => ['required', 'numeric', 'gt:0'],
            'status' => ['sometimes', Rule::in(['Inquiry', 'For approval'])],
            'agent_id' => [$manager ? 'required' : 'prohibited', 'integer', Rule::exists('users', 'id')->where('role', 'agent')],
            'start_date' => ['nullable', 'date'],
            'deadline' => ['nullable', 'date', 'after_or_equal:start_date'],
            'remarks' => ['nullable', 'string'],
        ]);
        $data['agent_id'] = $manager ? $data['agent_id'] : $request->user()->id;
        $data['status'] = $data['status'] ?? 'Inquiry';
        $data['progress'] = 0;
        $project = DB::transaction(function () use ($data, $request) {
            $project = Project::create($data);
            $this->recordHistory($project, 'status', null, $project->status, $request->user()->id);

            return $project;
        });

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
            'agent_id' => ['sometimes', 'integer', Rule::exists('users', 'id')->where('role', 'agent')],
            'remarks' => ['nullable', 'string'],
        ]);

        $manager = $request->user()->isManager();
        if (! $manager) {
            if (isset($data['agent_id'])) {
                return response()->json(['message' => 'Only managers may reassign projects.'], 403);
            }
            if (isset($data['status']) && $data['status'] !== $project->status) {
                $mayChangeSubmissionStatus = in_array($project->status, ['Inquiry', 'For approval'], true)
                    && in_array($data['status'], ['Inquiry', 'For approval'], true);
                if (! $mayChangeSubmissionStatus) {
                    return response()->json(['message' => 'Only managers can approve or reject projects; progress determines approved project status.'], 422);
                }
            }
        } elseif (isset($data['status']) && $data['status'] !== $project->status) {
            return response()->json(['message' => 'Use the approval or rejection action to change project status.'], 422);
        }

        if (isset($data['progress'])) {
            if (! in_array($project->status, ['Approved', 'Ongoing', 'Completed'], true)) {
                return response()->json(['message' => 'Progress can only change after approval.'], 422);
            }
            $data['status'] = $data['progress'] == 100 ? 'Completed' : ($data['progress'] > 0 ? 'Ongoing' : 'Approved');
        }

        if (in_array($project->status, ['Rejected'], true) && isset($data['progress'])) {
            return response()->json(['message' => 'Rejected projects cannot start work.'], 422);
        }
        if (array_key_exists('start_date', $data) || array_key_exists('deadline', $data)) {
            $startDate = array_key_exists('start_date', $data)
                ? $data['start_date']
                : $project->start_date?->toDateString();
            $deadline = array_key_exists('deadline', $data)
                ? $data['deadline']
                : $project->deadline?->toDateString();
            $datesChanged = $startDate !== $project->start_date?->toDateString()
                || $deadline !== $project->deadline?->toDateString();

            if ($datesChanged && $project->date_approved && (! $startDate || ! $deadline)) {
                return response()->json(['message' => 'Approved projects must have both a start date and deadline.'], 422);
            }
            if ($datesChanged && $startDate && $deadline && Carbon::parse($deadline)->lt($startDate)) {
                return response()->json(['message' => 'Deadline cannot be earlier than the start date.'], 422);
            }
            if ($datesChanged && $project->date_approved && Carbon::parse($startDate)->lt($project->date_approved)) {
                return response()->json(['message' => 'Start date cannot be earlier than the approval date.'], 422);
            }
        }
        if ($project->status === 'Rejected' && array_key_exists('remarks', $data)
            && trim((string) $data['remarks']) === '') {
            return response()->json(['message' => 'Remarks are required for rejected projects.'], 422);
        }

        $old = $project->only(array_keys($data));
        $project = DB::transaction(function () use ($project, $data, $old, $request) {
            $project->fill($data);
            $project->save();
            foreach ($data as $field => $newValue) {
                $oldValue = $old[$field] ?? null;
                if ((string) $oldValue !== (string) $newValue) {
                    $this->recordHistory($project, $field, $oldValue, $newValue, $request->user()->id);
                }
            }

            return $project;
        });

        return response()->json(['project' => $project->fresh(['agent', 'histories.user'])]);
    }

    public function approve(Request $request, Project $project)
    {
        $this->requireManager($request);
        if ($project->status !== 'For approval') {
            return response()->json(['message' => 'Only projects awaiting approval can be approved.'], 422);
        }
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'deadline' => ['required', 'date', 'after_or_equal:start_date'],
        ]);
        $approvalDate = Carbon::today();
        if (Carbon::parse($data['start_date'])->lt($approvalDate)) {
            return response()->json(['message' => 'Start date cannot be earlier than the approval date.'], 422);
        }
        $previousValues = $project->only(['status', 'date_approved', 'start_date', 'deadline']);
        DB::transaction(function () use ($project, $data, $approvalDate, $request, $previousValues) {
            $project->update([
                'status' => 'Approved',
                'date_approved' => $approvalDate->toDateString(),
                'start_date' => $data['start_date'],
                'deadline' => $data['deadline'],
                'progress' => 0,
            ]);
            $this->recordHistory($project, 'status', $previousValues['status'], 'Approved', $request->user()->id);
            $this->recordHistory($project, 'date_approved', $previousValues['date_approved'], $approvalDate->toDateString(), $request->user()->id);
            $this->recordHistory($project, 'start_date', $previousValues['start_date'], $data['start_date'], $request->user()->id);
            $this->recordHistory($project, 'deadline', $previousValues['deadline'], $data['deadline'], $request->user()->id);
        });

        return response()->json(['project' => $project->fresh(['agent', 'histories.user'])]);
    }

    public function reject(Request $request, Project $project)
    {
        $this->requireManager($request);
        if ($project->status !== 'For approval') {
            return response()->json(['message' => 'Only projects awaiting approval can be rejected.'], 422);
        }
        $data = $request->validate(['remarks' => ['required', 'string']]);
        $previousRemarks = $project->remarks;
        DB::transaction(function () use ($project, $data, $request, $previousRemarks) {
            $project->update(['status' => 'Rejected', 'remarks' => $data['remarks']]);
            $this->recordHistory($project, 'status', 'For approval', 'Rejected', $request->user()->id);
            $this->recordHistory($project, 'remarks', $previousRemarks, $data['remarks'], $request->user()->id);
        });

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
        $target = MonthlyTarget::where('month', $month)->value('target_amount');
        $pendingApprovals = $user->isManager()
            ? Project::with('agent')->where('status', 'For approval')->oldest()->take(5)->get()
            : collect();
        $pendingApprovalsCount = $user->isManager()
            ? Project::where('status', 'For approval')->count()
            : 0;

        return response()->json([
            'today' => Carbon::today()->toDateString(),
            'total_sales' => (float) $totalSales,
            'sales_this_month' => (float) $monthSales,
            'late_projects' => $late,
            'target' => (float) ($target ?? 0),
            'target_percent' => $target ? round(($monthSales / $target) * 100, 2) : 0,
            'pending_approvals' => $pendingApprovals,
            'pending_approvals_count' => $pendingApprovalsCount,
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
        if (! $request->user()->isManager() && $project->agent_id !== $request->user()->id) {
            abort(403);
        }
    }

    private function requireManager(Request $request): void
    {
        if (! $request->user()->isManager()) {
            abort(403);
        }
    }

    private function recordHistory(Project $project, string $field, $oldValue, $newValue, int $userId): void
    {
        ProjectHistory::create([
            'project_id' => $project->id,
            'field' => $field,
            'old_value' => $this->historyValue($oldValue),
            'new_value' => $this->historyValue($newValue),
            'changed_at' => now(),
            'user_id' => $userId,
        ]);
    }

    private function historyValue($value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value instanceof DateTimeInterface
            ? $value->format('Y-m-d')
            : (string) $value;
    }
}
