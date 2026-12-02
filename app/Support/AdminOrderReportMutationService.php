<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Report;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitPhotoService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class AdminOrderReportMutationService
{
    public function __construct(
        private readonly OrderClientReportService $orderReports,
        private readonly VisitPhotoService $visitPhotos,
    ) {}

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

    public function updateTechnicianReport(Order $order, Request $request, User $admin): Report
    {
        $report = $this->requireReport($order);
        $visit = $this->requireVisit($order);

        $data = $this->validateSimpleReportBody($request, forSupervisor: false);

        if (array_key_exists('notes', $data)) {
            $report->technician_notes = $data['notes'];
        }

        $report->save();
        $this->applyBeforeAfterPhotos($visit, $request);

        return $report->fresh(['visit.photos']);
    }

    public function updateSupervisorReport(Order $order, Request $request, User $admin, bool $sendToClient = false): Report
    {
        $report = $this->requireReport($order);
        $visit = $this->requireVisit($order);

        $data = $this->validateSimpleReportBody($request, forSupervisor: true);

        if (array_key_exists('notes', $data)) {
            $report->supervisor_notes = $data['notes'];
        }

        if (array_key_exists('recommendations', $data)) {
            $report->recommendations = SupervisorReportRecommendations::normalizeSelected($data['recommendations']);
        }

        if (! $report->supervisor_id && $visit->supervisor_id) {
            $report->supervisor_id = $visit->supervisor_id;
        }

        $report->save();
        $this->applyBeforeAfterPhotos($visit, $request);

        if ($sendToClient) {
            $this->deliverReportToClient($order, $visit->fresh(['photos', 'report']), $report);
        }

        return $report->fresh(['visit.photos']);
    }

    public function sendReportToClient(Order $order, Request $request, User $admin): Report
    {
        return $this->updateSupervisorReport($order, $request, $admin, true);
    }

    /**
     * @return array{notes?: string, recommendations?: list<string>}
     */
    private function validateSimpleReportBody(Request $request, bool $forSupervisor): array
    {
        $imageRule = 'nullable|file|image|mimes:jpeg,png,jpg,gif,webp|max:25600';

        $rules = [
            'notes' => 'nullable|string|max:10000',
            'before_photo' => $imageRule,
            'after_photo' => $imageRule,
        ];

        if ($forSupervisor) {
            $rules['recommendations'] = 'nullable|array';
            $rules['recommendations.*'] = 'nullable|string|max:255';
        }

        return Validator::make($request->all(), $rules)->validate();
    }

    private function applyBeforeAfterPhotos(Visit $visit, Request $request): void
    {
        foreach (['before_photo' => 'before', 'after_photo' => 'after'] as $key => $type) {
            if ($request->hasFile($key)) {
                $this->visitPhotos->storeForVisit($visit, $request->file($key), $type, showOnClientApp: false);
            }
        }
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