<?php

use Cascadia\StatamicConverse\Http\Controllers\AssistantController;
use Cascadia\StatamicConverse\Http\Controllers\CardArgumentsController;
use Cascadia\StatamicConverse\Http\Controllers\ChangeLogController;
use Cascadia\StatamicConverse\Http\Controllers\DiagnoseController;
use Cascadia\StatamicConverse\Http\Controllers\LinkedAccountsController;
use Cascadia\StatamicConverse\Http\Controllers\UsageController;
use Illuminate\Support\Facades\Route;

Route::get('converse', [AssistantController::class, 'show'])->name('converse.assistant');
Route::get('converse/card-arguments', [CardArgumentsController::class, 'show'])->name('converse.card-arguments');
Route::get('converse/diagnose', DiagnoseController::class)->name('converse.diagnose');
Route::get('converse/accounts', [LinkedAccountsController::class, 'index'])->name('converse.accounts');
Route::delete('converse/accounts/{account}', [LinkedAccountsController::class, 'destroy'])->name('converse.accounts.destroy');
Route::get('converse/changes', [ChangeLogController::class, 'index'])->name('converse.changes');
Route::get('converse/usage', [UsageController::class, 'index'])->name('converse.usage');
