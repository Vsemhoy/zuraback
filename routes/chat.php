<?php

use App\Http\Controllers\Api\ChatController;
use Illuminate\Support\Facades\Route;

Route::get('/options', [ChatController::class, 'options']);
Route::get('/topics', [ChatController::class, 'topics']);
Route::post('/groups', [ChatController::class, 'storeGroup']);
Route::patch('/groups/{chatGroup}', [ChatController::class, 'updateGroup'])->whereUlid('chatGroup');
Route::post('/groups/{chatGroup}/topics', [ChatController::class, 'storeTopic'])->whereUlid('chatGroup');
Route::get('/topics/{chatTopic}', [ChatController::class, 'show'])->whereUlid('chatTopic');
Route::patch('/topics/{chatTopic}', [ChatController::class, 'updateTopic'])->whereUlid('chatTopic');
Route::post('/topics/{chatTopic}/messages', [ChatController::class, 'send'])->whereUlid('chatTopic')->middleware('throttle:20,1');
Route::post('/topics/{chatTopic}/stop', [ChatController::class, 'stop'])->whereUlid('chatTopic');
Route::post('/topics/{chatTopic}/retry', [ChatController::class, 'retry'])->whereUlid('chatTopic')->middleware('throttle:10,1');
Route::get('/topics/{chatTopic}/messages/{chatMessage}/stream', [ChatController::class, 'stream'])->whereUlid('chatTopic')->whereNumber('chatMessage');

Route::delete('/topics/{chatTopic}', [ChatController::class, 'destroyTopic'])->whereUlid('chatTopic');
