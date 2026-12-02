<?php

use Illuminate\Support\Facades\Route;

/**
 * 'admin' middleware and '{company_id}/blokbay' prefix applied to all routes (names start with 'blokbay.').
 *
 * @see \App\Providers\Route::register
 */
Route::admin('blokbay', function () {
    Route::get('settings', 'Settings@edit')->name('settings.edit');
    Route::patch('settings', 'Settings@update')->name('settings.update');
    // One-click connection: start (GET with the CSRF token), return from Blokbay (GET protected by the one-time state), wallet-only (POST, CSRF).
    Route::get('connect/start', 'Connect@start')->name('connect.start');
    Route::get('connect/return', 'Connect@finish')->name('connect.return');
    Route::post('connect/express', 'Connect@express')->name('connect.express');
    Route::post('invoices/{document_id}', 'Invoices@store')->where('document_id', '[0-9]+')->name('invoices.store');
});
