<?php

use GabeHirakawa\Fastdl\Http\Controllers\AgentController;
use Illuminate\Support\Facades\Route;

Route::post('/poll', [AgentController::class, 'poll']);
Route::post('/runs/{run}/files', [AgentController::class, 'files'])->whereNumber('run');
Route::post('/runs/{run}/next', [AgentController::class, 'next'])->whereNumber('run');
Route::post('/runs/{run}/multipart', [AgentController::class, 'multipart'])->whereNumber('run');
Route::post('/runs/{run}/results', [AgentController::class, 'results'])->whereNumber('run');
