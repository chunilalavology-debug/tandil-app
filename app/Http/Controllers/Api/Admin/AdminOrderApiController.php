<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\AdminOrderRouteResolver;
use App\Support\AdminOrderTrackingService;
use App\Support\AdminVendorOrderReportService;
use App\Services\Vendor\VendorOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminOrderApiController extends Controller
{
    public function __construct(
        private readonly AdminOrderTrackingService $tracking,
        private readonly AdminVendorOrderReportService $vendorReports,
        private readonly VendorOrderService $vendorOrders,
    ) {}

    public function show(string $id): JsonResponse
    {
        $order = AdminOrderRouteResolver::find($id);
        if (! $order instanceof Order) {
            return ApiResponse::error(AdminOrderRouteResolver::notFoundMessage(), 404);
        }

        return ApiResponse::success('Admin order overview retrieved successfully.', $this->tracking->overview($order));
    }

    public function track(string $id): JsonResponse
    {
        $order = AdminOrderRouteResolver::find($id);
        if (! $order instanceof Order) {
            return ApiResponse::error(AdminOrderRouteResolver::notFoundMessage(), 404);
        }

        return ApiResponse::success('Admin order tracking retrieved successfully.', $this->tracking->track($order));
    }

    public function reports(string $id): JsonResponse
    {
        $order = AdminOrderRouteResolver::find($id);
        if (! $order instanceof Order) {
            return ApiResponse::error(AdminOrderRouteResolver::notFoundMessage(), 404);
        }

        return ApiResponse::success('Admin order reports retrieved successfully.', $this->tracking->reports($order));
    }

  /**
     * Vendor product Order Summary / Tax Invoice PDF (admin, same template as vendor app).
     * GET /api/admin/orders/{id}/reports/vendor-order-summary
     */
    public function vendorOrderSummaryPdf(Request $request, string $id): Response|JsonResponse
    {
        $order = AdminOrderRouteResolver::find($id);
        if (! $order instanceof Order) {
            return ApiResponse::error(AdminOrderRouteResolver::notFoundMessage(), 404);
        }

        $mappingId = $request->query('vendor_order_mapping_id');
        $mapping = $this->vendorReports->resolveMapping(
            $order,
            $mappingId !== null && $mappingId !== '' ? (int) $mappingId : null
        );

        if ($mapping === null) {
            return ApiResponse::error('No vendor product report for this order. Use service field report or check order type.', 404);
        }

        $type = strtolower((string) $request->query('type', 'order')) === 'invoice' ? 'invoice' : 'order';
        $disposition = strtolower((string) $request->query('disposition', 'inline')) === 'attachment' ? 'attachment' : 'inline';
        $filename = $type === 'invoice'
            ? $this->vendorOrders->invoiceFilename($mapping)
            : $this->vendorOrders->downloadFilename($mapping);

        return response($this->vendorOrders->buildOrderPdfBinary($mapping, $type), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
        ]);
    }
}