<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\VendorOrderStatus;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AdminProductOrderFulfillment;
use App\Services\Admin\AdminProductOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin product orders — platform catalog instant / category product fulfillment.
 */
class AdminProductOrderApiController extends Controller
{
    public function __construct(
        private readonly AdminProductOrderService $orders
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 15);
        $status = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));

        if ($status !== '' && ! in_array($status, VendorOrderStatus::values(), true)) {
            throw ValidationException::withMessages([
                'status' => ['Invalid status.'],
            ]);
        }

        $paginator = $this->orders->list(array_filter([
            'status' => $status !== '' ? $status : null,
            'search' => $search !== '' ? $search : null,
        ]), $perPage);

        $items = collect($paginator->items())
            ->map(fn (AdminProductOrderFulfillment $row) => $this->orders->formatListItem($row))
            ->values()
            ->all();

        return ApiResponse::success('Admin product orders retrieved.', [
            'screen_title' => 'Product Orders',
            'summary' => $this->orders->statusSummary(),
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, string|int $id): JsonResponse
    {
        $fulfillment = $this->orders->find($id);
        if ($fulfillment === null) {
            return ApiResponse::error('Order not found.', 404);
        }

        return ApiResponse::success('Order retrieved.', [
            'order' => $this->orders->formatDetail($fulfillment),
        ]);
    }

    public function track(Request $request, string|int $id): JsonResponse
    {
        $fulfillment = $this->orders->find($id);
        if ($fulfillment === null) {
            return ApiResponse::error('Order not found.', 404);
        }

        return ApiResponse::success('Order tracking retrieved.', $this->orders->formatTrack($fulfillment));
    }

    public function updateStatus(Request $request, string|int $id): JsonResponse
    {
        $fulfillment = $this->orders->find($id);
        if ($fulfillment === null) {
            return ApiResponse::error('Order not found.', 404);
        }

        $data = $request->validate([
            'status' => ['required', Rule::in(VendorOrderStatus::values())],
            'note' => 'nullable|string|max:500',
            'tracking_number' => 'nullable|string|max:64',
        ]);

        $status = VendorOrderStatus::from($data['status']);
        $allowed = array_map(fn (VendorOrderStatus $s) => $s->value, $this->orders->allowedNextStatuses($fulfillment->statusEnum()));

        if ($allowed !== [] && ! in_array($status->value, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => ['This status transition is not allowed from the current order state.'],
            ]);
        }

        $fulfillment = $this->orders->updateStatus(
            $fulfillment,
            $status,
            $request->user(),
            $data['note'] ?? null,
            $data['tracking_number'] ?? null
        );

        return ApiResponse::success('Order status updated.', [
            'order' => $this->orders->formatDetail($fulfillment),
        ]);
    }

    public function confirmDelivery(Request $request, string|int $id): JsonResponse
    {
        $fulfillment = $this->orders->find($id);
        if ($fulfillment === null) {
            return ApiResponse::error('Order not found.', 404);
        }

        $otp = $request->input('otp');
        if (is_scalar($otp)) {
            $request->merge(['otp' => trim((string) $otp)]);
        }

        $data = $request->validate([
            'otp' => 'required|string|min:4|max:10',
        ]);

        $fulfillment = $this->orders->confirmDeliveryWithOtp($fulfillment, $data['otp'], $request->user());

        return ApiResponse::success('Delivery confirmed with OTP.', [
            'order' => $this->orders->formatDetail($fulfillment),
        ]);
    }

    public function resendDeliveryOtp(Request $request, string|int $id): JsonResponse
    {
        $fulfillment = $this->orders->find($id);
        if ($fulfillment === null) {
            return ApiResponse::error('Order not found.', 404);
        }

        $fulfillment = $this->orders->resendDeliveryOtp($fulfillment, $request->user());

        return ApiResponse::success('Delivery OTP resent to the customer.', [
            'order' => $this->orders->formatDetail($fulfillment),
        ]);
    }
}