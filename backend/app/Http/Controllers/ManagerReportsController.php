<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\ManagerReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ManagerReportsController extends Controller
{
    public function __construct(
        private readonly ManagerReportService $reports,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->manager($request);
        $range = $this->dateRange($request);

        return response()->json([
            'date_range' => [
                'from' => $range['from'],
                'to' => $range['to'],
                'timezone' => 'Asia/Manila',
            ],
            'reports' => $this->reports->dashboard($range['start_utc'], $range['end_utc']),
        ]);
    }

    public function export(Request $request): Response|StreamedResponse
    {
        $this->manager($request);
        $filters = $request->validate([
            'report' => ['required', Rule::in(array_keys($this->reports->reportNames()))],
            'format' => ['required', Rule::in(['csv', 'pdf'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $range = $this->dateRange($request);
        $report = $filters['report'];
        $filename = $report.'-'.$range['from'].'-'.$range['to'];
        $rows = $this->reports->rows($report, $range['start_utc'], $range['end_utc']);
        $productRows = $report === 'sales'
            ? $this->reports->rows('products', $range['start_utc'], $range['end_utc'])
            : null;

        if ($filters['format'] === 'csv') {
            $headers = $this->reports->headers($report);

            return response()->streamDownload(function () use ($rows, $headers, $range, $productRows): void {
                $stream = fopen('php://output', 'wb');
                if (! is_resource($stream)) {
                    throw new \RuntimeException('The report CSV stream could not be opened.');
                }

                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, ['Business date range (Asia/Manila)', $range['from'], $range['to']], ',', '"', '');
                fputcsv($stream, $headers, ',', '"', '');

                $records = $rows instanceof Builder ? $rows->cursor() : $rows;
                foreach ($records as $record) {
                    $values = array_map(
                        fn (mixed $value): mixed => $this->safeCsvValue($value),
                        array_values((array) $record),
                    );
                    fputcsv($stream, $values, ',', '"', '');
                }

                if ($productRows !== null) {
                    $productHeaders = $this->reports->headers('products');
                    fputcsv($stream, [], ',', '"', '');
                    fputcsv($stream, ['Products'], ',', '"', '');
                    fputcsv($stream, $productHeaders, ',', '"', '');

                    $productRecords = $productRows instanceof Builder ? $productRows->cursor() : $productRows;
                    foreach ($productRecords as $record) {
                        $values = array_map(
                            fn (mixed $value): mixed => $this->safeCsvValue($value),
                            array_values((array) $record),
                        );
                        fputcsv($stream, $values, ',', '"', '');
                    }
                }

                fclose($stream);
            }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $previewRows = $rows instanceof Builder
            ? (clone $rows)->limit(100)->get()
            : $rows->take(100);

        return Pdf::loadView('reports.manager', [
            'title' => $this->reports->reportNames()[$report],
            'dateRange' => $range,
            'headers' => $this->reports->headers($report),
            'rows' => $previewRows,
        ])->setPaper('a4', 'landscape')->download($filename.'.pdf');
    }

    private function dateRange(Request $request): array
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
        $from = $filters['from'] ?? $today->startOfMonth()->format('Y-m-d');
        $to = $filters['to'] ?? $today->format('Y-m-d');
        $fromLocal = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'Asia/Manila');
        $toLocal = CarbonImmutable::createFromFormat('!Y-m-d', $to, 'Asia/Manila');

        if ($fromLocal->greaterThan($toLocal)) {
            throw ValidationException::withMessages([
                'to' => 'The end date must be on or after the start date.',
            ]);
        }

        return [
            'from' => $from,
            'to' => $to,
            'start_utc' => $fromLocal->startOfDay()->utc(),
            'end_utc' => $toLocal->endOfDay()->utc(),
        ];
    }

    private function safeCsvValue(mixed $value): mixed
    {
        if (is_string($value)
            && ! is_numeric($value)
            && preg_match('/^[\t\r ]*[=+\-@]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }

    private function manager(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee !== null
                && $employee->terminated_at === null
                && $employee->hasRole('manager'),
            403,
            'An active Manager account is required.',
        );

        return $employee;
    }
}
