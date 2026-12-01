<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\AdminOrderRouteResolver;
use App\Support\AdminOrderTrackingService;
use Illuminate\Http\JsonResponse;

class AdminOrderApiController extends Controller
{
    public function __construct(
        private readonly AdminOrderTrackingService $tracking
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
}