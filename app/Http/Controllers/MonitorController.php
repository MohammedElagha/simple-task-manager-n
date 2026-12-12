<?php

namespace App\Http\Controllers;

use App\Services\Monitor\MonitorReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MonitorController extends Controller
{
    public function __construct(private MonitorReport $report) {}

    private function admin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403);
    }

    public function index(Request $request)
    {
        $this->admin($request);

        return view('monitor');
    }

    public function live(Request $request): JsonResponse
    {
        $this->admin($request);

        return response()->json($this->report->live());
    }

    public function data(Request $request): JsonResponse
    {
        $this->admin($request);
        $hours = in_array((int) $request->query('hours'), [6, 24, 72, 168], true) ? (int) $request->query('hours') : 24;

        return response()->json($this->report->data($hours));
    }
}
