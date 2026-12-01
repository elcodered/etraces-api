<?php

namespace App\Http\Controllers;

use App\Services\FranchiseReportWorkbook;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $query = $this->query($filters);
        $totals = $this->totals($query);
        $rows = (clone $query)->select('records.*')
            ->orderByDesc('records.created_at')->orderByDesc('records.id')->paginate(25);
        $rows->through(fn (object $row): array => $this->row($row));

        return response()->json([
            'rows' => $rows, 'totals' => $totals,
            'routes' => $this->routes($filters),
            'report_type' => $filters['report_type'] ?? 'franchise',
        ])->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, FranchiseReportWorkbook $workbook): BinaryFileResponse
    {
        $filters = $this->filters($request);
        $query = $this->query($filters);
        $rows = (clone $query)->select('records.*')
            ->orderByDesc('records.created_at')->orderByDesc('records.id')->cursor()->map(fn (object $row): array => $this->row($row));
        $path = $workbook->create($rows, $this->totals($query), $filters);

        return response()->download($path, 'etraces-'.($filters['report_type'] ?? 'franchise').'-report-'.now('Asia/Manila')->format('Ymd-His').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'report_type' => ['nullable', Rule::in(['franchise', 'special_permit', 'inspection'])],
            'route_code' => ['nullable', 'string', 'max:160'],
            'status' => ['nullable', Rule::in(['approved'])],
            'application_type' => ['nullable', Rule::in(['new', 'renewal', 'dropping_substitution'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
    }

    /** @param array<string, mixed> $filters */
    private function query(array $filters): Builder
    {
        $type = $filters['report_type'] ?? 'franchise';
        if ($type === 'inspection') {
            $source = DB::table('inspection_bookings')->where('status', 'inspected')->where('inspection_result', 'pass')
                ->select(['id', 'user_id', 'route_code', 'route_name', 'requesting_party as name', 'created_at as submitted_at', 'completed_at'])
                ->selectRaw("requested_date as created_at, 1 as unit_count, COALESCE(NULLIF(operator, ''), registered_owner) as cooperative_name");
        } else {
            $source = DB::table('franchise_applications as applications')->join('users', 'users.id', '=', 'applications.user_id')
                ->where('applications.status', 'approved')
                ->whereIn('applications.application_type', $type === 'special_permit' ? ['special_permit'] : ['new', 'renewal', 'dropping_substitution'])
                ->when($type === 'franchise' && ! empty($filters['application_type']), fn (Builder $query): Builder => $query->where('applications.application_type', $filters['application_type']))
                ->select(['applications.id', 'applications.user_id', 'applications.created_at', 'applications.created_at as submitted_at', 'applications.completed_at', 'applications.route_name', 'applications.unit_count', 'users.cooperative_name', 'users.name'])
                ->selectRaw('COALESCE(applications.special_permit_route_code, applications.route_code) as route_code');
        }

        return DB::query()->fromSub($source, 'records')
            ->when($filters['date_from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('records.created_at', '>=', $type === 'inspection' ? $date : CarbonImmutable::parse($date, 'Asia/Manila')->startOfDay()->utc()))
            ->when($filters['date_to'] ?? null, fn (Builder $query, string $date): Builder => $query->where('records.created_at', '<', $type === 'inspection' ? CarbonImmutable::parse($date)->addDay()->toDateString() : CarbonImmutable::parse($date, 'Asia/Manila')->addDay()->startOfDay()->utc()))
            ->when($filters['route_code'] ?? null, fn (Builder $query, string $code): Builder => $query->where('records.route_code', $code));
    }

    /** @param array<string, mixed> $filters */
    private function routes(array $filters): Collection
    {
        return match ($filters['report_type'] ?? 'franchise') {
            'special_permit' => DB::table('special_permit_routes')->orderBy('code')->get(['code', 'name']),
            'inspection' => DB::table('inspection_bookings')->where('status', 'inspected')->where('inspection_result', 'pass')->select(['route_code as code', 'route_name as name'])->distinct()->orderBy('route_code')->get(),
            default => DB::table('franchise_routes')->orderBy('code')->get(['code', 'name']),
        };
    }

    /** @return array{applications: int, operational_units: int, cooperatives: int} */
    private function totals(Builder $query): array
    {
        $summary = (clone $query)->selectRaw('COUNT(*) as applications, COALESCE(SUM(records.unit_count), 0) as operational_units, COUNT(DISTINCT records.user_id) as cooperatives')->first();

        return ['applications' => (int) $summary->applications, 'operational_units' => (int) $summary->operational_units, 'cooperatives' => (int) $summary->cooperatives];
    }

    /** @return array<string, mixed> */
    private function row(object $row): array
    {
        $submitted = CarbonImmutable::parse($row->submitted_at, 'UTC')->setTimezone('Asia/Manila');
        $completed = $row->completed_at ? CarbonImmutable::parse($row->completed_at, 'UTC')->setTimezone('Asia/Manila') : null;
        $seconds = $completed && $completed->greaterThanOrEqualTo($submitted) ? (int) $submitted->diffInSeconds($completed) : null;
        $label = $seconds === null ? 'Not recorded' : ($seconds < 60 ? $seconds.' sec' : intdiv($seconds, 86400).'d '.intdiv($seconds % 86400, 3600).'h '.intdiv($seconds % 3600, 60).'m');

        return [
            'id' => (int) $row->id,
            'application_date' => CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone('Asia/Manila')->toDateString(),
            'route' => $row->route_code.' — '.$row->route_name,
            'applicant' => trim($row->cooperative_name ?? '') ?: $row->name,
            'operational_units' => (int) $row->unit_count,
            'submitted_at' => $submitted->toIso8601String(),
            'completed_at' => $completed?->toIso8601String(),
            'turnaround_seconds' => $seconds,
            'turnaround_hours' => $seconds === null ? null : round($seconds / 3600, 2),
            'turnaround' => $label,
        ];
    }
}
