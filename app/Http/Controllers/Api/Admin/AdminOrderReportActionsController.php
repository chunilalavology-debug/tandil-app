<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\AdminOrderReportMutationService;
use App\Support\AdminOrderRouteResolver;
use App\Support\AdminOrderTrackingService;
use App\Support\OrderClientReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminOrderReportActionsController extends Controller
{
    public function __construct(
        private readonly AdminOrderReportMutationService $mutations,
        private readonly AdminOrderTrackingService $tracking
    ) {}

    private function resolveOrder(string $id): ?Order
    {
        return AdminOrderRouteResolver::find($id);
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $order = $this->resolveOrder($id);
        if ($order === null) {
            return ApiResponse::error(AdminOrderRouteResolver::notFoundMessage(), 404);
        }

        $order = $this->mutations->updateOrderStatus($order, $request->all());

        return ApiResponse::success('Order status updated successfully.', [
            'order_id' => $order->id,
            'order_status' => $order->order_status,
            'reports_screen' => $this->tracking->reports($order),
        ]);
    }

    public function updateTechnicianReport(Request $request, string $id): JsonResponse
    {
        $order = $this->resolveOrder($id);
        if ($order === null) {
            return ApiResponse::error(AdminOrderRouteResolver::notFoundMessage(), 404);
        }

        $report = $this->mutations->updateTechnicianReport($order, $request, $request->user());

        return ApiResponse::success('Technician report updated successfully.', [
            'report_id' => $report->id,
            'reports_screen' => $this->tracking->reports($order->fresh()),
        ]);
    }

    public function updateSupervisorReport(Request $request, string $id): JsonResponse
    {
        $order = $this->resolveOrder($id);
        if ($order === null) {
            return ApiResponse::error(AdminOrderRouteResolver::notFoundMessage(), 404);
        }

        $report = $this->mutations->updateSupervisorReport($order, $request, $request->user(), false);

        return ApiResponse::success('Supervisor report updated successfully.', [
            'report_id' => $report->id,
            'status' => $report->status,
            'reports_screen' => $this->tracking->reports($order->fresh()),
        ]);
    }

    public function sendReportToClient(Request $request, string $id): JsonResponse
    {
        $order = $this->resolveOrder($id);
        if ($order === null) {
            return ApiResponse::error(AdminOrderRouteResolver::notFoundMessage(), 404);
        }

        $report = $this->mutations->updateSupervisorReport($order, $request, $request->user(), true);
        $report->load(['visit.photos', 'visit.technician', 'supervisor']);

        $clientReport = app(OrderClientReportService::class)->formatReportForClient($report);

        return ApiResponse::success('Report sent to client successfully.', [
            'report_id' => $report->id,
            'status' => $report->status,
            'client_report' => $clientReport,
            'reports_screen' => $this->tracking->reports($order->fresh()),
        ]);
    }
}