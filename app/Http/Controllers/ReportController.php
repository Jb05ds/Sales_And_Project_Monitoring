<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    private const EXPORT_COLUMNS = [
        'sales' => ['Project', 'Client', 'Size', 'Price', 'Status', 'Date Approved', 'Agent'],
        'status' => ['Project', 'Status', 'Progress', 'Start Date', 'Deadline', 'Duration'],
        'late' => ['Project', 'Deadline', 'Days Late', 'Progress', 'Agent'],
        'agent' => ['Agent', 'Sales', 'Total Sales', 'Win Rate (%)', 'Late Projects'],
    ];

    private const NUMERIC_COLUMNS = [
        'Price', 'Progress', 'Duration', 'Days Late', 'Sales', 'Total Sales', 'Win Rate (%)', 'Late Projects',
    ];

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
        $validated = $request->validate([
            'type' => ['sometimes', Rule::in(array_keys(self::EXPORT_COLUMNS))],
            'format' => ['sometimes', Rule::in(['csv', 'xlsx'])],
        ]);
        $type = $validated['type'] ?? 'status';
        $format = $validated['format'] ?? 'csv';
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
            'agent' => collect($this->agentReport($projects, $request))->map(fn ($row) => [
                'Agent' => $row['agent'],
                'Sales' => $row['sales_count'],
                'Total Sales' => $row['total_sales'],
                'Win Rate (%)' => $row['win_rate'],
                'Late Projects' => $row['late_projects'],
            ]),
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

        if ($format === 'xlsx') {
            return $this->downloadXlsx($type, $rows);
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

    private function downloadXlsx(string $type, $rows)
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $headers = self::EXPORT_COLUMNS[$type];
        $lastColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));

        foreach ($headers as $index => $header) {
            $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValueExplicit($column.'1', $header, DataType::TYPE_STRING);
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true);
        $sheet->setAutoFilter('A1:'.$lastColumn.'1');
        $sheet->freezePane('A2');

        foreach ($rows->values() as $rowIndex => $row) {
            foreach (array_values($row) as $columnIndex => $value) {
                $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1);
                $cell = $column.($rowIndex + 2);
                $header = $headers[$columnIndex];
                if (in_array($header, self::NUMERIC_COLUMNS, true) && is_numeric($value)) {
                    $sheet->setCellValue($cell, (float) $value);
                } else {
                    $sheet->setCellValueExplicit($cell, (string) ($value ?? ''), DataType::TYPE_STRING);
                }
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'project-report-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary report file.');
        }

        try {
            (new Xlsx($spreadsheet))->save($path);
        } catch (Throwable $exception) {
            if (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('Unable to clean up a failed report export.', 0, $exception);
            }

            throw $exception;
        }

        $spreadsheet->disconnectWorksheets();

        return response()->download($path, $type.'-report.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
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
                'agent_id' => $agent->id,
                'agent' => $agent->name,
                'sales_count' => $approved->count(),
                'total_sales' => $approved->sum('price'),
                'win_rate' => $denominator ? round(($approved->count() / $denominator) * 100, 2) : 0,
                'late_projects' => $late,
            ];
        })->values();
    }
}
