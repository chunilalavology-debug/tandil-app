<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\Order;
use App\Models\Report;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitPhotoService;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final class AdminOrderTrackingService
{
    public function overview(Order $order): array
    {
        $order = $this->loadOrder($order);
        $visit = $this->resolveVisit($order);
        $display = OrderTrackingTimeline::displayStatus($order);
        $report = $visit?->report;

        return [
            'order' => AdminOrderStatisticsPayload::format($order, $visit ? collect([$visit]) : collect()),
            'order_summary' => $this->orderSummary($order),
            'fulfillment_type' => OrderTrackingTimeline::fulfillmentType($order),
            'tracking_layout' => OrderTrackingTimeline::trackingLayout($order),
            'status' => $display['status'],
            'status_label' => $display['status_label'],
            'report_status_label' => $this->reportPipelineLabel($report),
            'endpoints' => $this->endpoints($order->id),
        ];
    }

    public function track(Order $order): array
    {
        $order = $this->loadOrder($order);
        $visit = $this->resolveVisit($order);
        $report = $visit?->report;
        $timeline = OrderTrackingTimeline::forOrder($order);
        $lifecycle = $this->serviceLifecycleStages($order, $visit, $report);
        $completed = collect($lifecycle)->where('completed', true)->count();
        $total = max(1, count($lifecycle));

        return [
            'order_id' => $order->id,
            'order_number' => $order->publicOrderNumber(),
            'order_number_short' => $order->publicOrderNumberDigits(),
            'order_summary' => $this->orderSummary($order),
            'fulfillment_type' => OrderTrackingTimeline::fulfillmentType($order),
            'tracking_layout' => OrderTrackingTimeline::trackingLayout($order),
            'tracking' => OrderTrackingTimeline::displayStatus($order),
            'timeline' => $timeline,
            'lifecycle' => [
                'stages' => $lifecycle,
                'completed_count' => $completed,
                'total_stages' => count($lifecycle),
                'percent' => (int) round(($completed / $total) * 100),
                'summary' => $this->lifecycleSummary($report, $completed, count($lifecycle)),
            ],
            'assigned_supervisor' => $this->supervisorCard($visit),
            'assigned_technician' => $this->technicianCard($visit, $report),
            'activity_history' => $this->activityHistory($order, $visit, $report),
            'service_report' => app(OrderClientReportService::class)->serviceReportMetaForOrder($order),
            'endpoints' => array_merge($this->endpoints($order->id), [
                'reports' => '/api/admin/orders/'.$order->id.'/reports',
            ]),
        ];
    }

    public function reports(Order $order): array
    {
        $order = $this->loadOrder($order);
        $fulfillmentType = OrderTrackingTimeline::fulfillmentType($order);
        $vendorReportService = app(AdminVendorOrderReportService::class);
        $vendorSummaries = $vendorReportService->formatSummaries($order);
        $platformSummary = $vendorSummaries === [] ? $vendorReportService->platformCheckoutSummary($order) : null;
        $usesVendorProductReport = $vendorSummaries !== [] || $platformSummary !== null;

        $reportService = app(OrderClientReportService::class);
        $visit = $this->resolveVisit($order);
        $report = $visit?->report ?? $reportService->findReportForOrder($order);
        $hasServiceReportFlow = OrderFulfillmentType::hasServiceLines($order)
            || $visit !== null
            || $report !== null;

        $reportKind = match (true) {
            $usesVendorProductReport && $hasServiceReportFlow => 'mixed',
            $usesVendorProductReport => 'vendor_product_order_summary',
            default => 'service_field_report',
        };

        $statusCards = $this->reportStatusCards($report);
        $technicianReport = $report ? $this->formatTechnicianReport($report) : null;
        $supervisorReview = $this->supervisorReviewBlock($report);
        $clientReport = $this->clientReportBlock($order, $report);

        $orderId = $order->id;

        $vendorPrimary = $vendorSummaries[0] ?? $platformSummary;

        return [
            'order_id' => $orderId,
            'order_number' => $order->publicOrderNumber(),
            'fulfillment_type' => $fulfillmentType,
            'report_kind' => $reportKind,
            'uses_vendor_product_report' => $usesVendorProductReport,
            'uses_service_field_report' => $hasServiceReportFlow,
            'vendor_order_summary' => $vendorPrimary,
            'vendor_order_summaries' => $vendorSummaries !== [] ? $vendorSummaries : ($platformSummary ? [$platformSummary] : []),
            'status_cards' => $statusCards,
            'technician_field_report' => $technicianReport,
            'supervisor_review' => $supervisorReview,
            'client_final_report' => $clientReport,
            'can_view_combined' => $usesVendorProductReport || $report !== null,
            'vendor_product_admin_hint' => $usesVendorProductReport
                ? 'Vendor product order — same Order Summary as vendor app. No supervisor/technician field report.'
                : null,
            'service_status' => [
                'order_status' => $order->order_status,
                'order_status_label' => $this->orderStatusLabel($order->order_status),
                'editable_statuses' => [
                    ['value' => 'pending', 'label' => 'Pending'],
                    ['value' => 'assigned', 'label' => 'Assigned'],
                    ['value' => 'in_progress', 'label' => 'In Progress'],
                    ['value' => 'completed', 'label' => 'Completed'],
                    ['value' => 'delivered', 'label' => 'Delivered'],
                    ['value' => 'cancelled', 'label' => 'Cancelled'],
                ],
            ],
            'context' => [
                'visit_id' => $visit?->id,
                'report_id' => $report?->id,
                'technician_id' => $visit?->technician_id,
                'supervisor_id' => $visit?->supervisor_id ?? $report?->supervisor_id,
            ],
            'admin_actions' => [
                'update_order_status' => 'PATCH /api/admin/orders/'.$orderId.'/status',
                'update_technician_report' => 'PUT /api/admin/orders/'.$orderId.'/reports/technician',
                'update_supervisor_report' => 'PUT /api/admin/orders/'.$orderId.'/reports/supervisor',
                'send_to_client' => 'POST /api/admin/orders/'.$orderId.'/reports/send-to-client',
            ],
            'admin_hint' => $hasServiceReportFlow
                ? 'Admin can edit technician/supervisor remarks, update service order status, and send the final report to the client.'
                : ($usesVendorProductReport
                    ? 'Download or display the vendor Order Summary / invoice PDF. Fulfillment is vendor OTP delivery, not supervisor reports.'
                    : 'No reports available for this order yet.'),
            'technician_edit' => $this->technicianEditMeta($report, $visit),
            'supervisor_edit' => $this->supervisorEditMeta($report, $visit),
            'send_to_client' => $this->sendToClientMeta($report, $visit),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function technicianEditMeta(?Report $report, ?Visit $visit): array
    {
        return [
            'method' => 'PUT',
            'content_types' => ['application/json', 'multipart/form-data'],
            'body_keys' => ['notes', 'before_photo', 'after_photo'],
            'fields' => [
                'notes' => 'string — saved to technician_notes',
                'before_photo' => 'file (optional)',
                'after_photo' => 'file (optional)',
            ],
            'context' => [
                'report_id' => $report?->id,
                'visit_id' => $visit?->id,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function supervisorEditMeta(?Report $report, ?Visit $visit): array
    {
        return [
            'method' => 'PUT',
            'content_types' => ['application/json', 'multipart/form-data'],
            'body_keys' => ['notes', 'supervisor_notes', 'recommendations', 'recommended_products', 'before_photo', 'after_photo'],
            'fields' => [
                'notes' => 'string — alias for supervisor_notes',
                'supervisor_notes' => 'string',
                'recommendations' => 'array of strings — e.g. Needs Fertilizer (see recommendation_options)',
                'recommendation_options' => SupervisorReportRecommendations::optionsForApi(),
                'recommended_products' => 'array of product ids — client sees name/price in report',
                'before_photo' => 'file (optional)',
                'after_photo' => 'file (optional)',
            ],
            'context' => [
                'report_id' => $report?->id,
                'visit_id' => $visit?->id,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sendToClientMeta(?Report $report, ?Visit $visit): array
    {
        return [
            'method' => 'POST',
            'content_types' => ['application/json'],
            'body_keys' => ['status', 'supervisor_notes', 'recommendations'],
            'fields' => [
                'status' => 'required — must be sent_to_client',
                'supervisor_notes' => 'string — supervisor review text',
                'recommendations' => 'array — e.g. Needs Vitamins (see recommendation_options)',
                'recommendation_options' => SupervisorReportRecommendations::optionsForApi(),
            ],
            'client_report_keys' => [
                'technician_notes',
                'field_notes',
                'supervisor_notes',
                'notes',
                'recommendations',
                'recommended_products',
                'before_photos',
                'after_photos',
                'field_photos',
                'field_worker',
                'supervisor',
                'visit_information',
            ],
            'context' => [
                'report_id' => $report?->id,
                'visit_id' => $visit?->id,
            ],
        ];
    }

    private function orderStatusLabel(?string $status): string
    {
        $normalized = strtolower(trim((string) $status));
        if ($normalized === '') {
            return 'Pending';
        }

        return ucwords(str_replace('_', ' ', $normalized));
    }

    private function loadOrder(Order $order): Order
    {
        return $order->loadMissing([
            'user',
            'items.product.services',
            'vendorMappings.vendor.profile',
            'shippingAddress',
        ]);
    }

    private function resolveVisit(Order $order): ?Visit
    {
        $visit = app(OrderClientReportService::class)->findVisitForOrder($order);
        if ($visit === null) {
            return null;
        }

        $visit->loadMissing([
            'supervisor:id,name,email,phone',
            'technician:id,name,email,phone',
            'area:id,name,location',
            'photos',
            'report.supervisor:id,name',
        ]);

        return $visit;
    }

    /**
     * @return array<string, string>
     */
    private function endpoints(int $orderId): array
    {
        return [
            'overview' => '/api/admin/orders/'.$orderId,
            'track' => '/api/admin/orders/'.$orderId.'/track',
            'reports' => '/api/admin/orders/'.$orderId.'/reports',
            'legacy_track' => '/api/orders/'.$orderId.'/track',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function orderSummary(Order $order): array
    {
        return [
            'total_amount' => (float) $order->total_amount,
            'currency' => strtoupper((string) config('shop.currency', 'AED')),
            'payment_status' => $order->payment_status,
            'order_status' => $order->order_status,
            'placed_at' => $order->created_at?->toIso8601String(),
            'booking_date' => $order->booking_date,
            'booking_slot' => $order->booking_slot,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serviceLifecycleStages(Order $order, ?Visit $visit, ?Report $report): array
    {
        if (! OrderFulfillmentType::hasServiceLines($order) && $visit === null) {
            return collect(OrderTrackingTimeline::forOrder($order))
                ->map(fn (array $step) => [
                    'key' => $step['key'],
                    'title' => $step['label'],
                    'description' => $step['description'],
                    'completed' => (bool) ($step['completed'] ?? false),
                    'current' => (bool) ($step['current'] ?? false),
                    'timestamp' => $step['timestamp'] ?? null,
                ])
                ->all();
        }

        $clientName = $order->user?->name ?? $order->guest_full_name ?? 'Client';
        $supervisorName = $visit?->supervisor?->name;
        $technicianName = $visit?->technician?->name;
        $taskComplete = $visit && in_array((string) $visit->status, ['completed', 'sent_to_client', 'approved'], true);
        $taskPercent = $taskComplete ? 100 : (in_array((string) ($visit?->status ?? ''), ['in_progress', 'accepted'], true) ? 50 : 0);

        $stages = [
            [
                'key' => 'order_placed',
                'title' => 'Order Placed',
                'description' => 'Placed by '.$clientName,
                'completed' => true,
                'current' => false,
                'timestamp' => $this->ts($order->created_at),
            ],
            [
                'key' => 'supervisor_assigned',
                'title' => 'Supervisor Assigned',
                'description' => $supervisorName ? (string) $supervisorName : 'Awaiting supervisor assignment',
                'completed' => $visit?->supervisor_id !== null,
                'current' => $visit?->supervisor_id !== null && $visit?->accepted_at === null,
                'timestamp' => $this->ts($visit?->created_at ?? $visit?->updated_at),
            ],
            [
                'key' => 'technician_assigned',
                'title' => 'Technician Assigned',
                'description' => $technicianName
                    ? $technicianName.($supervisorName ? ' (by '.$supervisorName.')' : '')
                    : 'Awaiting technician assignment',
                'completed' => $visit?->technician_id !== null,
                'current' => $visit?->technician_id !== null && $visit?->accepted_at === null,
                'timestamp' => $this->ts($visit?->updated_at),
            ],
            [
                'key' => 'technician_task',
                'title' => 'Technician Task',
                'description' => $taskComplete ? 'Task completed ('.$taskPercent.'%)' : 'Task in progress',
                'completed' => $taskComplete,
                'current' => $visit?->status === 'in_progress',
                'timestamp' => $this->ts($visit?->completed_at ?? $visit?->started_at),
                'completion_percent' => $taskPercent,
            ],
            [
                'key' => 'technician_report',
                'title' => 'Technician Report',
                'description' => $report ? 'Notes, photos & attachments submitted' : 'Pending technician field report',
                'completed' => $report !== null && filled($report->technician_notes),
                'current' => $report !== null && $report->status === 'pending',
                'timestamp' => $this->ts($report?->created_at ?? $report?->updated_at),
            ],
            [
                'key' => 'supervisor_approval',
                'title' => 'Supervisor Approval',
                'description' => $this->supervisorApprovalLabel($report),
                'completed' => $report && in_array((string) $report->status, ['approved', 'sent_to_client'], true),
                'current' => $report && (string) $report->status === 'pending',
                'timestamp' => $this->ts($report?->approved_at),
            ],
            [
                'key' => 'final_client_report',
                'title' => 'Final Report Sent to Client',
                'description' => $this->clientFinalLabel($report, $order),
                'completed' => $report && (string) $report->status === 'sent_to_client',
                'current' => $report && (string) $report->status === 'approved',
                'timestamp' => $this->ts($report?->status === 'sent_to_client' ? $report->updated_at : null),
            ],
        ];

        $currentSet = false;
        foreach ($stages as $index => $stage) {
            if (! $currentSet && ! ($stage['completed'] ?? false)) {
                $stages[$index]['current'] = true;
                $currentSet = true;
            }
        }

        return $stages;
    }

    private function supervisorApprovalLabel(?Report $report): string
    {
        if ($report === null) {
            return 'Pending supervisor review';
        }

        return match ((string) $report->status) {
            'pending' => 'Pending supervisor review',
            'approved' => 'Approved — ready to send to client',
            'sent_to_client' => 'Approved and sent to client',
            default => 'Pending supervisor review',
        };
    }

    private function clientFinalLabel(?Report $report, Order $order): string
    {
        if ($report && (string) $report->status === 'sent_to_client') {
            return 'Final report shared with client';
        }

        if (strtolower((string) $order->order_status) === 'delivered') {
            return 'Client confirmed delivery';
        }

        return 'Not sent to client yet';
    }

    private function lifecycleSummary(?Report $report, int $completed, int $total): string
    {
        $parts = [$completed.' of '.$total.' stages completed'];
        if ($report && filled($report->technician_notes)) {
            $parts[] = 'Tech Report Submitted';
        }

        return implode(' · ', $parts);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function supervisorCard(?Visit $visit): ?array
    {
        if ($visit === null || ! $visit->supervisor) {
            return null;
        }

        $zones = $visit->area?->name;
        $status = match ((string) ($visit->status ?? 'pending')) {
            'pending', 'assigned' => 'Assigned',
            'accepted', 'in_progress' => 'Accepted',
            default => ucfirst((string) $visit->status),
        };

        return [
            'user' => $this->person($visit->supervisor, 'supervisor'),
            'zone' => $zones,
            'status' => $status,
            'assigned_at' => $this->ts($visit->created_at),
            'accepted_at' => $this->ts($visit->accepted_at),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function technicianCard(?Visit $visit, ?Report $report): ?array
    {
        if ($visit === null || ! $visit->technician) {
            return null;
        }

        $complete = in_array((string) ($visit->status ?? ''), ['completed', 'sent_to_client', 'approved'], true);

        return [
            'user' => $this->person($visit->technician, 'technician'),
            'assigned_by_supervisor' => $visit->supervisor?->name,
            'status' => $complete ? 'Completed' : ucfirst((string) ($visit->status ?? 'assigned')),
            'task_completion_percent' => $complete ? 100 : ((string) $visit->status === 'in_progress' ? 50 : 0),
            'accepted_at' => $this->ts($visit->accepted_at),
            'started_at' => $this->ts($visit->started_at),
            'completed_at' => $this->ts($visit->completed_at),
            'report_submitted' => $report !== null && filled($report->technician_notes),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function activityHistory(Order $order, ?Visit $visit, ?Report $report): array
    {
        $events = [];
        $client = $order->user?->name ?? $order->guest_full_name ?? 'Client';
        $events[] = $this->event('Client Placed Order', 'Order '.$order->publicOrderNumber().' placed.', $client, 'client', $order->created_at);

        if ($visit?->supervisor) {
            $area = $visit->area?->name;
            $events[] = $this->event(
                'Supervisor Assigned',
                $visit->supervisor->name.' assigned'.($area ? ' ('.$area.')' : ''),
                'Dispatch System',
                'supervisor',
                $visit->created_at
            );
            if ($visit->accepted_at) {
                $events[] = $this->event(
                    'Supervisor Accepted Order',
                    $visit->supervisor->name.' accepted the order.',
                    $visit->supervisor->name,
                    'supervisor',
                    $visit->accepted_at
                );
            }
        }

        if ($visit?->technician) {
            $by = $visit->supervisor?->name ?? 'System';
            $events[] = $this->event(
                'Technician Assigned',
                $visit->technician->name.' assigned by '.$by,
                $by,
                'supervisor',
                $visit->updated_at
            );
            if ($visit->accepted_at) {
                $events[] = $this->event(
                    'Technician Accepted Task',
                    $visit->technician->name.' confirmed the schedule.',
                    $visit->technician->name,
                    'technician',
                    $visit->accepted_at
                );
            }
            if ($visit->started_at) {
                $events[] = $this->event('Service Work Started', 'On-site work began.', $visit->technician->name, 'technician', $visit->started_at);
            }
            if ($visit->completed_at) {
                $events[] = $this->event('Service Work Completed', 'Task marked complete.', $visit->technician->name, 'technician', $visit->completed_at);
            }
        }

        if ($report && filled($report->technician_notes)) {
            $events[] = $this->event(
                'Technician Report Submitted',
                'Field report with notes and photos submitted.',
                $visit?->technician?->name ?? 'Technician',
                'technician',
                $report->created_at
            );
        }

        return collect($events)->sortBy('timestamp')->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $title, string $message, string $actor, string $role, $at): array
    {
        return [
            'title' => $title,
            'message' => $message,
            'actor_name' => $actor,
            'actor_role' => $role,
            'timestamp' => $this->ts($at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function person(User $user, string $role): array
    {
        $employeeId = Employee::query()->where('user_id', $user->id)->value('employee_id');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $role,
            'employee_id' => $employeeId ?: (strtoupper(substr($role, 0, 4)).'-'.$user->id),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reportStatusCards(?Report $report): array
    {
        $tech = 'not_submitted';
        $sup = 'not_started';
        $client = 'not_sent';
        if ($report) {
            $tech = filled($report->technician_notes) ? 'submitted' : 'in_progress';
            $sup = match ((string) $report->status) {
                'pending' => 'in_review',
                'approved' => 'approved',
                'sent_to_client' => 'approved',
                default => 'in_review',
            };
            $client = (string) $report->status === 'sent_to_client' ? 'sent' : 'not_sent';
        }

        return [
            'technician_report' => ['status' => $tech, 'label' => ucfirst(str_replace('_', ' ', $tech))],
            'supervisor_review' => ['status' => $sup, 'label' => ucfirst(str_replace('_', ' ', $sup))],
            'client_report' => ['status' => $client, 'label' => $client === 'sent' ? 'Sent' : 'Not Sent'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formatTechnicianReport(Report $report): ?array
    {
        $base = app(OrderClientReportService::class)->formatReportForClient($report);
        $visit = $report->visit;
        $photoService = app(VisitPhotoService::class);
        if ($visit) {
            $photos = $visit->photos()->orderBy('id')->get();
            $base['before_photos'] = $photos->where('type', 'before')->map(fn ($p) => $photoService->toApiItem($p))->values()->all();
            $base['after_photos'] = $photos->where('type', 'after')->map(fn ($p) => $photoService->toApiItem($p))->values()->all();
            $base['field_photos'] = $photos->map(fn ($p) => $photoService->toApiItem($p))->values()->all();
        }
        $base['task_checklist'] = $this->taskChecklist($visit, $base, $report);
        $base['attachments'] = [];
        $base['status'] = $report->status;
        $base['submitted_at'] = $this->ts($report->created_at);

        return $base;
    }

    /**
     * @param  array<string, mixed>  $reportPayload
     * @return list<array{label:string, completed:bool}>
     */
    private function taskChecklist(?Visit $visit, array $reportPayload, ?Report $report = null): array
    {
        $stored = $report?->task_checklist;
        if (is_array($stored) && $stored !== []) {
            return array_values(array_map(static function ($row) {
                return [
                    'label' => (string) ($row['label'] ?? ''),
                    'completed' => (bool) ($row['completed'] ?? false),
                ];
            }, $stored));
        }

        $before = count($reportPayload['before_photos'] ?? []) > 0;
        $after = count($reportPayload['after_photos'] ?? []) > 0;

        return [
            ['label' => 'Site arrival & pre-service inspection', 'completed' => $visit?->started_at !== null],
            ['label' => 'Before photos captured', 'completed' => $before],
            ['label' => 'Primary vendor service completed', 'completed' => $visit && in_array((string) $visit->status, ['completed', 'approved', 'sent_to_client'], true)],
            ['label' => 'Post-service cleanup & after photos captured', 'completed' => $after],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function supervisorReviewBlock(?Report $report): array
    {
        if ($report === null) {
            return [
                'status' => 'waiting',
                'status_label' => 'Pending Review',
                'reviewed_at' => null,
                'reviewer_name' => null,
                'message' => 'Technician report has not been submitted yet.',
            ];
        }

        return [
            'status' => match ((string) $report->status) {
                'pending' => 'pending_review',
                'approved', 'sent_to_client' => 'approved',
                default => 'pending_review',
            },
            'status_label' => match ((string) $report->status) {
                'pending' => 'Pending Review',
                'approved', 'sent_to_client' => 'Approved',
                default => 'Pending Review',
            },
            'reviewed_at' => $this->ts($report->approved_at),
            'reviewer_name' => $report->supervisor?->name,
            'supervisor_notes' => $report->supervisor_notes,
            'recommendations' => array_values((array) ($report->recommendations ?? [])),
            'message' => match ((string) $report->status) {
                'pending' => 'Technician report received — awaiting supervisor quality verification.',
                'approved' => 'Supervisor approved the field report.',
                'sent_to_client' => 'Supervisor approved and released the report to the client.',
                default => 'Technician report has been received.',
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clientReportBlock(Order $order, ?Report $report): array
    {
        $sent = $report && (string) $report->status === 'sent_to_client';

        return [
            'sent' => $sent,
            'status_label' => $sent ? 'Sent' : 'Not sent to client yet',
            'message' => $sent
                ? 'Final report is visible to the client in the order track screen.'
                : 'Final report will appear once the supervisor approves and shares it with the client.',
            'order_status' => $order->order_status,
        ];
    }

    private function reportPipelineLabel(?Report $report): ?string
    {
        if ($report === null) {
            return null;
        }
        if ((string) $report->status === 'sent_to_client') {
            return 'Final Report Sent';
        }
        if (filled($report->technician_notes)) {
            return 'Tech Report Submitted';
        }

        return 'Report In Progress';
    }

    private function ts(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        return null;
    }
}