<?php

namespace App\Http\Controllers;

use App\Service\MarketingSourceService;
use Illuminate\Http\Request;

/** Admin → Marketing Channels. */
class MarketingSourceController extends Controller
{
    /** GET /marketing-sources/report?date_from=&date_to= (default: last 30 Dhaka days) */
    public function report(Request $request, MarketingSourceService $service)
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
        ]);
        $to = $data['date_to'] ?? now('Asia/Dhaka')->toDateString();
        $from = $data['date_from'] ?? \Carbon\Carbon::parse($to)->subDays(29)->toDateString();

        return response()->json(['status' => 'success', 'message' => 'Marketing channels', 'data' => $service->report($from, $to)]);
    }
}
