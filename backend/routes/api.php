<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AvailabilityController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ConceptController;
use App\Http\Controllers\Api\CommitmentController;
use App\Http\Controllers\Api\CommitmentProjectionController;
use App\Http\Controllers\Api\ExpenseLevelController;
use App\Http\Controllers\Api\FundStateController;
use App\Http\Controllers\Api\FxHistoryController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\IncomeCollectionController;
use App\Http\Controllers\Api\IncomeProjectionController;
use App\Http\Controllers\Api\InflationController;
use App\Http\Controllers\Api\KindRuleController;
use App\Http\Controllers\Api\SpendingReportController;
use App\Http\Controllers\Api\SavingsController;
use App\Http\Controllers\Api\StatementController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\SuggestionController;
use App\Http\Middleware\RestrictToLocalhost;
use Illuminate\Support\Facades\Route;

// Prefijo /api/v1 (ver bootstrap/app.php).
Route::middleware(RestrictToLocalhost::class)->group(function () {
    // Estado del fondo de emergencia (ajustes, aportes, saldos) con control de revisión.
    Route::get('fund/state', [FundStateController::class, 'show']);
    Route::put('fund/state', [FundStateController::class, 'update']);

    Route::get('accounts', [AccountController::class, 'index']);
    Route::post('accounts', [AccountController::class, 'store']);
    Route::patch('accounts/{account}', [AccountController::class, 'update']);
    Route::put('accounts/{account}', [AccountController::class, 'rename']);

    Route::get('categories', [CategoryController::class, 'index']);
    Route::post('categories', [CategoryController::class, 'store']);
    Route::put('categories/{category}', [CategoryController::class, 'update']);
    Route::delete('categories/{category}', [CategoryController::class, 'destroy']);
    Route::post('categories/{category}/merge', [CategoryController::class, 'merge']);

    // Movimientos del ledger: consulta con filtros y alta/edición/baja manual.
    Route::get('transactions', [TransactionController::class, 'index']);
    Route::post('transactions', [TransactionController::class, 'store']);
    Route::put('transactions/{transaction}', [TransactionController::class, 'update']);
    Route::delete('transactions/{transaction}', [TransactionController::class, 'destroy']);

    // PUT y no POST: marcar dos veces lo mismo es idempotente (crea o actualiza la misma regla).
    Route::put('kind-rules', [KindRuleController::class, 'upsert']);
    Route::delete('kind-rules/{kindRule}', [KindRuleController::class, 'destroy']);

    Route::get('classification/suggestions', [SuggestionController::class, 'index']);
    Route::get('classification/concepts', [ConceptController::class, 'index']);
    Route::get('classification/levels', [ExpenseLevelController::class, 'index']);

    // Inflación por categoría: tendencia propia + tasas fijadas a mano + proyección.
    Route::get('inflation/rates', [InflationController::class, 'rates']);
    Route::put('inflation/overrides', [InflationController::class, 'upsert']);
    Route::delete('inflation/overrides', [InflationController::class, 'destroy']);
    Route::get('inflation/projection', [InflationController::class, 'projection']);

    // "Disponible" del mes y cotización USD→ARS.
    Route::get('availability/history', [AvailabilityController::class, 'history']);
    Route::get('availability', [AvailabilityController::class, 'show']);
    Route::get('fx', [AvailabilityController::class, 'fx']);
    Route::get('fx/conversions', [FxHistoryController::class, 'conversions']);
    Route::put('fx/manual', [AvailabilityController::class, 'setFx']);
    Route::delete('fx/manual', [AvailabilityController::class, 'clearFx']);
    Route::post('fx/refresh', [AvailabilityController::class, 'refreshFx']);

    // Ahorro de mayor riesgo (un solo balde, sin instrumentos).
    Route::get('savings', [SavingsController::class, 'show']);
    Route::post('savings/entries', [SavingsController::class, 'store']);
    Route::delete('savings/entries/{entry}', [SavingsController::class, 'destroy']);

    Route::get('reports/spending', [SpendingReportController::class, 'show']);

    // Resúmenes de tarjeta. "reconciliation" va antes que statements/{statement} por el mismo motivo que "projection".
    Route::get('statements/reconciliation', [StatementController::class, 'reconciliation']);
    Route::get('statements', [StatementController::class, 'index']);
    Route::post('statements', [StatementController::class, 'store']);
    Route::get('statements/{statement}', [StatementController::class, 'show']);
    Route::post('statements/{statement}/confirm', [StatementController::class, 'confirm']);
    Route::delete('statements/{statement}', [StatementController::class, 'destroy']);

    // La proyección va ANTES de commitments/{commitment}: si no, "projection" se interpretaría como un id.
    Route::get('commitments/projection', [CommitmentProjectionController::class, 'show']);
    Route::apiResource('commitments', CommitmentController::class)->except(['show']);

    Route::get('holidays', [HolidayController::class, 'index']);
    Route::get('income/projection', [IncomeProjectionController::class, 'show']);
    Route::get('income/collections', [IncomeCollectionController::class, 'index']);
    Route::put('income/collections/{workMonth}', [IncomeCollectionController::class, 'update']);
});
