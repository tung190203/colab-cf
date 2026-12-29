<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('events')->group(function () {
    Route::get('/', [\App\Http\Controllers\EventLandingController::class, 'index'])->name('event.home');
    Route::get('/{slug}', [\App\Http\Controllers\EventLandingController::class, 'show'])->name('event.show');
});

// Trang chủ gọi món cũ chuyển sang /goi-mon
Route::get('/goi-mon', function () {
    return view('app');
});

// "/" có mã chỗ ngồi (table / ban / id): chuyển sang /goi-mon, giữ nguyên toàn bộ tham số.
// "/" không có mã (kể cả link quảng cáo có utm, fbclid): mở trang chủ SEO mới.
Route::get('/', function (Request $request) {
    if ($request->hasAny(['table', 'ban', 'id'])) {
        return redirect()->to('/goi-mon?' . http_build_query($request->query()), 302);
    }
    return response()->file(resource_path('seo/index.html'));
});

foreach (['khong-gian-lam-viec-ba-dinh', 'phong-hop', 'phong-hoc-workshop', 'bang-gia'] as $trang) {
    Route::get('/' . $trang, fn () => response()->file(resource_path("seo/{$trang}.html")));
}

Route::get('/{any}', function () {
    return view('app');
})->where('any', '.*');
