<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Report;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AdminOrderReportMutationService
{
    public function __construct(
        private readonly OrderClientReportService $orderReports
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateOrderStatus(Order $order, array $input): Order
    {
        $data = Validator::make($input, [
            'order_status' => 'required|string|in:pending,assigned,in_progress,processing,confirmed,shipped,completed,delivered,cancelled',
        ])->validate();

        $order->order_status = $data['order_status'];
        $order->save();

        $visit = $this->orderReports->findVisitForOrder($order->fresh());
        if ($visit instanceof Visit) {
            VisitOrderTrackingSync::syncFromVisit($visit->fresh(['report']));
        }

        return $order->fresh();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateTechnicianReport(Order $order, array $input, User $admin): Report
    {
        $report = $this->requireReport($order);

        try {
            $data = Validator::make($input, [
                'technician_notes' => 'nullable|string|max:5000',
                'notes' => 'nullable|string|max:5000',
                'recommendations' => 'nullable|array',
                'recommendations.*' => 'nullable|string|max:255',
                'status' => 'nullable|string|in:draft,pending,approved,rejected',
            ])->validate();
        } catch (ValidationException $e) {
            throw $e;
        }

        if (array_key_exists('technician_notes', $data)) {
            $report->technician_notes = $data['technician_notes'];
        }
        if (array_key_exists('notes', $data)) {
            $report->notes = $data['notes'];
        }
        if (array_key_exists('recommendations', $data)) {
            $report->recommendations = array_values(array_filter($data['recommendations'] ?? []));
        }
        if (! empty($data['status'])) {
            $report->status = (string) $data['status'];
            if ((string) $data['status'] === 'approved') {
                $report->approved_by = $admin->id;
                $report->approved_at = now();
            }
        }

        $report->save();

        return $report->fresh(['visit']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateSupervisorReport(Order $order, array $input, User $admin, bool $sendToClient = false): Report
    {
        $report = $this->requireReport($order);
        $visit = $this->requireVisit($order);

        try {
            $data = Validator::make($input, [
                'supervisor_notes' => 'nullable|string|max:5000',
                'notes' => 'nullable|string|max:5000',
                'recommendations' => 'nullable|array',
                'recommendations.*' => 'nullable|string|max:255',
                'recommended_products' => 'nullable|array',
                'recommended_products.*' => 'nullable',
                'status' => 'nullable|string|in:pending,finalized,approved,sent_to_client,rejected',
                'send_to_client' => 'nullable|boolean',
            ])->validate();
        } catch (ValidationException $e) {
            throw $e;
        }

        if (array_key_exists('notes', $data)) {
            $report->notes = $data['notes'];
        }
        if (array_key_exists('supervisor_notes', $data)) {
            $report->supervisor_notes = $data['supervisor_notes'];
        }
        if (array_key_exists('recommendations', $data)) {
            $report->recommendations = array_values(array_filter($data['recommendations'] ?? []));
        }
        if (array_key_exists('recommended_products', $data)) {
            $report->recommended_products = array_values($data['recommended_products'] ?? []);
        }

        if (! $report->supervisor_id && $visit->supervisor_id) {
            $report->supervisor_id = $visit->supervisor_id;
        }

        $shouldSend = $sendToClient
            || ($data['send_to_client'] ?? false)
            || (($data['status'] ?? null) === 'sent_to_client');

        $status = $data['status'] ?? null;
        if ($shouldSend) {
            $status = 'sent_to_client';
        }

        if ($status !== null) {
            $normalized = $status === 'finalized' ? 'approved' : $status;
            $report->status = $normalized;
            if (in_array($normalized, ['approved', 'sent_to_client'], true)) {
                $report->approved_by = $admin->id;
                $report->approved_at = now();
            }
        }

        $report->save();

        if ($shouldSend || ($report->status === 'sent_to_client')) {
            $this->deliverReportToClient($order, $visit, $report);
        }

        return $report->fresh(['visit']);
    }

    public function sendReportToClient(Order $order, User $admin): Report
    {
        return $this->updateSupervisorReport($order, [], $admin, true);
    }

    private function deliverReportToClient(Order $order, Visit $visit, Report $report): void
    {
        $report->status = 'sent_to_client';
        $report->save();

        $this->orderReports->releasePhotosToClient($visit);
        VisitOrderTrackingSync::syncFromVisit($visit->fresh(['report']));

        $resolvedOrder = $this->orderReports->resolveOrderForVisit($visit) ?? $order;
        if ($resolvedOrder instanceof Order) {
            $this->orderReports->notifyClientReportReady($resolvedOrder, $report);
        } else {
            $this->orderReports->notifySubscriptionClientReportReady($visit, $report);
        }
    }

    private function requireReport(Order $order): Report
    {
        $report = $this->orderReports->findReportForOrder($order);
        if ($report === null) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => 'No field report exists for this order yet.',
            ], 404));
        }

        return $report;
    }

    private function requireVisit(Order $order): Visit
    {
        $visit = $this->orderReports->findVisitForOrder($order);
        if ($visit === null) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => 'No service visit is linked to this order.',
            ], 404));
        }

        return $visit;
    }
}