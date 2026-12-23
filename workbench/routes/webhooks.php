<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Workbench\App\Http\BrokenHandler;
use Workbench\App\Http\CorrectHandler;
use Workbench\App\Http\NaiveHandler;
use Workbench\App\Http\PlainHandler;

Route::post('/naive/webhook', NaiveHandler::class);
Route::post('/broken/webhook', BrokenHandler::class);
Route::post('/correct/webhook', CorrectHandler::class);
Route::post('/plain/webhook', PlainHandler::class);
Route::webhooks('/spatie/webhook', 'stripe');

require __DIR__.'/collection.php';
