<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Report;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitPhoto;
use App\Services\VisitPhotoService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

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

        $data = $this->validateReportBody($request, forSupervisor: false);

        $this->applyReportTextFields($report, $data, $admin);
        $this->applyTaskChecklist($report, $data);
        $this->applyVisitStatus($visit, $data);
        $report->save();

        $this->applyPhotoMutations($visit, $request, $data);

        return $report->fresh(['visit.photos']);
    }

    public function updateSupervisorReport(Order $order, Request $request, User $admin, bool $sendToClient = false): Report
    {
        $report = $this->requireReport($order);
        $visit = $this->requireVisit($order);

        $data = $this->validateReportBody($request, forSupervisor: true);

        $this->applyReportTextFields($report, $data, $admin, includeSupervisor: true);
        $this->applyTaskChecklist($report, $data);
        $this->applyVisitStatus($visit, $data);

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
        $this->applyPhotoMutations($visit, $request, $data);

        if ($shouldSend || ($report->status === 'sent_to_client')) {
            $this->deliverReportToClient($order, $visit->fresh(['photos', 'report']), $report);
        }

        return $report->fresh(['visit.photos']);
    }

    public function sendReportToClient(Order $order, Request $request, User $admin): Report
    {
        return $this->updateSupervisorReport($order, $request, $admin, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateReportBody(Request $request, bool $forSupervisor): array
    {
        $imageRule = 'nullable|file|image|mimes:jpeg,png,jpg,gif,webp|max:25600';

        $rules = [
            'technician_notes' => 'nullable|string|max:10000',
            'notes' => 'nullable|string|max:10000',
            'recommendations' => 'nullable',
            'recommended_products' => 'nullable|array',
            'recommended_products.*' => 'nullable',
            'task_checklist' => 'nullable',
            'visit_status' => 'nullable|string|in:pending,accepted,assigned,in_progress,completed,cancelled',
            'delete_photo_ids' => 'nullable|array',
            'delete_photo_ids.*' => 'integer|exists:visit_photos,id',
            'before_photo' => $imageRule,
            'after_photo' => $imageRule,
            'before_photos' => 'nullable|array',
            'before_photos.*' => $imageRule,
            'after_photos' => 'nullable|array',
            'after_photos.*' => $imageRule,
        ];

        if ($forSupervisor) {
            $rules['supervisor_notes'] = 'nullable|string|max:10000';
            $rules['status'] = 'nullable|string|in:pending,finalized,approved,sent_to_client,rejected';
            $rules['send_to_client'] = 'nullable|boolean';
        } else {
            $rules['status'] = 'nullable|string|in:draft,pending,approved,rejected';
        }

        try {
            $data = Validator::make($request->all(), $rules)->validate();
        } catch (ValidationException $e) {
            throw $e;
        }

        $data['recommendations'] = $this->decodeJsonArray($data['recommendations'] ?? null);
        $data['recommended_products'] = $this->decodeJsonArray($data['recommended_products'] ?? null, numericIds: true);
        $data['task_checklist'] = $this->decodeJsonArray($data['task_checklist'] ?? null);
        $data['delete_photo_ids'] = $this->decodeJsonArray($data['delete_photo_ids'] ?? null, numericIds: true);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyReportTextFields(Report $report, array $data, User $admin, bool $includeSupervisor = false): void
    {
        foreach (['technician_notes', 'notes'] as $key) {
            if (array_key_exists($key, $data)) {
                $report->{$key} = $data[$key];
            }
        }

        if ($includeSupervisor && array_key_exists('supervisor_notes', $data)) {
            $report->supervisor_notes = $data['supervisor_notes'];
        }

        if (array_key_exists('recommendations', $data) && is_array($data['recommendations'])) {
            $report->recommendations = array_values(array_filter(
                array_map(static fn ($item) => is_string($item) ? trim($item) : $item, $data['recommendations']),
                static fn ($item) => $item !== null && $item !== ''
            ));
        }

        if (array_key_exists('recommended_products', $data) && is_array($data['recommended_products'])) {
            $report->recommended_products = array_values(array_map('intval', $data['recommended_products']));
        }

        if (! $includeSupervisor && ! empty($data['status'])) {
            $report->status = (string) $data['status'];
            if ((string) $data['status'] === 'approved') {
                $report->approved_by = $admin->id;
                $report->approved_at = now();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyTaskChecklist(Report $report, array $data): void
    {
        if (! array_key_exists('task_checklist', $data) || ! is_array($data['task_checklist'])) {
            return;
        }

        $rows = [];
        foreach ($data['task_checklist'] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $rows[] = [
                'label' => $label,
                'completed' => (bool) ($row['completed'] ?? false),
            ];
        }

        $report->task_checklist = $rows !== [] ? $rows : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyVisitStatus(Visit $visit, array $data): void
    {
        if (empty($data['visit_status'])) {
            return;
        }

        $visit->status = (string) $data['visit_status'];
        if ($visit->status === 'in_progress' && $visit->started_at === null) {
            $visit->started_at = now();
        }
        if ($visit->status === 'completed' && $visit->completed_at === null) {
            $visit->completed_at = now();
            $visit->completed_date = now()->toDateString();
        }

        $visit->save();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyPhotoMutations(Visit $visit, Request $request, array $data): void
    {
        $deleteIds = array_values(array_filter(array_map('intval', (array) ($data['delete_photo_ids'] ?? []))));
        if ($deleteIds !== []) {
            $photos = VisitPhoto::query()
                ->where('visit_id', $visit->id)
                ->whereIn('id', $deleteIds)
                ->get();
            foreach ($photos as $photo) {
                $this->visitPhotos->deletePhoto($photo);
            }
        }

        foreach (['before_photo' => 'before', 'after_photo' => 'after'] as $key => $type) {
            if ($request->hasFile($key)) {
                $this->visitPhotos->storeForVisit($visit, $request->file($key), $type, showOnClientApp: false);
            }
        }

        foreach (['before_photos' => 'before', 'after_photos' => 'after'] as $key => $type) {
            $files = $request->file($key);
            if (! is_array($files)) {
                continue;
            }
            foreach ($files as $file) {
                if ($file instanceof UploadedFile) {
                    $this->visitPhotos->storeForVisit($visit, $file, $type, showOnClientApp: false);
                }
            }
        }
    }

    /**
     * @return list<mixed>|null
     */
    private function decodeJsonArray(mixed $value, bool $numericIds = false): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $value = $decoded;
            } elseif (str_contains($trimmed, ',')) {
                $value = array_map('trim', explode(',', $trimmed));
            } else {
                return [$trimmed];
            }
        }

        if (! is_array($value)) {
            return null;
        }

        if ($numericIds) {
            return array_values(array_filter(array_map('intval', $value)));
        }

        return array_values($value);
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