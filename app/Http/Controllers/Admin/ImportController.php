<?php

namespace App\Http\Controllers\Admin;

use App\Models\ImportJob;
use App\Services\ImportService;
use App\Services\StoreContext;
use Illuminate\Http\Request;

class ImportController
{
    public function __construct(
        private StoreContext $storeContext,
        private ImportService $imports
    ) {}

    public function template()
    {
        $csv = $this->imports->generateTemplate();

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="import-template.csv"',
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'data_file' => 'required|file|max:10240',
            'image_archive' => 'nullable|file|max:51200',
        ]);

        $file = $request->file('data_file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['csv', 'txt', 'xlsx'], true)) {
            return response()->json(['message' => 'Le fichier doit être un CSV, TXT ou XLSX.'], 422);
        }

        $store = $this->storeContext->get();

        $dataPath = $file->store('imports', 'local');
        $zipPath = $request->hasFile('image_archive')
            ? $request->file('image_archive')->store('imports', 'local')
            : null;

        $adminId = null;
        try { $adminId = auth()->id(); } catch (\Throwable $e) {}

        $job = ImportJob::create([
            'store_id' => $store->id,
            'uploaded_by_admin_id' => $adminId,
            'data_file_path' => $dataPath,
            'image_archive_path' => $zipPath,
            'status' => ImportJob::STATUS_UPLOADED,
        ]);

        $rows = $this->parseCsv(\Illuminate\Support\Facades\Storage::disk('local')->path($dataPath));
        $job = $this->imports->validateJob($job, $rows);

        return response()->json($job->load('rows'), 201);
    }

    private function parseCsv(string $absolutePath): array
    {
        $handle = fopen($absolutePath, 'r');
        if (!$handle) {
            return [];
        }
        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);
            return [];
        }
        $header = array_map(fn ($h) => trim((string) $h), $header);
        $rows = [];
        while (($data = fgetcsv($handle)) !== false) {
            if (count(array_filter($data, fn ($v) => $v !== null && $v !== '')) === 0) {
                continue;
            }
            $row = [];
            foreach ($header as $i => $key) {
                $row[$key] = $data[$i] ?? null;
            }
            $rows[] = $row;
        }
        fclose($handle);
        return $rows;
    }

    public function show(ImportJob $job)
    {
        if ($job->store_id !== $this->storeContext->get()->id) {
            abort(404);
        }

        return response()->json($job->load('rows'));
    }

    public function preview(ImportJob $job)
    {
        if ($job->store_id !== $this->storeContext->get()->id) {
            abort(404);
        }

        return response()->json([
            'total' => $job->total_rows,
            'valid' => $job->valid_rows,
            'invalid' => $job->invalid_rows,
            'rows' => $job->rows,
        ]);
    }

    public function confirm(ImportJob $job)
    {
        try {
            $job = $this->imports->confirm($job);

            // Process immediately so import works without a queue worker.
            (new \App\Jobs\ProcessImportJob($job))->handle();

            return response()->json($job->fresh('rows'));
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ], 500);
        }
    }
}
