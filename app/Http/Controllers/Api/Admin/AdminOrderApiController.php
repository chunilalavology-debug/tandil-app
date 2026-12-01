<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\AdminOrderTrackingService;
use Illuminate\Http\JsonResponse;

class AdminOrderApiController extends Controller
{
    public function __construct(
        private readonly AdminOrderTrackingService $tracking
    ) {}

    public function show(int $id): JsonResponse
    {
        $order = Order::query()->find($id);
        if (! $order) {
            return ApiResponse::error('Order not found.', 404);
        }

        return ApiResponse::success('Admin order overview retrieved successfully.', $this->tracking->overview($order));
    }

    public function track(int $id): JsonResponse
    {
        $order = Order::query()->find($id);
        if (! $order) {
            return ApiResponse::error('Order not found.', 404);
        }

        return ApiResponse::success('Admin order tracking retrieved successfully.', $this->tracking->track($order));
    }

    public function reports(int $id): JsonResponse
    {
        $order = Order::query()->find($id);
        if (! $order) {
            return ApiResponse::error('Order not found.', 404);
        }

        return ApiResponse::success('Admin order reports retrieved successfully.', $this->tracking->reports($order));
    }
}