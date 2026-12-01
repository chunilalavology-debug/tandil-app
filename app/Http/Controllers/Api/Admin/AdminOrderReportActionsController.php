<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\AdminOrderReportMutationService;
use App\Support\AdminOrderTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminOrderReportActionsController extends Controller
{
    public function __construct(
        private readonly AdminOrderReportMutationService $mutations,
        private readonly AdminOrderTrackingService $tracking
    ) {}

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $order = Order::query()->find($id);
        if ($order === null) {
            return ApiResponse::error('Order not found.', 404);
        }

        $order = $this->mutations->updateOrderStatus($order, $request->all());

        return ApiResponse::success('Order status updated successfully.', [
            'order_id' => $order->id,
            'order_status' => $order->order_status,
            'reports_screen' => $this->tracking->reports($order),
        ]);
    }

    public function updateTechnicianReport(Request $request, int $id): JsonResponse
    {
        $order = Order::query()->find($id);
        if ($order === null) {
            return ApiResponse::error('Order not found.', 404);
        }

        $report = $this->mutations->updateTechnicianReport($order, $request->all(), $request->user());

        return ApiResponse::success('Technician report updated successfully.', [
            'report_id' => $report->id,
            'reports_screen' => $this->tracking->reports($order->fresh()),
        ]);
    }

    public function updateSupervisorReport(Request $request, int $id): JsonResponse
    {
        $order = Order::query()->find($id);
        if ($order === null) {
            return ApiResponse::error('Order not found.', 404);
        }

        $report = $this->mutations->updateSupervisorReport($order, $request->all(), $request->user(), false);

        return ApiResponse::success('Supervisor report updated successfully.', [
            'report_id' => $report->id,
            'status' => $report->status,
            'reports_screen' => $this->tracking->reports($order->fresh()),
        ]);
    }

    public function sendReportToClient(Request $request, int $id): JsonResponse
    {
        $order = Order::query()->find($id);
        if ($order === null) {
            return ApiResponse::error('Order not found.', 404);
        }

        $report = $this->mutations->updateSupervisorReport($order, $request->all(), $request->user(), true);

        return ApiResponse::success('Report sent to client successfully.', [
            'report_id' => $report->id,
            'status' => $report->status,
            'reports_screen' => $this->tracking->reports($order->fresh()),
        ]);
    }
}