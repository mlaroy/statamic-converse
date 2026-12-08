<?php

use Cascadia\StatamicConverse\Http\Controllers\AssistantController;
use Illuminate\Support\Facades\Route;

Route::get('converse', [AssistantController::class, 'show'])->name('converse.assistant');
