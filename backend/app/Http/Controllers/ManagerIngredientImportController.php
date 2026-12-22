<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Ingredient;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ManagerIngredientImportController extends Controller
{
    public function export(Request $request)
    {
        $this->manager($request);
        $ingredients = Ingredient::query()->orderBy('code')->get(['code', 'name', 'unit']);

        return response()->streamDownload(function () use ($ingredients): void {
            $stream = fopen('php://output', 'wb');
            if ($stream === false) {
                throw new \RuntimeException('The ingredient export stream could not be opened.');
            }
            fputcsv($stream, ['ingredient_code', 'ingredient_name', 'unit'], ',', '"', '');
            foreach ($ingredients as $ingredient) {
                fputcsv($stream, [$ingredient->code, $ingredient->name, $ingredient->unit], ',', '"', '');
            }
            fclose($stream);
        }, 'ingredients-import.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function import(Request $request): JsonResponse
    {
        $this->manager($request);
        $request->validate(['file' => ['required', 'file', 'max:10240']]);
        $path = $request->file('file')?->getRealPath();
        $result = ['rows_seen' => 0, 'created' => 0, 'skipped' => 0, 'issues' => []];
        if (! is_string($path) || ! is_readable($path) || ($stream = fopen($path, 'rb')) === false) {
            return response()->json(['message' => 'The ingredient CSV could not be read.', 'import' => [
                ...$result,
                'issues' => [['row' => 0, 'message' => 'The uploaded file could not be read.']],
            ]]);
        }

        $firstLine = fgets($stream);
        $delimiter = is_string($firstLine) && substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        rewind($stream);
        $headers = fgetcsv($stream, 0, $delimiter, '"', '');
        $headerMap = [];
        foreach (is_array($headers) ? $headers : [] as $index => $header) {
            $name = strtolower(trim((string) $header));
            $name = preg_replace('/^\xEF\xBB\xBF/', '', $name) ?? $name;
            $name = str_replace([' ', '-'], '_', $name);
            if ($name !== '' && ! isset($headerMap[$name])) {
                $headerMap[$name] = $index;
            }
        }
        if (! isset($headerMap['code']) && isset($headerMap['ingredient_code'])) {
            $headerMap['code'] = $headerMap['ingredient_code'];
        }
        if (! isset($headerMap['name']) && isset($headerMap['ingredient_name'])) {
            $headerMap['name'] = $headerMap['ingredient_name'];
        }
        $missing = array_values(array_diff(['code', 'name', 'unit'], array_keys($headerMap)));
        if ($missing !== []) {
            fclose($stream);
            $result['issues'][] = ['row' => 1, 'message' => 'Missing columns: '.implode(', ', $missing).'.'];

            return response()->json(['message' => 'The ingredient CSV was checked without importing rows.', 'import' => $result]);
        }

        $rowNumber = 1;
        $seenCodes = [];
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $rowNumber++;
            if (! is_array($row) || count(array_filter($row, fn (mixed $value): bool => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $result['rows_seen']++;
            $code = strtoupper(trim((string) ($row[$headerMap['code']] ?? '')));
            $name = trim((string) ($row[$headerMap['name']] ?? ''));
            $unit = trim((string) ($row[$headerMap['unit']] ?? ''));
            $issue = null;
            if ($code === '' || mb_strlen($code) > 64 || preg_match('/\A[A-Z0-9]+(?:-[A-Z0-9]+)*\z/', $code) !== 1) {
                $issue = 'Code is required and may contain letters, numbers, and hyphens.';
            } elseif ($name === '' || mb_strlen($name) > 150) {
                $issue = 'Name is required and must be 150 characters or fewer.';
            } elseif ($unit === '' || mb_strlen($unit) > 32) {
                $issue = 'Unit is required and must be 32 characters or fewer.';
            } elseif (isset($seenCodes[$code])) {
                $issue = 'Duplicate code in this CSV.';
            } elseif (Ingredient::query()->where('code', $code)->exists()) {
                $issue = 'Code already exists; existing stock and recipes were left unchanged.';
            }

            if ($issue === null) {
                try {
                    Ingredient::query()->create(['code' => $code, 'name' => $name, 'unit' => $unit, 'is_active' => true]);
                    $result['created']++;
                    $seenCodes[$code] = true;

                    continue;
                } catch (QueryException) {
                    $issue = 'Code already exists; existing stock and recipes were left unchanged.';
                }
            }
            $result['skipped']++;
            if (count($result['issues']) < 100) {
                $result['issues'][] = ['row' => $rowNumber, 'message' => $issue];
            }
        }
        fclose($stream);
        if ($result['rows_seen'] === 0) {
            $result['issues'][] = ['row' => 1, 'message' => 'Add ingredient rows below the code, name, and unit header.'];
        }

        return response()->json(['message' => 'Ingredient CSV import completed. Invalid and duplicate rows were skipped.', 'import' => $result]);
    }

    private function manager(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless($employee instanceof Employee && $employee->terminated_at === null && $employee->hasRole('manager'), 403);

        return $employee;
    }
}
