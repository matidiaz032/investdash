<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Presenters\StatementPresenter;
use App\Models\CardStatement;
use App\Services\Statements\PaymentReconciliation;
use App\Services\Statements\PdfExtractionException;
use App\Services\Statements\StatementConfirmationService;
use App\Services\Statements\StatementImportService;
use App\Services\Statements\StatementParseException;
use App\Support\MoneyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

class StatementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['status' => ['nullable', 'in:proposed,confirmed'], 'issuer' => ['nullable', 'in:naranja_x,visa,mastercard']]);

        $rows = CardStatement::query()
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($v['issuer'] ?? null, fn ($q, $i) => $q->where('issuer', $i))
            ->orderByDesc('due_on')->get();

        return response()->json(['data' => $rows->map(fn ($s) => StatementPresenter::summary($s))->values(), 'meta' => ['count' => $rows->count()]]);
    }

    public function show(CardStatement $statement): JsonResponse
    {
        return response()->json(['data' => StatementPresenter::detail($statement)]);
    }

    /** Subida de un PDF: se lee, se guarda como PROPUESTA y se descarta el archivo (no se conserva el PDF). */
    public function store(Request $request, StatementImportService $import): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:pdf', 'max:5120']]);
        $file = $request->file('file');

        try {
            $result = $import->importFile($file->getRealPath(), $file->getClientOriginalName());
        } catch (PdfExtractionException|StatementParseException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => StatementPresenter::summary($result->statement),
            'meta' => ['action' => $result->action, 'message' => $result->message],
        ], $result->action === 'created' ? 201 : 200);
    }

    public function confirm(Request $request, CardStatement $statement, StatementConfirmationService $confirm): JsonResponse
    {
        $validated = $request->validate(['force' => ['nullable', 'boolean']]);
        $force = (bool) ($validated['force'] ?? false);

        try {
            $r = $confirm->confirm($statement, $force);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => StatementPresenter::summary($statement->refresh()),
            'meta' => ['linked' => $r['linked_lines'], 'commitments' => ['created' => $r['commitments']['created'], 'existing' => $r['commitments']['existing'], 'warnings' => $r['commitments']['warnings']]],
        ]);
    }

    public function destroy(CardStatement $statement): Response
    {
        $statement->delete();

        return response()->noContent();
    }

    /** Pagos que el banco recibió y no están en Budge (y el resto, para tener el panorama completo). */
    public function reconciliation(PaymentReconciliation $reconciliation): JsonResponse
    {
        $map = fn (array $p) => [
            'issuer' => $p['issuer'],
            'statement_id' => $p['statement_id'],
            'paid_on' => $p['paid_on'],
            'amount' => MoneyPresenter::from($p['amount']),
            'in_ledger' => $p['in_ledger'],
            'negligible' => $p['negligible'],
            'transaction' => $p['transaction'] === null ? null : StatementPresenter::transaction($p['transaction']),
        ];
        $all = $reconciliation->bankPayments();

        return response()->json(['data' => [
            'unrecorded' => array_map($map, $reconciliation->gaps()),
            'payments' => array_map($map, $all),
        ]]);
    }
}
