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

        $data = $this->validateTechnicianReportBody($request);

        if (array_key_exists('notes', $data)) {
            $report->technician_notes = $data['notes'];
        }

        $report->save();
        $this->applyBeforeAfterPhotos($visit, $request);

        return $report->fresh(['visit.photos']);
    }

    public function updateSupervisorReport(Order $order, Request $request, User $admin): Report
    {
        $report = $this->requireReport($order);
        $visit = $this->requireVisit($order);

        $data = $this->validateSupervisorReportBody($request);

        $this->applySupervisorReportFields($report, $request, $data);

        if (! $report->supervisor_id && $visit->supervisor_id) {
            $report->supervisor_id = $visit->supervisor_id;
        }

        $report->save();
        $this->applyBeforeAfterPhotos($visit, $request);

        return $report->fresh(['visit.photos']);
    }

    public function sendReportToClient(Order $order, Request $request, User $admin): Report
    {
        $report = $this->requireReport($order);
        $visit = $this->requireVisit($order);

        $data = $this->validateSendToClientBody($request);

        if (array_key_exists('supervisor_notes', $data)) {
            $report->supervisor_notes = $data['supervisor_notes'];
        }
        if (array_key_exists('recommendations', $data)) {
            $report->recommendations = SupervisorReportRecommendations::normalizeSelected($data['recommendations']);
        }

        if (! $report->supervisor_id && $visit->supervisor_id) {
            $report->supervisor_id = $visit->supervisor_id;
        }

        $report->save();

        $this->deliverReportToClient($order, $visit->fresh(['photos', 'report']), $report, $admin);

        return $report->fresh(['visit.photos']);
    }

    /**
     * POST send-to-client: exactly status, supervisor_notes, recommendations (no other keys).
     *
     * @return array{status: string, supervisor_notes?: string, recommendations?: list<string>}
     */
    private function validateSendToClientBody(Request $request): array
    {
        return Validator::make($request->all(), [
            'status' => 'required|string|in:sent_to_client',
            'supervisor_notes' => 'nullable|string|max:10000',
            'recommendations' => 'nullable|array',
            'recommendations.*' => 'nullable|string|max:255',
            'notes' => 'prohibited',
            'recommended_products' => 'prohibited',
            'before_photo' => 'prohibited',
            'after_photo' => 'prohibited',
        ])->validate();
    }

    /**
     * @return array{notes?: string, supervisor_notes?: string, recommendations?: list<string>, recommended_products?: list<int>}
     */
    private function validateSupervisorReportBody(Request $request): array
    {
        $imageRule = 'nullable|file|image|mimes:jpeg,png,jpg,gif,webp|max:25600';

        return Validator::make($request->all(), [
            'notes' => 'nullable|string|max:10000',
            'supervisor_notes' => 'nullable|string|max:10000',
            'recommendations' => 'nullable|array',
            'recommendations.*' => 'nullable|string|max:255',
            'recommended_products' => 'nullable|array',
            'recommended_products.*' => 'nullable|integer|exists:products,id',
            'before_photo' => $imageRule,
            'after_photo' => $imageRule,
            'status' => 'prohibited',
        ])->validate();
    }

    /**
     * @param  array{notes?: string, supervisor_notes?: string, recommendations?: list<string>, recommended_products?: list<int>}  $data
     */
    private function applySupervisorReportFields(Report $report, Request $request, array $data): void
    {
        if (array_key_exists('supervisor_notes', $data)) {
            $report->supervisor_notes = $data['supervisor_notes'];
        } elseif (array_key_exists('notes', $data)) {
            $report->supervisor_notes = $data['notes'];
        }

        if (array_key_exists('recommendations', $data)) {
            $report->recommendations = SupervisorReportRecommendations::normalizeSelected($data['recommendations']);
        }

        if ($request->has('recommended_products')) {
            $report->recommended_products = $this->normalizeRecommendedProductIds($request->input('recommended_products'));
        }
    }

    /**
     * @return list<int>
     */
    private function normalizeRecommendedProductIds(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode(trim($raw), true);
            if (is_array($decoded)) {
                $raw = $decoded;
            } else {
                $raw = array_map('trim', explode(',', $raw));
            }
        }

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(array_map('intval', $raw), fn ($id) => $id > 0));
    }

    /**
     * @return array{notes?: string}
     */
    private function validateTechnicianReportBody(Request $request): array
    {
        $imageRule = 'nullable|file|image|mimes:jpeg,png,jpg,gif,webp|max:25600';

        return Validator::make($request->all(), [
            'notes' => 'nullable|string|max:10000',
            'before_photo' => $imageRule,
            'after_photo' => $imageRule,
        ])->validate();
    }

    private function applyBeforeAfterPhotos(Visit $visit, Request $request): void
    {
        foreach (['before_photo' => 'before', 'after_photo' => 'after'] as $key => $type) {
            if ($request->hasFile($key)) {
                $this->visitPhotos->storeForVisit($visit, $request->file($key), $type, showOnClientApp: false);
            }
        }
    }

    private function deliverReportToClient(Order $order, Visit $visit, Report $report, User $actor): void
    {
        $report->status = 'sent_to_client';
        $report->approved_by = $actor->id;
        $report->approved_at = now();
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