<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminReport;
use App\Models\Employee;
use App\Models\Report;
use App\Models\TechnicianSignupRequest;
use App\Models\User;
use App\Services\ImageCompressionService;
use App\Services\ProfilePictureUploadService;
use App\Models\Visit;
use App\Models\VisitSupervisorDecline;
use App\Models\TechnicianBreak;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductImage;
use App\Support\OrderToVisitDispatcher;
use App\Support\ServiceAreaPricing;
use App\Support\SupervisorDemoVisitExclusion;
use App\Support\SupervisorReportRecommendations;
use App\Support\UserCredentialRules;
use App\Support\VisitOrderTrackingSync;
use App\Models\Area;
use App\Models\Complaint;
use App\Models\LeaveRequest;
use App\Services\VisitOfferService;
use App\Services\JobSchedulingService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Jobs\OptimizePublicDiskImageJob;

class SupervisorDashboardApiController extends Controller
{
    private function supportsExtraContacts(): bool
    {
        return Schema::hasColumn('users', 'extra_emails') && Schema::hasColumn('users', 'extra_phones');
    }

    private function areaIds(Request $request): array
    {
        return $request->user()->supervisedAreaIds();
    }

    private function visitsQuery(Request $request)
    {
        $areaIds = $this->areaIds($request);
        $supervisorId = (int) $request->user()->id;

        // Dashboard / overview: my claimed jobs + unclaimed pool in my zones
        // (excluding jobs I already Rejected on New Jobs).
        return SupervisorDemoVisitExclusion::apply(
            Visit::query()->where(function ($q) use ($areaIds, $supervisorId) {
                $q->where('supervisor_id', $supervisorId);
                if (! empty($areaIds)) {
                    $q->orWhere(function ($pool) use ($areaIds, $supervisorId) {
                        $pool->whereIn('area_id', $areaIds)
                            ->whereNull('supervisor_id')
                            ->whereNotIn('id', function ($sub) use ($supervisorId) {
                                $sub->select('visit_id')
                                    ->from('visit_supervisor_declines')
                                    ->where('supervisor_id', $supervisorId);
                            });
                    });
                }
            })
        );
    }

    /** Jobs this supervisor already accepted/claimed (Assign Tasks / assignment list). */
    private function claimedVisitsQuery(Request $request)
    {
        return SupervisorDemoVisitExclusion::apply(
            Visit::query()->where('supervisor_id', (int) $request->user()->id)
        );
    }

    /** Unclaimed area-pool jobs for New Jobs (Accept / Reject), excluding my declines. */
    private function newJobsQuery(Request $request)
    {
        $areaIds = $this->areaIds($request);
        $supervisorId = (int) $request->user()->id;

        if (empty($areaIds)) {
            return Visit::query()->whereRaw('1 = 0');
        }

        // New Jobs = still waiting for supervisor Accept.
        // Visit must be pending + unclaimed. Order (if any) must still be
        // processing/pending — "confirmed" only happens AFTER claim, so those
        // must not appear here (they belong on GET /assignments).
        return SupervisorDemoVisitExclusion::apply(
            Visit::query()
                ->whereIn('area_id', $areaIds)
                ->whereNull('supervisor_id')
                ->whereNull('technician_id')
                ->whereRaw('LOWER(TRIM(status)) = ?', ['pending'])
                ->where(function ($q) {
                    $q->whereNull('order_id')
                        ->orWhereHas('order', function ($oq) {
                            $oq->whereIn('order_status', ['pending', 'processing']);
                        });
                })
                ->whereNotIn('id', function ($sub) use ($supervisorId) {
                    $sub->select('visit_id')
                        ->from('visit_supervisor_declines')
                        ->where('supervisor_id', $supervisorId);
                })
        );
    }

    /** Visits for a specific technician that this supervisor can see (in my areas OR assigned by me). */
    private function memberVisitsQuery(Request $request, int $technicianId)
    {
        $areaIds = $this->areaIds($request);
        $supervisorId = $request->user()->id;
        return Visit::query()
            ->where('technician_id', $technicianId)
            ->where(function ($q) use ($areaIds, $supervisorId) {
                if (! empty($areaIds)) {
                    $q->whereIn('area_id', $areaIds);
                }
                $q->orWhere('supervisor_id', $supervisorId);
            });
    }

    /** Visits that need supervisor action: unassigned, pending/scheduled, or escalated after auto-dispatch failures. */
    private function assignableVisitsQuery(Request $request)
    {
        // Assign Tasks: jobs I claimed that still need a technician (or re-assign after offer expiry/reject).
        // Do not list jobs with an active pending_acceptance offer (technician_id + future accept_by).
        return $this->claimedVisitsQuery($request)
            ->whereNotIn('status', ['completed', 'approved', 'rejected', 'cancelled', 'in_progress'])
            ->where(function ($q) {
                $q->where(function ($unassigned) {
                    $unassigned->whereNull('technician_id')
                        ->where(function ($status) {
                            $status->whereIn('status', ['pending', 'scheduled'])
                                ->orWhereNotNull('escalated_at');
                        });
                })->orWhere(function ($reoffer) {
                    $reoffer->where('status', 'pending_acceptance')
                        ->where(function ($active) {
                            $active->whereNull('accept_by')
                                ->orWhere('accept_by', '<=', now());
                        });
                });
            });
    }

    /** Visits the supervisor can update or reassign: my claimed + unclaimed pool (for claim/detail). */
    private function editableAssignmentVisitsQuery(Request $request)
    {
        return $this->visitsQuery($request)->where(function ($q) {
            $q->whereNull('technician_id')
                ->orWhereIn('status', ['pending', 'scheduled', 'pending_acceptance', 'in_progress'])
                ->orWhereNotNull('escalated_at');
        });
    }

    /** Visit IDs the supervisor can see reports for: visits in their zones + visits assigned to them (supervisor_id = me). */
    private function reportsForSupervisorQuery(Request $request)
    {
        $supervisorId = $request->user()->id;
        $areaIds = $this->areaIds($request);

        return Report::query()->where(function ($q) use ($supervisorId, $areaIds) {
            $q->where('supervisor_id', $supervisorId)
                ->orWhereHas('visit', function ($visitQuery) use ($supervisorId, $areaIds) {
                    $visitQuery->where('supervisor_id', $supervisorId);
                    if (! empty($areaIds)) {
                        $visitQuery->orWhereIn('area_id', $areaIds);
                    }
                });
        });
    }

    /**
     * Single dashboard API: profile (picture, name, id) + 3 counts only (team_members, active_visits, completed_visits). Nothing else.
     */
    public function dashboardSummary(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->load('employee');

        $query = $this->visitsQuery($request);
        $areaIds = $this->areaIds($request);

        $teamMembersCount = $this->teamMemberIdsInZones($areaIds)->count();

        $activeVisitsCount = (clone $query)
            ->whereIn('status', ['pending', 'scheduled', 'in_progress'])
            ->count();

        $completedVisitsCount = (clone $query)
            ->whereIn('status', ['completed', 'approved'])
            ->count();

        $escalatedJobsCount = $this->assignableVisitsQuery($request)->whereNotNull('escalated_at')->count();

        return response()->json([
            'success' => true,
            'data' => [
                'profile_picture' => $user->profile_picture,
                'profile_picture_url' => ProfilePictureUploadService::fullUrl($user->profile_picture),
                'name' => $user->name,
                'id' => $user->employee?->employee_id ?? ('SUP-' . $user->id),
                'team_members' => $teamMembersCount,
                'active_visits' => $activeVisitsCount,
                'completed_visits' => $completedVisitsCount,
                'escalated_jobs' => $escalatedJobsCount,
            ],
        ]);
    }

    public function dashboardKpis(Request $request): JsonResponse
    {
        $query = $this->visitsQuery($request);
        $today = Carbon::today();

        $stats = (clone $query)
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN DATE(completed_at) = ? THEN 1 ELSE 0 END) as completed_today', ['completed', $today->toDateString()])
            ->first();

        $total = (int) ($stats->total ?? 0);
        $completed = (int) ($stats->completed ?? 0);
        $completedToday = (int) ($stats->completed_today ?? 0);
        $completionRate = $total > 0 ? round(($completed / $total) * 100, 2) : 0;

        return response()->json([
            'success' => true,
            'data' => [
                'completed_today' => $completedToday,
                'completion_rate_percent' => $completionRate,
                'avg_response_minutes' => 0,
                'open_complaints' => 0,
            ],
        ]);
    }

    public function dashboardAlerts(Request $request): JsonResponse
    {
        $alerts = [];
        $tomorrow = Carbon::tomorrow();

        $overdue = $this->visitsQuery($request)
            ->whereDate('scheduled_date', '<', Carbon::today())
            ->whereNotIn('status', ['completed', 'approved', 'rejected'])
            ->count();
        if ($overdue > 0) {
            $alerts[] = ['type' => 'overdue_visits', 'count' => $overdue, 'message' => "{$overdue} visits are overdue."];
        }

        $upcoming = $this->visitsQuery($request)
            ->whereDate('scheduled_date', $tomorrow)
            ->count();
        if ($upcoming > 0) {
            $alerts[] = ['type' => 'upcoming_visits', 'count' => $upcoming, 'message' => "{$upcoming} visits scheduled for tomorrow."];
        }

        return response()->json(['success' => true, 'data' => $alerts]);
    }

    /**
     * Technicians linked to supervisor's zones at setup (area_technician). Client: "Technicians are linked to a Supervisor during setup."
     */
    private function teamMemberIdsInZones(array $areaIds): \Illuminate\Support\Collection
    {
        if (empty($areaIds)) {
            return collect();
        }
        return collect(DB::table('area_technician')->whereIn('area_id', $areaIds)->distinct()->pluck('user_id'));
    }

    /**
     * Single "My Team" API: technicians linked to supervisor's zones at setup (area_technician).
     * Returns: name, employee_id, status (Active/Break), current_activity, tasks (completed/total).
     * Empty data: supervisor has no assigned zones (area_supervisor), or zones have no technicians (area_technician). Assign via Admin Areas and Admin Supervisor Team.
     */
    public function myTeam(Request $request): JsonResponse
    {
        $areaIds = $this->areaIds($request);
        $now = Carbon::now();
        $today = $now->toDateString();

        if (empty($areaIds)) {
            return response()->json([
                'success' => true,
                'data' => [],
                'message' => 'No zones assigned to you. Ask admin to assign you to areas (Admin Areas).',
            ]);
        }

        $technicianIds = $this->teamMemberIdsInZones($areaIds);
        if ($technicianIds->isEmpty()) {
            return response()->json([
                'success' => true,
                'data' => [],
                'message' => 'No team members in your zones. Ask admin to add technicians to your areas (Admin Supervisor Team).',
            ]);
        }

        // Include all team members (active + inactive) so supervisor/AM/admin see status; assign flow still uses active() only
        $technicians = User::role('technician')
            ->whereIn('id', $technicianIds)
            ->with([
                'employee',
                'technicianAvailability',
                'visits' => fn ($q) => $q
                    ->whereIn('area_id', $areaIds)
                    ->where('status', 'in_progress')
                    ->select(['id', 'notes', 'area_id', 'status', 'technician_id', 'subscription_id'])
                    ->limit(1),
            ])
            ->withCount([
                'visits as tasks_total' => fn ($q) => $q->whereIn('area_id', $areaIds),
                'visits as tasks_completed' => fn ($q) => $q
                    ->whereIn('area_id', $areaIds)
                    ->whereIn('status', ['completed', 'approved']),
            ])
            ->get();

        $onLeaveIds = LeaveRequest::query()
            ->whereIn('user_id', $technicianIds)
            ->whereRaw('LOWER(status) = ?', ['approved'])
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->pluck('user_id')
            ->flip()
            ->all();

        $breaksByUser = TechnicianBreak::query()
            ->whereIn('user_id', $technicianIds)
            ->whereDate('date', $today)
            ->get()
            ->groupBy('user_id');

        $data = $technicians
            ->map(fn (User $u) => $this->mapTeamMemberToArray(
                $u,
                $areaIds,
                $now,
                $today,
                false,
                isset($onLeaveIds[$u->id]),
                $breaksByUser->get($u->id, collect())
            ))
            ->values()
            ->all();

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * GET /api/supervisor/team/{id} – Single team member detail + their jobs (in_progress, completed).
     * Member must be in supervisor's zones. Jobs include visits in supervisor's scope (areas or assigned by supervisor).
     */
    public function teamMemberShow(Request $request, int $id): JsonResponse
    {
        $areaIds = $this->areaIds($request);
        $technicianIds = $this->teamMemberIdsInZones($areaIds);
        if (! $technicianIds->contains($id)) {
            return response()->json(['success' => false, 'message' => 'Team member not found or not in your zones.'], 404);
        }

        $now = Carbon::now();
        $today = $now->toDateString();
        $u = User::role('technician')
            ->where('id', $id)
            ->with(['employee', 'technicianAvailability'])
            ->firstOrFail();

        $memberVisits = $this->memberVisitsQuery($request, $id)
            ->with(['subscription.client', 'area'])
            ->orderByDesc('scheduled_date')
            ->get();
        $u->setRelation('visits', $memberVisits);

        $data = $this->mapTeamMemberToArray($u, $areaIds, $now, $today, true);
        $data['email'] = $u->email;
        $data['phone'] = $u->phone;
        $data['emails'] = $this->supportsExtraContacts()
            ? array_values(array_filter((array) ($u->extra_emails ?? []), fn ($v) => is_string($v) && $v !== ''))
            : [];
        $data['phones'] = $this->supportsExtraContacts()
            ? array_values(array_filter((array) ($u->extra_phones ?? []), fn ($v) => is_string($v) && $v !== ''))
            : [];
        $data['jobs'] = $this->formatMemberJobsForResponse($memberVisits);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * POST /api/supervisor/team/{id}
     * Update one team member basic contact fields (name, email, phone).
     * Member must belong to supervisor's zones.
     */
    public function teamMemberUpdate(Request $request, int $id): JsonResponse
    {
        $areaIds = $this->areaIds($request);
        $technicianIds = $this->teamMemberIdsInZones($areaIds);
        if (! $technicianIds->contains($id)) {
            return response()->json(['success' => false, 'message' => 'Team member not found or not in your zones.'], 404);
        }

        $memberForRules = User::find($id);
        $memberRole = strtolower((string) ($memberForRules?->role ?? 'technician'));

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'email', 'max:255', UserCredentialRules::uniqueEmail($memberRole, $id)],
            'phone' => ['nullable', 'string', 'max:50', UserCredentialRules::uniquePhone($memberRole, $id)],
            'emails' => 'sometimes|array|min:1',
            'emails.*' => 'email|max:255',
            'phones' => 'sometimes|array|min:1',
            'phones.*' => 'string|max:50',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }
        if (! $request->hasAny(['name', 'email', 'phone', 'emails', 'phones'])) {
            return response()->json([
                'success' => false,
                'message' => 'Provide at least one field to update: name, email, phone, emails, or phones.',
            ], 422);
        }

        $member = User::role('technician')->where('id', $id)->firstOrFail();
        if ($request->has('name')) {
            $member->name = $request->input('name');
        }
        if ($request->has('email')) {
            $member->email = $request->input('email');
        }
        if ($request->has('phone')) {
            $member->phone = $request->input('phone') ?: null;
        }
        if ($this->supportsExtraContacts() && $request->has('emails')) {
            $emails = collect((array) $request->input('emails'))
                ->map(fn ($v) => is_string($v) ? trim($v) : '')
                ->filter(fn ($v) => $v !== '')
                ->unique()
                ->values()
                ->all();
            $member->extra_emails = $emails;
        }
        if ($this->supportsExtraContacts() && $request->has('phones')) {
            $phones = collect((array) $request->input('phones'))
                ->map(fn ($v) => is_string($v) ? trim($v) : '')
                ->filter(fn ($v) => $v !== '')
                ->unique()
                ->values()
                ->all();
            $member->extra_phones = $phones;
        }
        $member->save();

        return response()->json([
            'success' => true,
            'message' => 'Team member updated successfully.',
            'data' => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'phone' => $member->phone,
                'emails' => $this->supportsExtraContacts() ? ($member->extra_emails ?? []) : [],
                'phones' => $this->supportsExtraContacts() ? ($member->extra_phones ?? []) : [],
            ],
        ]);
    }

    /**
     * POST /api/supervisor/team/update
     * Bulk update team members (name/email/phone) in one request.
     */
    public function teamMembersBulkUpdate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'members' => 'required|array|min:1',
            'members.*.id' => 'required|integer|exists:users,id',
            'members.*.name' => 'sometimes|string|max:255',
            'members.*.email' => 'sometimes|email|max:255',
            'members.*.phone' => 'nullable|string|max:50',
            'members.*.emails' => 'sometimes|array|min:1',
            'members.*.emails.*' => 'email|max:255',
            'members.*.phones' => 'sometimes|array|min:1',
            'members.*.phones.*' => 'string|max:50',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $allowedIds = $this->teamMemberIdsInZones($this->areaIds($request))->values();
        $members = collect($request->input('members', []));

        foreach ($members as $index => $payload) {
            if (! collect($allowedIds)->contains((int) ($payload['id'] ?? 0))) {
                return response()->json([
                    'success' => false,
                    'message' => "Team member id {$payload['id']} is not in your zones.",
                ], 422);
            }
            if (! isset($payload['name']) && ! isset($payload['email']) && ! array_key_exists('phone', $payload) && ! isset($payload['emails']) && ! isset($payload['phones'])) {
                return response()->json([
                    'success' => false,
                    'message' => "members.$index must include at least one of: name, email, phone, emails, phones.",
                ], 422);
            }
        }

        $updated = [];
        DB::beginTransaction();
        try {
            foreach ($members as $payload) {
                $memberId = (int) $payload['id'];
                if (isset($payload['email'])) {
                    $emailExists = User::where('email', $payload['email'])->where('id', '!=', $memberId)->exists();
                    if ($emailExists) {
                        DB::rollBack();
                        return response()->json([
                            'success' => false,
                            'message' => "Email '{$payload['email']}' is already used by another user.",
                        ], 422);
                    }
                }

                $member = User::role('technician')->where('id', $memberId)->first();
                if (! $member) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => "Technician with id {$memberId} not found.",
                    ], 404);
                }

                if (isset($payload['name'])) {
                    $member->name = $payload['name'];
                }
                if (isset($payload['email'])) {
                    $member->email = $payload['email'];
                }
                if (array_key_exists('phone', $payload)) {
                    $newPhone = $payload['phone'] ?: null;
                    if ($newPhone !== null) {
                        $phoneExists = User::where('phone', $newPhone)
                            ->where('id', '!=', $memberId)
                            ->exists();
                        if ($phoneExists) {
                            DB::rollBack();
                            return response()->json([
                                'success' => false,
                                'message' => "Phone '{$newPhone}' is already used by another user.",
                            ], 422);
                        }
                    }
                    $member->phone = $newPhone;
                }
                if ($this->supportsExtraContacts() && isset($payload['emails'])) {
                    $member->extra_emails = collect((array) $payload['emails'])
                        ->map(fn ($v) => is_string($v) ? trim($v) : '')
                        ->filter(fn ($v) => $v !== '')
                        ->unique()
                        ->values()
                        ->all();
                }
                if ($this->supportsExtraContacts() && isset($payload['phones'])) {
                    $member->extra_phones = collect((array) $payload['phones'])
                        ->map(fn ($v) => is_string($v) ? trim($v) : '')
                        ->filter(fn ($v) => $v !== '')
                        ->unique()
                        ->values()
                        ->all();
                }
                $member->save();

                $updated[] = [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'phone' => $member->phone,
                    'emails' => $this->supportsExtraContacts() ? ($member->extra_emails ?? []) : [],
                    'phones' => $this->supportsExtraContacts() ? ($member->extra_phones ?? []) : [],
                ];
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'Team members updated successfully.',
            'data' => $updated,
        ]);
    }

    /**
     * Format member's visits as jobs list: in_progress and completed for supervisor team member detail.
     */
    private function formatMemberJobsForResponse(\Illuminate\Support\Collection $visits): array
    {
        $inProgress = $visits->where('status', 'in_progress')->values();
        $completed = $visits->whereIn('status', ['completed', 'approved'])->values();

        $format = function ($v) {
            $meta = $v->notes ? $this->parseVisitMetaFromNotes((string) $v->notes) : [];
            return [
                'visit_id' => $v->id,
                'status' => $v->status,
                'status_display' => \Illuminate\Support\Str::title(str_replace('_', ' ', $v->status ?? '')),
                'location' => $meta['farm_name'] ?? $v->subscription?->client?->name ?? $v->area?->name ?? null,
                'service' => $meta['service_name'] ?? ($v->subscription?->plan ? str_replace('_', ' ', (string) $v->subscription->plan) : null) ?? 'Visit',
                'scheduled_date' => $v->scheduled_date?->toDateString(),
                'completed_at' => $v->completed_at?->toIso8601String(),
                'duration_minutes' => $meta['duration_minutes'] ?? null,
            ];
        };

        return [
            'in_progress' => $inProgress->map($format)->values()->all(),
            'completed' => $completed->map($format)->values()->all(),
        ];
    }

    /**
     * GET /api/supervisor/team-stats
     * Team Stats: aggregate (visits_today, avg_duration_minutes, customer_rating, open_issues) + members (id, name, initial, completed, rating).
     */
    public function teamStats(Request $request): JsonResponse
    {
        $areaIds = $this->areaIds($request);
        $today = Carbon::today();

        if (empty($areaIds)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'visits_today' => 0,
                    'avg_duration_minutes' => 0,
                    'customer_rating' => 0,
                    'open_issues' => 0,
                    'members' => [],
                ],
                'message' => 'No zones assigned to you.',
            ]);
        }

        $baseVisits = $this->visitsQuery($request);
        $completedList = (clone $baseVisits)
            ->whereIn('status', ['completed', 'approved'])
            ->select(['id', 'technician_id', 'notes', 'started_at', 'completed_at'])
            ->get();

        $visitsToday = $completedList->filter(fn ($v) => $v->completed_at && $v->completed_at->isSameDay($today))->count();

        $durations = [];
        foreach ($completedList as $v) {
            if ($v->started_at && $v->completed_at) {
                $durations[] = (int) $v->started_at->diffInMinutes($v->completed_at);
            } else {
                $meta = $this->parseVisitMetaForStats((string) ($v->notes ?? ''));
                if (isset($meta['duration_minutes'])) {
                    $durations[] = (int) $meta['duration_minutes'];
                }
            }
        }
        $avgDurationMinutes = count($durations) > 0 ? (int) round(array_sum($durations) / count($durations)) : 0;

        $ratings = [];
        foreach ($completedList as $v) {
            $meta = $this->parseVisitMetaForStats((string) ($v->notes ?? ''));
            if (isset($meta['rating'])) {
                $ratings[] = (float) $meta['rating'];
            }
        }
        $customerRating = count($ratings) > 0 ? round(array_sum($ratings) / count($ratings), 1) : 0;

        $openIssues = Complaint::query()
            ->join('visits', 'complaints.visit_id', '=', 'visits.id')
            ->whereIn('visits.area_id', $areaIds)
            ->whereIn('complaints.status', ['pending', 'in_progress'])
            ->count();

        $technicianIds = $this->teamMemberIdsInZones($areaIds);
        $members = [];
        if ($technicianIds->isNotEmpty()) {
            $technicians = User::role('technician')->whereIn('id', $technicianIds)->get(['id', 'name', 'status']);
            $completedByTechnician = $completedList->groupBy('technician_id');
            foreach ($technicians as $u) {
                $memberVisits = $completedByTechnician->get($u->id, collect());
                $completed = $memberVisits->count();
                $memberRatings = [];
                foreach ($memberVisits as $v) {
                    $meta = $this->parseVisitMetaForStats((string) ($v->notes ?? ''));
                    if (isset($meta['rating'])) {
                        $memberRatings[] = (float) $meta['rating'];
                    }
                }
                $rating = count($memberRatings) > 0 ? round(array_sum($memberRatings) / count($memberRatings), 1) : 0;
                $initial = mb_substr(trim($u->name), 0, 1) ?: '?';
                $members[] = [
                    'id' => $u->id,
                    'name' => $u->name,
                    'initial' => mb_strtoupper($initial),
                    'completed' => $completed,
                    'rating' => $rating,
                    'account_status' => $u->status ?? 'active',
                ];
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'visits_today' => $visitsToday,
                'avg_duration_minutes' => $avgDurationMinutes,
                'customer_rating' => $customerRating,
                'open_issues' => $openIssues,
                'members' => $members,
            ],
        ]);
    }

    private function mapTeamMemberToArray(
        User $u,
        array $areaIds,
        Carbon $now,
        string $today,
        bool $useAllVisits = false,
        ?bool $onLeaveFromApproved = null,
        ?Collection $breaksForUser = null
    ): array {
        $visits = $useAllVisits ? $u->visits : $u->visits->whereIn('area_id', $areaIds);
        $totalTasks = $useAllVisits
            ? $visits->count()
            : (int) ($u->tasks_total ?? $visits->count());
        $completedTasks = $useAllVisits
            ? $visits->whereIn('status', ['completed', 'approved'])->count()
            : (int) ($u->tasks_completed ?? $visits->whereIn('status', ['completed', 'approved'])->count());
        $currentVisit = $visits->where('status', 'in_progress')->first();

        $accountStatus = $u->status ?? 'active';
        if ($onLeaveFromApproved === null) {
            $onLeaveFromApproved = LeaveRequest::where('user_id', $u->id)
                ->whereRaw('LOWER(status) = ?', ['approved'])
                ->where('start_date', '<=', $today)
                ->where('end_date', '>=', $today)
                ->exists();
        }
        if ($breaksForUser === null) {
            $breaksForUser = TechnicianBreak::where('user_id', $u->id)
                ->whereDate('date', $today)
                ->get();
        }
        $onBreak = $breaksForUser->contains(fn ($b) => $this->isTimeInBreak($now, $b->start_time ?? '', $b->end_time ?? ''));

        $status = $onLeaveFromApproved ? 'On leave' : ($accountStatus === 'inactive' ? 'Inactive' : ($onBreak ? 'Break' : 'Active'));
        $currentActivity = $onBreak ? 'On Break' : ($onLeaveFromApproved ? 'On leave' : ($accountStatus === 'inactive' ? 'Inactive' : null));
        if (! $onBreak && $currentVisit) {
            $meta = $currentVisit->notes ? $this->parseVisitMetaFromNotes((string) $currentVisit->notes) : [];
            $loc = $meta['farm_name'] ?? $currentVisit->area?->name ?? $currentVisit->subscription?->client?->name ?? 'Visit';
            $svc = $meta['service_name'] ?? ($currentVisit->subscription?->plan ? str_replace('_', ' ', (string) $currentVisit->subscription->plan) : null) ?? '';
            $currentActivity = $svc ? "{$loc} - {$svc}" : $loc;
        }
        $currentActivity = $currentActivity ?? ($status === 'On leave' ? 'On leave' : ($status === 'Break' ? 'On Break' : '—'));

        return [
            'id' => $u->id,
            'name' => $u->name,
            'employee_id' => $u->employee?->employee_id ?? ('TECH-' . $u->id),
            'profile_picture_url' => $u->profile_picture_url,
            'status' => $status,
            'account_status' => $accountStatus,
            'on_leave' => $onLeaveFromApproved,
            'current_activity' => $currentActivity,
            'tasks_completed' => $completedTasks,
            'tasks_total' => $totalTasks,
            'tasks_display' => $totalTasks > 0 ? "{$completedTasks}/{$totalTasks}" : '0/0',
        ];
    }

    /** Check if technician has approved leave covering the given date (Y-m-d). Used to block assignment on leave dates. */
    private function isTechnicianOnLeave(int $userId, ?string $date): bool
    {
        if (! $date) {
            return false;
        }
        return LeaveRequest::where('user_id', $userId)
            ->whereRaw('LOWER(status) = ?', ['approved'])
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->exists();
    }

    /**
     * Resolves who actually gets the visit given the supervisor's requested technician.
     *
     * If the requested technician has a scheduling conflict at the visit's own
     * scheduled_time (only checked when the visit has one — date-only visits have
     * nothing to conflict on): without override, returns an error so the supervisor
     * sees "this technician's slot is booked" instead of silently double-booking them.
     * With override=true, falls back to the next active, non-conflicting technician
     * in the given zones (same candidate pool VisitOfferService's auto-dispatch uses).
     *
     * @param  array<int>  $areaIds
     * @return array{technician: User, auto_reassigned: bool, requested_technician_id?: int}|array{error: string}
     */
    private function resolveTechnicianForAssignment(
        User $requestedTechnician,
        Visit $visit,
        array $areaIds,
        bool $override
    ): array {
        $date = $visit->scheduled_date?->toDateString();
        $time = $visit->scheduled_time;

        if (! $date || ! $time || ! JobSchedulingService::hasTechnicianConflict(
            $requestedTechnician->id, $date, $time, $visit->id, $visit->duration_minutes
        )) {
            return ['technician' => $requestedTechnician, 'auto_reassigned' => false];
        }

        if (! $override) {
            return ['error' => 'Selected technician has no available slots at this date and time — all their slots are booked. Choose another technician, or resend with override=true to auto-assign the next available technician.'];
        }

        $candidates = User::role('technician')->active()
            ->where('id', '!=', $requestedTechnician->id)
            ->when(! empty($areaIds), fn ($q) => $q->whereHas('assignedAreas', fn ($qa) => $qa->whereIn('areas.id', $areaIds)))
            ->orderBy('name')
            ->get();

        foreach ($candidates as $candidate) {
            if (! JobSchedulingService::hasTechnicianConflict($candidate->id, $date, $time, $visit->id, $visit->duration_minutes)) {
                return ['technician' => $candidate, 'auto_reassigned' => true, 'requested_technician_id' => $requestedTechnician->id];
            }
        }

        return ['error' => 'All slots are booked for this technician, and no other technician in your zones is available at this date and time either.'];
    }

    private function isTimeInBreak(Carbon $now, string $startTime, string $endTime): bool
    {
        if ($startTime === '' || $endTime === '') {
            return false;
        }
        $start = Carbon::parse($now->toDateString() . ' ' . $startTime);
        $end = Carbon::parse($now->toDateString() . ' ' . $endTime);
        return $now->between($start, $end);
    }

    /**
     * GET /api/supervisor/technician-signup-requests
     * Pending technician signup requests for supervisor's areas.
     */
    public function technicianSignupRequests(Request $request): JsonResponse
    {
        $areaIds = $this->areaIds($request);
        if (empty($areaIds)) {
            return response()->json([
                'success' => true,
                'data' => [],
                'message' => 'No zones assigned to you.',
            ]);
        }

        $requests = TechnicianSignupRequest::query()
            ->where('status', 'pending')
            ->whereIn('area_id', $areaIds)
            ->with('area:id,name')
            ->latest()
            ->get()
            ->map(fn (TechnicianSignupRequest $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'email' => $r->email,
                'phone' => $r->phone,
                'service_area' => $r->service_area,
                'area' => $r->area ? ['id' => $r->area->id, 'name' => $r->area->name] : null,
                'created_at' => $r->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => $requests,
        ]);
    }

    /**
     * POST /api/supervisor/technician-signup-requests/{id}/confirm
     * Supervisor approves a signup request and creates technician account.
     */
    public function technicianSignupRequestConfirm(Request $request, int $id): JsonResponse
    {
        $areaIds = $this->areaIds($request);
        $signup = TechnicianSignupRequest::query()
            ->where('id', $id)
            ->where('status', 'pending')
            ->whereIn('area_id', $areaIds)
            ->first();
        if (! $signup) {
            return response()->json(['success' => false, 'message' => 'Signup request not found.'], 404);
        }

        if (
            User::where('role', 'technician')->where('email', $signup->email)->exists()
            || User::where('role', 'technician')->where('phone', $signup->phone)->exists()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'A user with this email or phone already exists.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $user = User::create([
                'name' => $signup->name,
                'email' => $signup->email,
                'phone' => $signup->phone,
                'password' => $signup->password,
                'role' => 'technician',
                'status' => 'active',
            ]);
            $user->assignRole('technician');

            Employee::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'employee_id' => 'TECH-' . $user->id,
                    'phone' => $signup->phone,
                    'designation' => 'Technician',
                    'region' => $signup->service_area,
                    'service_areas' => [$signup->service_area],
                ]
            );

            $assignAreaId = $signup->area_id;
            if ($assignAreaId !== null) {
                DB::table('area_technician')->updateOrInsert(
                    ['area_id' => $assignAreaId, 'user_id' => $user->id],
                    ['updated_at' => now(), 'created_at' => now()]
                );
            }

            $signup->status = 'approved';
            $signup->reviewed_by = $request->user()->id;
            $signup->reviewed_at = now();
            $signup->user_id = $user->id;
            $signup->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'Technician signup request approved.',
            'data' => [
                'request_id' => $signup->id,
                'status' => $signup->status,
                'user_id' => $signup->user_id,
            ],
        ]);
    }

    /**
     * POST /api/supervisor/technician-signup-requests/{id}/cancel
     * Supervisor rejects/cancels a pending signup request.
     */
    public function technicianSignupRequestCancel(Request $request, int $id): JsonResponse
    {
        $areaIds = $this->areaIds($request);
        $signup = TechnicianSignupRequest::query()
            ->where('id', $id)
            ->where('status', 'pending')
            ->whereIn('area_id', $areaIds)
            ->first();
        if (! $signup) {
            return response()->json(['success' => false, 'message' => 'Signup request not found.'], 404);
        }

        $signup->status = 'cancelled';
        $signup->reviewed_by = $request->user()->id;
        $signup->reviewed_at = now();
        $signup->review_note = $request->input('reason');
        $signup->save();

        return response()->json([
            'success' => true,
            'message' => 'Technician signup request cancelled.',
            'data' => [
                'request_id' => $signup->id,
                'status' => $signup->status,
            ],
        ]);
    }

    /**
     * Pending assignments: unassigned, pending/scheduled, or escalated to supervisor (after 2-3 auto-dispatch failures).
     * Returns paginated data. Message explains when list is empty (no zones vs no assignable visits).
     *
     * Only jobs this supervisor has already Accepted/claimed appear here (Assign Tasks).
     * Unclaimed pool jobs: GET /api/supervisor/assignments/new
     */
    public function assignmentsPending(Request $request): JsonResponse
    {
        $areaIds = $this->areaIds($request);

        $pending = $this->assignableVisitsQuery($request)
            ->select([
                'id', 'notes', 'scheduled_date', 'scheduled_time', 'duration_minutes', 'status', 'price', 'technician_id',
                'supervisor_id', 'area_id', 'order_id', 'order_item_id', 'escalated_at', 'created_at', 'accept_by',
            ])
            ->with('supervisor:id,name')
            ->orderByRaw('escalated_at IS NOT NULL DESC')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->get('per_page', 30), 1), 50));

        $pending->getCollection()->transform(function ($visit) {
            return $this->formatAssignmentListItem($visit);
        });

        $message = null;
        if ($pending->isEmpty()) {
            $message = empty($areaIds)
                ? 'No zones assigned to you. Ask admin to assign you to areas (Admin Areas) so you can see and assign visits.'
                : 'No accepted jobs to assign yet. Accept a job from New Jobs first (POST /assignments/{id}/claim).';
        }

        return response()->json(array_filter([
            'success' => true,
            'data' => $pending,
            'message' => $message,
        ]));
    }

    /**
     * GET /api/supervisor/assignments/new
     * Dashboard "New Jobs": unclaimed jobs in my areas (Accept / Reject).
     */
    public function assignmentsNewJobs(Request $request): JsonResponse
    {
        $areaIds = $this->areaIds($request);

        // Old visits sometimes have supervisor_id null but area_id null — they never
        // match whereIn(area_id). Repair from the linked order before listing.
        OrderToVisitDispatcher::repairUnclaimedVisitsMissingAreaId();

        $pending = $this->newJobsQuery($request)
            ->select([
                'id', 'notes', 'scheduled_date', 'scheduled_time', 'duration_minutes', 'status', 'price', 'technician_id',
                'supervisor_id', 'area_id', 'order_id', 'order_item_id', 'escalated_at', 'created_at', 'accept_by',
            ])
            ->with(['supervisor:id,name', 'area:id,name,location'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->get('per_page', 30), 1), 50));

        $pending->getCollection()->transform(function ($visit) {
            $visit = $this->formatAssignmentListItem($visit);
            $visit->can_claim = true;
            $visit->is_unclaimed = true;
            $visit->can_reject = true;

            return $visit;
        });

        $message = null;
        if ($pending->isEmpty()) {
            $message = empty($areaIds)
                ? 'No zones assigned to you. Ask admin to assign you to areas.'
                : 'No new jobs in your zones right now.';
        }

        return response()->json(array_filter([
            'success' => true,
            'data' => $pending,
            'message' => $message,
        ]));
    }

    private function formatAssignmentListItem($visit)
    {
        $visit->loadMissing(['area:id,name,location', 'order.shippingAddress', 'order.user', 'orderItem.product']);
        $visit = OrderToVisitDispatcher::syncVisitScheduleFromLinkedOrder($visit);
        $visit->loadMissing(['area:id,name,location', 'order.shippingAddress', 'order.user', 'orderItem.product']);

        $visit->makeHidden(['subscription_id', 'subscription']);
        $meta = $this->resolveAssignmentDisplayMeta($visit);
        $visit = $this->syncAndApplyVisitScheduleFields($visit);
        $visit->title = $meta['farm_name'] ?? ('Task #'.$visit->id);
        $visit->service_name = $meta['service_name'] ?? null;
        $visit->location = $meta['location'] ?? ($visit->area?->location ?: $visit->area?->name);
        $visit->area_id = $visit->area_id !== null ? (int) $visit->area_id : null;
        $visit->area_name = $visit->area?->name;
        $visit->duration_minutes = $visit->duration_minutes ?? $meta['duration_minutes'] ?? null;
        $visit->price_display = $visit->price !== null
            ? 'AED '.number_format((float) $visit->price, 2)
            : ($meta['price_display'] ?? null);
        $visit->supervisor_name = $visit->supervisor?->name ?? null;
        $visit->address = $meta['address'] ?? $visit->location;
        $visit->client_name = $meta['client_name'] ?? null;
        $visit->client_email = $meta['client_email'] ?? null;
        $visit->client_phone = $meta['client_phone'] ?? null;
        $visit->is_unclaimed = $visit->supervisor_id === null;
        $visit->can_claim = $visit->supervisor_id === null;
        $visit->makeHidden(['supervisor', 'area']);

        return $visit;
    }

    /**
     * GET /api/supervisor/assignments/{id}
     * Single assignment detail (same shape as one item from the list) + subscription + customer who ordered the service.
     */
    public function assignmentsShow(Request $request, int $id): JsonResponse
    {
        $visit = $this->editableAssignmentVisitsQuery($request)
            ->with([
                'supervisor',
                'technician',
                'subscription.client',
                'area:id,name,location',
                'order.user',
                'order.shippingAddress',
                'order.items.product.primaryImage',
                'orderItem.product.primaryImage',
            ])
            ->find($id);
        if (! $visit) {
            return response()->json(['success' => false, 'message' => 'Assignment not found.'], 404);
        }

        $visit = OrderToVisitDispatcher::syncVisitScheduleFromLinkedOrder($visit);
        $visit->loadMissing(['order.user', 'order.shippingAddress', 'order.items.product.primaryImage', 'orderItem.product.primaryImage', 'area']);

        $sub = $visit->subscription;
        $client = $sub?->client;
        $meta = $this->resolveAssignmentDisplayMeta($visit);
        $visit = $this->syncAndApplyVisitScheduleFields($visit);

        $visit->title = $meta['farm_name'] ?? ('Task #'.$visit->id);
        $visit->service_name = $meta['service_name'] ?? null;
        $visit->location = $meta['location'] ?? ($visit->area?->location ?: $visit->area?->name);
        $visit->area_id = $visit->area_id !== null ? (int) $visit->area_id : null;
        $visit->area_name = $visit->area?->name;
        $visit->duration_minutes = $visit->duration_minutes ?? $meta['duration_minutes'] ?? null;
        $visit->price_display = $visit->price !== null
            ? 'AED '.number_format((float) $visit->price, 2)
            : ($meta['price_display'] ?? null);
        $visit->supervisor_name = $visit->supervisor?->name ?? null;
        $visit->address = $meta['address'] ?? $visit->location;
        $visit->client_name = $meta['client_name'] ?? null;
        $visit->client_email = $meta['client_email'] ?? null;
        $visit->client_phone = $meta['client_phone'] ?? null;
        $visit->is_unclaimed = $visit->supervisor_id === null;
        $visit->can_claim = $visit->supervisor_id === null;
        $visit->can_reject = $visit->supervisor_id === null;

        $orderUser = $visit->order?->user;
        $visit->customer = $client ? [
            'id' => $client->id,
            'name' => $client->name,
            'email' => $client->email,
            'phone' => $client->phone ?? null,
            'profile_picture_url' => $client->profile_picture_url ?? null,
        ] : [
            'id' => $orderUser?->id,
            'name' => $meta['client_name'] ?? $orderUser?->name,
            'email' => $meta['client_email'] ?? $orderUser?->email,
            'phone' => $meta['client_phone'] ?? ($orderUser?->phone ?? null),
            'profile_picture_url' => $orderUser?->profile_picture_url ?? null,
        ];

        $visit->subscription = $sub ? [
            'id' => $sub->id,
            'plan' => $sub->plan,
            'start_date' => $sub->start_date?->format('Y-m-d'),
            'end_date' => $sub->end_date?->format('Y-m-d'),
            'amount' => $sub->amount !== null ? (float) $sub->amount : null,
            'payment_status' => $sub->payment_status ?? null,
            'total_visits' => $sub->total_visits ?? null,
            'completed_visits' => $sub->completed_visits ?? null,
            'client' => $client ? [
                'id' => $client->id,
                'name' => $client->name,
                'email' => $client->email,
                'phone' => $client->phone ?? null,
                'profile_picture_url' => $client->profile_picture_url ?? null,
            ] : null,
        ] : null;

        $linkedOrder = $visit->order;
        if (! $linkedOrder && $visit->order_id) {
            $linkedOrder = Order::query()
                ->with(['user', 'shippingAddress', 'items.product.primaryImage'])
                ->find((int) $visit->order_id);
        }

        $linkedItem = $this->resolveVisitLinkedOrderItem($visit, $linkedOrder);
        $productPayload = $this->mapAssignmentProductForApi($linkedItem?->product, $linkedItem);
        $orderPayload = $linkedOrder ? $this->mapAssignmentOrderForApi($linkedOrder, $visit) : null;

        $visit->unsetRelation('order');
        $visit->unsetRelation('orderItem');
        $visit->setAttribute('order', $orderPayload);
        $visit->setAttribute('product', $productPayload);
        if ($linkedItem) {
            $visit->setAttribute('order_item', $this->mapAssignmentOrderItemForApi($linkedItem));
        }

        if (is_array($productPayload)) {
            $productName = trim((string) ($productPayload['name'] ?? ''));
            if ($productName !== '') {
                $visit->title = $productName;
                $visit->product_name = $productName;
            }
            $productDescription = trim(strip_tags((string) ($productPayload['description'] ?? '')));
            if ($productDescription !== '') {
                $visit->service_name = $productDescription;
            } elseif ($productName !== '' && ($visit->service_name === null || $visit->service_name === '' || strcasecmp((string) $visit->service_name, 'Order Service') === 0)) {
                $visit->service_name = $productName;
            }
        }

        $visit->order_id = $visit->order_id !== null ? (int) $visit->order_id : ($orderPayload['id'] ?? null);
        $visit->order_number = $orderPayload['order_number'] ?? null;

        $visit->makeHidden(['supervisor', 'technician', 'area', 'subscription_id']);

        return response()->json([
            'success' => true,
            'data' => $visit,
        ]);
    }

    /**
     * GET /api/supervisor/assign-tasks
     * Assign Tasks screen: team_members (same as GET /team) + available_tasks (same as GET /assignments first page).
     */
    public function assignTasksPage(Request $request): JsonResponse
    {
        $teamResponse = $this->myTeam($request);
        $teamData = $teamResponse->getData(true);
        $team_members = $teamData['data'] ?? [];

        $pending = $this->assignableVisitsQuery($request)
                ->select([
                    'id', 'notes', 'scheduled_date', 'scheduled_time', 'duration_minutes', 'status', 'price', 'technician_id',
                    'supervisor_id', 'area_id', 'order_id', 'order_item_id', 'escalated_at', 'created_at', 'accept_by',
                ])
                ->with('supervisor:id,name')
                ->orderByRaw('escalated_at IS NOT NULL DESC')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(min(max((int) $request->get('per_page', 30), 1), 50));
            $pending->getCollection()->transform(function ($visit) {
                return $this->formatAssignmentListItem($visit);
            });
        $available_tasks = $pending->getCollection()->values()->all();

        return response()->json([
            'success' => true,
            'data' => [
                'team_members' => $team_members,
                'available_tasks' => $available_tasks,
            ],
        ]);
    }

    /**
     * POST /api/supervisor/assignments/{id}/claim
     * First supervisor in the area to claim owns the job; others lose it from their list.
     */
    public function assignmentsClaim(Request $request, int $id): JsonResponse
    {
        $areaIds = $this->areaIds($request);
        $supervisorId = (int) $request->user()->id;

        try {
            $visit = DB::transaction(function () use ($id, $areaIds, $supervisorId) {
                $visit = Visit::query()->whereKey($id)->lockForUpdate()->first();
                if (! $visit) {
                    return null;
                }

                $inMyArea = $visit->area_id && in_array((int) $visit->area_id, array_map('intval', $areaIds), true);
                $alreadyMine = (int) ($visit->supervisor_id ?? 0) === $supervisorId;

                if (! $alreadyMine && ! $inMyArea) {
                    return 'forbidden';
                }

                if ($visit->supervisor_id !== null && (int) $visit->supervisor_id !== $supervisorId) {
                    return 'taken';
                }

                $status = strtolower(trim((string) ($visit->status ?? '')));
                if ($visit->supervisor_id === null && $status !== 'pending') {
                    return 'not_pending';
                }

                if ($visit->supervisor_id === null) {
                    $visit->supervisor_id = $supervisorId;
                    // Keep visit status pending until a technician is assigned;
                    // order tracking moves to "confirmed" via VisitOrderTrackingSync.
                    $visit->save();
                }

                return $visit->fresh(['supervisor:id,name', 'technician:id,name']);
            });
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Could not claim this job. Please try again.',
            ], 500);
        }

        if ($visit === null) {
            return response()->json(['success' => false, 'message' => 'Assignment not found.'], 404);
        }
        if ($visit === 'forbidden') {
            return response()->json(['success' => false, 'message' => 'This job is not in your zones.'], 403);
        }
        if ($visit === 'taken') {
            return response()->json([
                'success' => false,
                'message' => 'This job was already accepted by another supervisor.',
            ], 409);
        }
        if ($visit === 'not_pending') {
            return response()->json([
                'success' => false,
                'message' => 'Only pending jobs can be accepted from New Jobs.',
            ], 422);
        }

        VisitOrderTrackingSync::syncFromVisit($visit);

        Visit::clearUnclaimedJobNotifications((int) $visit->id);
        VisitSupervisorDecline::query()->where('visit_id', (int) $visit->id)->delete();

        $meta = $this->parseVisitMetaFromNotes(
            (string) ($visit->notes ?? ''),
            $visit->order_id ? (int) $visit->order_id : null
        );
        $visit = $this->syncAndApplyVisitScheduleFields($visit);

        return response()->json([
            'success' => true,
            'message' => 'Job accepted. You can now assign a technician.',
            'data' => [
                'id' => $visit->id,
                'title' => $meta['farm_name'] ?? ('Task #'.$visit->id),
                'status' => $visit->status,
                'supervisor_id' => $visit->supervisor_id,
                'supervisor_name' => $visit->supervisor?->name,
                'can_claim' => false,
                'is_unclaimed' => false,
                'date' => $visit->date ?? $visit->scheduled_date?->toDateString(),
                'time_slot' => $visit->time_slot ?? null,
            ],
        ]);
    }

    /**
     * POST /api/supervisor/assignments/{id}/reject
     * Decline an unclaimed New Job for myself only. Other area supervisors still see it.
     */
    public function assignmentsReject(Request $request, int $id): JsonResponse
    {
        $areaIds = $this->areaIds($request);
        $supervisorId = (int) $request->user()->id;

        $visit = Visit::query()->whereKey($id)->first();
        if (! $visit) {
            return response()->json(['success' => false, 'message' => 'Assignment not found.'], 404);
        }

        $inMyArea = $visit->area_id && in_array((int) $visit->area_id, array_map('intval', $areaIds), true);
        if (! $inMyArea) {
            return response()->json(['success' => false, 'message' => 'This job is not in your zones.'], 403);
        }

        if ($visit->supervisor_id !== null) {
            if ((int) $visit->supervisor_id === $supervisorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'You already accepted this job. Unassign/reassign instead of rejecting.',
                ], 422);
            }

            return response()->json([
                'success' => false,
                'message' => 'This job was already accepted by another supervisor.',
            ], 409);
        }

        VisitSupervisorDecline::query()->firstOrCreate([
            'visit_id' => $visit->id,
            'supervisor_id' => $supervisorId,
        ]);

        // Remove this supervisor's unclaimed inbox notification for this visit only.
        try {
            DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $supervisorId)
                ->where(function ($q) use ($visit) {
                    $q->where(function ($inner) use ($visit) {
                        $inner->where('data->meta->type', 'supervisor_new_zone_job_unclaimed')
                            ->where('data->meta->visit_id', $visit->id);
                    })->orWhere(function ($inner) use ($visit) {
                        $inner->where('data->type', 'supervisor_new_zone_job_unclaimed')
                            ->where('data->visit_id', $visit->id);
                    });
                })
                ->delete();
        } catch (\Throwable $e) {
            // non-blocking
        }

        return response()->json([
            'success' => true,
            'message' => 'Job declined. It will stay available for other supervisors in this area.',
            'data' => [
                'id' => $visit->id,
                'declined' => true,
            ],
        ]);
    }

    /**
     * POST /api/supervisor/assignments/{id}
     * Simple URL: id = task/visit id. Assign task to technician or update assignment.
     * Body: technician_id (required to assign), scheduled_date (optional). No visit_id or notes in body.
     * Example: POST /api/supervisor/assignments/44 with {"technician_id": 3}
     */
    public function assignmentsAssignOrUpdate(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'technician_id' => 'nullable|integer|exists:users,id',
            'scheduled_date' => 'nullable|date',
            'override' => 'nullable|in:0,1,true,false',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $visit = $this->editableAssignmentVisitsQuery($request)->find($id);
        if (! $visit) {
            return response()->json([
                'success' => false,
                'message' => 'Assignment not found or already claimed by another supervisor.',
            ], 404);
        }

        // Auto-claim when assigning a technician from the unclaimed pool.
        if ($visit->supervisor_id === null) {
            $visit->supervisor_id = $request->user()->id;
            $visit->save();
            VisitOrderTrackingSync::syncFromVisit($visit);
            Visit::clearUnclaimedJobNotifications((int) $visit->id);
            VisitSupervisorDecline::query()->where('visit_id', (int) $visit->id)->delete();
        } elseif ((int) $visit->supervisor_id !== (int) $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'This job was already accepted by another supervisor.',
            ], 409);
        }

        if ($request->filled('technician_id')) {
            if ($visit->status === 'pending_acceptance' && $visit->accept_by && Carbon::parse($visit->accept_by)->isFuture()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This job is already offered to a technician. You can assign it to someone else only after they reject it or the acceptance time (accept_by) expires.',
                ], 422);
            }
            $requestedTechnician = User::role('technician')->active()->find((int) $request->input('technician_id'));
            if (! $requestedTechnician) {
                return response()->json(['success' => false, 'message' => 'Technician not found or inactive. Only active technicians can be assigned.'], 404);
            }
            $areaIds = $this->areaIds($request);
            if (! empty($areaIds) && ! $requestedTechnician->assignedAreas()->whereIn('areas.id', $areaIds)->exists()) {
                return response()->json(['success' => false, 'message' => 'Technician is not in your assigned zones. Choose a team member from your zones.'], 422);
            }
            $scheduledDate = $visit->scheduled_date?->toDateString() ?? $request->input('scheduled_date') ?? Carbon::today()->toDateString();
            if ($this->isTechnicianOnLeave($requestedTechnician->id, $scheduledDate)) {
                return response()->json(['success' => false, 'message' => 'Technician is on leave for this date. Choose someone else.'], 422);
            }
            $resolved = $this->resolveTechnicianForAssignment($requestedTechnician, $visit, $areaIds, $request->boolean('override'));
            if (isset($resolved['error'])) {
                return response()->json(['success' => false, 'message' => $resolved['error']], 422);
            }
            $technician = $resolved['technician'];
            $visit->supervisor_id = $request->user()->id;
            $visit->escalated_at = null;
            $visit->offer_count = 0;
            $visit->technician_id = $technician->id;
            if (! $visit->area_id && ! empty($areaIds)) {
                $techAreaId = $technician->assignedAreas()->whereIn('areas.id', $areaIds)->value('areas.id');
                if ($techAreaId) {
                    $visit->area_id = $techAreaId;
                } else {
                    $visit->area_id = $areaIds[0];
                }
            }
            if ($request->filled('scheduled_date')) {
                $visit->scheduled_date = $request->input('scheduled_date');
            }
            VisitOfferService::offerToTechnician($visit, $technician->id);
            $visit->load(['technician']);

            return response()->json(array_filter([
                'success' => true,
                'message' => $resolved['auto_reassigned']
                    ? 'Requested technician had no available slots, so the job was offered to ' . $technician->name . ' instead. They have ' . VisitOfferService::ACCEPT_MINUTES . ' minutes to accept.'
                    : 'Job offered to technician. They have ' . VisitOfferService::ACCEPT_MINUTES . ' minutes to accept.',
                'auto_reassigned' => $resolved['auto_reassigned'] ?: null,
                'requested_technician_id' => $resolved['requested_technician_id'] ?? null,
                'data' => $visit->makeHidden(['subscription_id', 'area_id', 'subscription', 'area']),
                'accept_by' => $visit->accept_by?->toIso8601String(),
            ], fn ($v) => $v !== null), 200);
        }

        if ($request->filled('scheduled_date')) {
            $visit->scheduled_date = $request->input('scheduled_date');
            $visit->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Assignment updated.',
            'data' => $visit->makeHidden(['subscription_id', 'area_id', 'subscription', 'area']),
        ]);
    }

    public function assignmentsStore(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'visit_id' => 'required|integer|exists:visits,id',
            'technician_id' => 'required|integer|exists:users,id',
            'scheduled_date' => 'nullable|date',
            'note' => 'nullable|string|max:1000',
            'override' => 'nullable|in:0,1,true,false',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $visit = $this->assignableVisitsQuery($request)->findOrFail((int) $request->input('visit_id'));
        if ($visit->status === 'pending_acceptance' && $visit->accept_by && Carbon::parse($visit->accept_by)->isFuture()) {
            return response()->json([
                'success' => false,
                'message' => 'This job is already offered to a technician. You can assign it to someone else only after they reject it or the acceptance time (accept_by) expires.',
            ], 422);
        }
        $requestedTechnician = User::role('technician')->active()->find((int) $request->input('technician_id'));
        if (! $requestedTechnician) {
            return response()->json(['success' => false, 'message' => 'Technician not found or inactive. Only active technicians can be assigned.'], 404);
        }
        $areaIds = $this->areaIds($request);
        if (! empty($areaIds) && ! $requestedTechnician->assignedAreas()->whereIn('areas.id', $areaIds)->exists()) {
            return response()->json(['success' => false, 'message' => 'Technician is not in your assigned zones. Choose a team member from your zones.'], 422);
        }
        $scheduledDate = $visit->scheduled_date?->toDateString() ?? $request->input('scheduled_date') ?? Carbon::today()->toDateString();
        if ($this->isTechnicianOnLeave($requestedTechnician->id, $scheduledDate)) {
            return response()->json(['success' => false, 'message' => 'Technician is on leave for this date. Choose someone else.'], 422);
        }
        $resolved = $this->resolveTechnicianForAssignment($requestedTechnician, $visit, $areaIds, $request->boolean('override'));
        if (isset($resolved['error'])) {
            return response()->json(['success' => false, 'message' => $resolved['error']], 422);
        }
        $technician = $resolved['technician'];

        $visit->supervisor_id = $request->user()->id;
        $visit->escalated_at = null;
        $visit->offer_count = 0;
        $visit->technician_id = $technician->id;
        if (! $visit->area_id && ! empty($areaIds)) {
            $techAreaId = $technician->assignedAreas()->whereIn('areas.id', $areaIds)->value('areas.id');
            $visit->area_id = $techAreaId ?: $areaIds[0];
        }
        if ($request->filled('scheduled_date')) {
            $visit->scheduled_date = $request->input('scheduled_date');
        }
        if ($request->filled('note')) {
            $visit->notes = trim(($visit->notes ? $visit->notes . PHP_EOL : '') . $request->input('note'));
        }
        VisitOfferService::offerToTechnician($visit, $technician->id);
        $visit->load(['technician']);

        return response()->json(array_filter([
            'success' => true,
            'message' => $resolved['auto_reassigned']
                ? 'Requested technician had no available slots, so the job was offered to ' . $technician->name . ' instead. They have ' . VisitOfferService::ACCEPT_MINUTES . ' minutes to accept.'
                : 'Job offered to technician. They have ' . VisitOfferService::ACCEPT_MINUTES . ' minutes to accept.',
            'auto_reassigned' => $resolved['auto_reassigned'] ?: null,
            'requested_technician_id' => $resolved['requested_technician_id'] ?? null,
            'data' => $visit->makeHidden(['subscription_id', 'area_id', 'subscription', 'area']),
            'accept_by' => $visit->accept_by?->toIso8601String(),
        ], fn ($v) => $v !== null), 201);
    }

    public function assignmentsUpdate(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'technician_id' => 'nullable|integer|exists:users,id',
            'scheduled_date' => 'nullable|date',
            'note' => 'nullable|string|max:1000',
            'override' => 'nullable|in:0,1,true,false',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $visit = $this->editableAssignmentVisitsQuery($request)->findOrFail($id);
        $autoReassigned = false;
        $requestedTechnicianId = null;
        $assignedTechnicianName = null;

        if ($request->filled('technician_id')) {
            $requestedTechnician = User::role('technician')->active()->find((int) $request->input('technician_id'));
            if (! $requestedTechnician) {
                return response()->json(['success' => false, 'message' => 'Technician not found or inactive. Only active technicians can be assigned.'], 404);
            }
            $areaIds = $this->areaIds($request);
            if (! empty($areaIds) && ! $requestedTechnician->assignedAreas()->whereIn('areas.id', $areaIds)->exists()) {
                return response()->json(['success' => false, 'message' => 'Technician is not in your assigned zones. Choose a team member from your zones.'], 422);
            }
            $scheduledDate = $visit->scheduled_date?->toDateString() ?? $request->input('scheduled_date') ?? Carbon::today()->toDateString();
            if ($this->isTechnicianOnLeave($requestedTechnician->id, $scheduledDate)) {
                return response()->json(['success' => false, 'message' => 'Technician is on leave for this date. Choose someone else.'], 422);
            }
            $resolved = $this->resolveTechnicianForAssignment($requestedTechnician, $visit, $areaIds, $request->boolean('override'));
            if (isset($resolved['error'])) {
                return response()->json(['success' => false, 'message' => $resolved['error']], 422);
            }
            $technician = $resolved['technician'];
            $autoReassigned = $resolved['auto_reassigned'];
            $requestedTechnicianId = $resolved['requested_technician_id'] ?? null;
            $assignedTechnicianName = $technician->name;
            $visit->technician_id = $technician->id;
            $visit->supervisor_id = $request->user()->id;
            $visit->escalated_at = null;
            if (! $visit->area_id && ! empty($areaIds)) {
                $techAreaId = $technician->assignedAreas()->whereIn('areas.id', $areaIds)->value('areas.id');
                $visit->area_id = $techAreaId ?: $areaIds[0];
            }
        }
        if ($request->filled('scheduled_date')) {
            $visit->scheduled_date = $request->input('scheduled_date');
        }
        if ($request->filled('note')) {
            $visit->notes = trim(($visit->notes ? $visit->notes . PHP_EOL : '') . $request->input('note'));
        }
        $visit->save();

        return response()->json(array_filter([
            'success' => true,
            'message' => $autoReassigned
                ? 'Requested technician had no available slots, so the visit was reassigned to ' . $assignedTechnicianName . ' instead.'
                : 'Assignment updated successfully.',
            'auto_reassigned' => $autoReassigned ?: null,
            'requested_technician_id' => $requestedTechnicianId,
            'data' => $visit,
        ], fn ($v) => $v !== null));
    }

    public function assignmentsReassign(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'technician_id' => 'required|integer|exists:users,id',
            'reason' => 'nullable|string|max:1000',
            'override' => 'nullable|in:0,1,true,false',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $visit = $this->editableAssignmentVisitsQuery($request)->findOrFail($id);
        if ($visit->status === 'pending_acceptance' && $visit->accept_by && Carbon::parse($visit->accept_by)->isFuture()) {
            return response()->json([
                'success' => false,
                'message' => 'This job is already offered to a technician. You can reassign only after they reject it or the acceptance time (accept_by) expires.',
            ], 422);
        }
        $requestedTechnician = User::role('technician')->active()->find((int) $request->input('technician_id'));
        if (! $requestedTechnician) {
            return response()->json(['success' => false, 'message' => 'Technician not found or inactive. Only active technicians can be assigned.'], 404);
        }
        $areaIds = $this->areaIds($request);
        if (! empty($areaIds) && ! $requestedTechnician->assignedAreas()->whereIn('areas.id', $areaIds)->exists()) {
            return response()->json(['success' => false, 'message' => 'Technician is not in your assigned zones. Choose a team member from your zones.'], 422);
        }
        $scheduledDate = $visit->scheduled_date?->toDateString() ?? Carbon::today()->toDateString();
        if ($this->isTechnicianOnLeave($requestedTechnician->id, $scheduledDate)) {
            return response()->json(['success' => false, 'message' => 'Technician is on leave for this date. Choose someone else.'], 422);
        }
        $resolved = $this->resolveTechnicianForAssignment($requestedTechnician, $visit, $areaIds, $request->boolean('override'));
        if (isset($resolved['error'])) {
            return response()->json(['success' => false, 'message' => $resolved['error']], 422);
        }
        $technician = $resolved['technician'];

        $visit->technician_id = $technician->id;
        $visit->supervisor_id = $request->user()->id;
        $visit->escalated_at = null;
        if (! $visit->area_id && ! empty($areaIds)) {
            $techAreaId = $technician->assignedAreas()->whereIn('areas.id', $areaIds)->value('areas.id');
            $visit->area_id = $techAreaId ?: $areaIds[0];
        }
        if ($request->filled('reason')) {
            $visit->notes = trim(($visit->notes ? $visit->notes . PHP_EOL : '') . 'Reassign reason: ' . $request->input('reason'));
        }
        $visit->save();

        return response()->json(array_filter([
            'success' => true,
            'message' => $resolved['auto_reassigned']
                ? 'Requested technician had no available slots, so the visit was reassigned to ' . $technician->name . ' instead.'
                : 'Assignment reassigned successfully.',
            'auto_reassigned' => $resolved['auto_reassigned'] ?: null,
            'requested_technician_id' => $resolved['requested_technician_id'] ?? null,
            'data' => $visit,
        ], fn ($v) => $v !== null));
    }

    /**
     * List field reports (reports given by technician to supervisor). Optional: ?status=pending&per_page=20.
     * Shows reports for: (1) visits that are in_progress, or (2) reports still pending (so supervisor can accept/reject even after job is completed).
     * Includes visits in supervisor's zones OR visits assigned to this supervisor (supervisor_id = me), so reports show even when visit.area_id is null.
     * Returns only what the UI needs: technician name, employee_id, location, service, submitted_at, before_photos, after_photos, etc.
     */
    public function reportsIndex(Request $request): JsonResponse
    {
        $query = $this->reportsForSupervisorQuery($request)
            ->whereNot('status', 'sent_to_client') // exclude reports already sent to client
            ->where(function ($q) {
                $q->whereHas('visit', fn ($v) => $v->where('status', 'in_progress'))
                    ->orWhere(function ($q2) {
                        $q2->where('status', 'pending')
                            ->whereHas('visit', fn ($v) => $v->whereIn('status', ['completed', 'approved']));
                    });
            })
            ->with([
                'visit.subscription.client',
                'visit.technician.employee',
                'visit.area',
                'visit.photos',
            ]);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $reports = $query->orderByDesc('created_at')
            ->paginate(min(max((int) $request->get('per_page', 20), 1), 50));

        $message = $reports->isEmpty()
            ? 'No reports yet. Technicians submit field reports for jobs assigned to you; they appear here when sent (report is linked to you by supervisor_id).'
            : null;

        $data = $reports->getCollection()->map(function (Report $report) {
            $visit = $report->visit;
            $technician = $visit?->technician;
            $client = $visit?->subscription?->client;
            $meta = $visit && $visit->notes
                ? $this->parseVisitMetaFromNotes((string) $visit->notes)
                : [];

            $photos = $visit?->photos ?? collect();
            $beforePhotos = $photos->where('type', 'before')->values()->map(fn ($p) => [
                'id' => $p->id,
                'photo_url' => ProfilePictureUploadService::fullUrl($p->photo_path),
                'type' => 'before',
            ])->values()->all();
            $afterPhotos = $photos->where('type', 'after')->values()->map(fn ($p) => [
                'id' => $p->id,
                'photo_url' => ProfilePictureUploadService::fullUrl($p->photo_path),
                'type' => 'after',
            ])->values()->all();

            return [
                'id' => $report->id,
                'visit_id' => $report->visit_id,
                'status' => $report->status,
                'technician_name' => $technician?->name,
                'employee_id' => $technician?->employee?->employee_id ?? ($technician ? 'TECH-' . $technician->id : null),
                'location' => $meta['farm_name'] ?? $client?->name ?? $visit?->area?->name ?? null,
                'service' => $meta['service_name'] ?? ($visit?->subscription?->plan ? str_replace('_', ' ', (string) $visit->subscription->plan) : null) ?? 'Visit',
                'submitted_at' => $report->created_at?->toIso8601String(),
                'has_photos' => $photos->count() > 0,
                'before_photos' => $beforePhotos,
                'after_photos' => $afterPhotos,
                'technician_notes' => $report->technician_notes,
            ];
        })->values();

        $payload = [
            'success' => true,
            'data' => $data,
            'meta' => [
                'current_page' => $reports->currentPage(),
                'last_page' => $reports->lastPage(),
                'per_page' => $reports->perPage(),
                'total' => $reports->total(),
            ],
            'links' => [
                'first' => $reports->url(1),
                'last' => $reports->url($reports->lastPage()),
                'prev' => $reports->previousPageUrl(),
                'next' => $reports->nextPageUrl(),
            ],
        ];
        if ($message !== null) {
            $payload['message'] = $message;
        }
        return response()->json($payload);
    }

    /**
     * "h:mm A - h:mm A" from scheduled_time (+ duration_minutes, default 120), or null if no time is set.
     */
    private function formatVisitTimeSlot($visit): ?string
    {
        if (empty($visit->scheduled_time) || ! $visit->scheduled_date) {
            return null;
        }
        $start = Carbon::parse($visit->scheduled_date->toDateString() . ' ' . $visit->scheduled_time);
        $end = $start->copy()->addMinutes((int) ($visit->duration_minutes ?? 120));

        return $start->format('g:i A') . ' - ' . $end->format('g:i A');
    }

    /**
     * Ensure shop-order visits expose booking date/slot (including start-only "09:00 AM").
     */
    private function syncAndApplyVisitScheduleFields(Visit $visit): Visit
    {
        $visit = OrderToVisitDispatcher::syncVisitScheduleFromLinkedOrder($visit);
        $visit->date = $visit->scheduled_date?->toDateString();
        $visit->time_slot = $this->formatVisitTimeSlot($visit);
        $visit->job_time = $visit->scheduled_date
            ? Carbon::parse($visit->scheduled_date->toDateString() . ' ' . ($visit->scheduled_time ?? '00:00'))->format('d M Y, h:i A')
            : null;

        return $visit;
    }

    /**
     * Build display meta for supervisor job cards.
     * Prefer rich notes (shop dispatcher format); for "Recreated from Order #N"
     * orphans, fill client/location/duration from the linked order.
     *
     * @return array{
     *   farm_name: ?string,
     *   service_name: ?string,
     *   location: ?string,
     *   duration_minutes: ?int,
     *   price_display: ?string,
     *   client_name: ?string,
     *   client_email: ?string,
     *   client_phone: ?string,
     *   address: ?string
     * }
     */
    private function resolveAssignmentDisplayMeta(Visit $visit): array
    {
        $notes = (string) ($visit->notes ?? '');
        $meta = $this->parseVisitMetaFromNotes(
            $notes,
            $visit->order_id ? (int) $visit->order_id : null
        );

        // Notes that are only "Recreated from Order #N" are not a real product title.
        if ($meta['farm_name'] !== null && preg_match('/^Recreated from Order\s*#\s*\d+$/i', (string) $meta['farm_name'])) {
            $meta['farm_name'] = null;
            $meta['service_name'] = $meta['service_name'] ?: null;
        }
        if ($meta['farm_name'] !== null && preg_match('/^\[SHOP-ORDER:\s*\d+\]$/i', (string) $meta['farm_name'])) {
            $meta['farm_name'] = null;
        }

        $order = $visit->order;
        if (! $order) {
            $orderId = $visit->order_id
                ? (int) $visit->order_id
                : OrderToVisitDispatcher::orderIdFromVisitNotes($notes);
            if ($orderId) {
                $order = Order::query()
                    ->with(['user', 'shippingAddress', 'items.product:id,name,job_duration'])
                    ->find($orderId);
            }
        }

        if (! $order) {
            if (($meta['location'] === null || $meta['location'] === '') && $visit->area) {
                $meta['location'] = $visit->area->location ?: $visit->area->name;
            }

            return $meta;
        }

        $order->loadMissing(['user', 'shippingAddress', 'items.product:id,name,job_duration']);
        $ship = $order->getShippingAddressForApi() ?? [];
        $item = $visit->orderItem;
        if (! $item && $order->relationLoaded('items')) {
            $item = $order->items->first();
        }
        if (! $item) {
            $item = $order->items()->with('product:id,name,job_duration')->orderBy('id')->first();
        }

        $productName = trim((string) ($item?->product_name ?? $item?->product?->name ?? ''));
        if (($meta['farm_name'] === null || $meta['farm_name'] === '') && $productName !== '') {
            $meta['farm_name'] = $productName;
        }
        if ($meta['service_name'] === null || $meta['service_name'] === '') {
            $productDescription = trim(strip_tags((string) ($item?->product?->description ?? '')));
            if ($productDescription !== '') {
                $meta['service_name'] = $productDescription;
            } elseif ($productName !== '' && strcasecmp($productName, (string) ($meta['farm_name'] ?? '')) !== 0) {
                $meta['service_name'] = $productName;
            }
        }

        $city = trim((string) ($ship['city'] ?? $order->guest_city ?? ''));
        if (($meta['location'] === null || $meta['location'] === '') && $city !== '') {
            $meta['location'] = $city;
        }
        if (($meta['location'] === null || $meta['location'] === '') && $visit->area) {
            $meta['location'] = $visit->area->location ?: $visit->area->name;
        }

        $street = trim((string) ($ship['street_address'] ?? $order->guest_street_address ?? ''));
        $state = trim((string) ($ship['state'] ?? $order->guest_state ?? ''));
        $zip = trim((string) ($ship['zip_code'] ?? $order->guest_zip_code ?? ''));
        $country = trim((string) ($ship['country'] ?? $order->guest_country ?? ''));
        $addressLabel = trim(implode(', ', array_filter([$street, $city, $state, $zip, $country], fn ($v) => $v !== '')));
        if (($meta['address'] === null || $meta['address'] === '') && $addressLabel !== '') {
            $meta['address'] = $addressLabel;
        }

        $clientName = trim((string) ($ship['full_name'] ?? $order->payerDisplayName() ?? $order->user?->name ?? ''));
        if (($meta['client_name'] === null || $meta['client_name'] === '') && $clientName !== '' && strcasecmp($clientName, 'Guest') !== 0) {
            $meta['client_name'] = $clientName;
        } elseif (($meta['client_name'] === null || $meta['client_name'] === '') && $order->user?->name) {
            $meta['client_name'] = (string) $order->user->name;
        }

        $clientEmail = trim((string) ($ship['email'] ?? $order->guest_email ?? $order->user?->email ?? ''));
        if (($meta['client_email'] === null || $meta['client_email'] === '') && $clientEmail !== '') {
            $meta['client_email'] = $clientEmail;
        }

        $clientPhone = trim((string) ($ship['phone_number'] ?? $order->guest_phone ?? $order->user?->phone ?? ''));
        if (($meta['client_phone'] === null || $meta['client_phone'] === '') && $clientPhone !== '') {
            $meta['client_phone'] = $clientPhone;
        }

        if ($meta['duration_minutes'] === null) {
            $meta['duration_minutes'] = $visit->duration_minutes
                ?? $this->durationMinutesFromShopOrderMarker($notes, (int) $order->id);
        }

        if (($meta['price_display'] === null || $meta['price_display'] === '') && $visit->price !== null) {
            $meta['price_display'] = 'AED '.number_format((float) $visit->price, 2);
        } elseif (($meta['price_display'] === null || $meta['price_display'] === '') && $order->total_amount !== null) {
            $meta['price_display'] = 'AED '.number_format((float) $order->total_amount, 2);
        }

        return $meta;
    }

    private function resolveVisitLinkedOrderItem(Visit $visit, ?Order $order): ?OrderItem
    {
        if ($visit->relationLoaded('orderItem') && $visit->orderItem) {
            return $visit->orderItem;
        }
        if (! $order) {
            return null;
        }
        if ($visit->order_item_id) {
            $match = $order->items->firstWhere('id', (int) $visit->order_item_id);
            if ($match instanceof OrderItem) {
                return $match;
            }
        }

        $first = $order->items->sortBy('id')->first();

        return $first instanceof OrderItem ? $first : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function mapAssignmentProductForApi(?Product $product, ?OrderItem $item = null): ?array
    {
        if (! $product && $item) {
            $name = trim((string) ($item->product_name ?? ''));
            if ($name === '') {
                return null;
            }

            return [
                'id' => $item->product_id,
                'name' => $name,
                'description' => null,
                'image_url' => null,
                'job_duration' => null,
                'estimated_arrival' => null,
                'sku' => null,
                'type' => null,
            ];
        }
        if (! $product) {
            return null;
        }

        $product->loadMissing('primaryImage');

        $imagePath = null;
        if ($product->relationLoaded('primaryImage') && $product->primaryImage?->image_path) {
            $imagePath = $product->primaryImage->image_path;
        } elseif (! empty($product->image)) {
            $imagePath = $product->image;
        }

        $name = trim((string) ($item?->product_name ?? $product->name ?? ''));

        return [
            'id' => $product->id,
            'name' => $name !== '' ? $name : $product->name,
            'description' => $product->description,
            'image_url' => $imagePath
                ? (ProductImage::buildThumbUrl($imagePath, 192) ?? ProductImage::buildFullUrl($imagePath))
                : null,
            'job_duration' => $product->job_duration,
            'estimated_arrival' => $product->estimated_arrival,
            'sku' => $product->sku,
            'type' => $product->type ?? $product->product_type ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapAssignmentOrderItemForApi(OrderItem $item): array
    {
        $item->loadMissing('product.primaryImage');
        $productPayload = $this->mapAssignmentProductForApi($item->product, $item);

        return array_merge([
            'id' => $item->id,
            'product_id' => $item->product_id,
            'name' => trim((string) ($item->product_name ?? $productPayload['name'] ?? 'Service')),
            'quantity' => (int) $item->quantity,
            'price' => (float) $item->price,
            'subtotal' => (float) $item->subtotal,
            'booking_date' => $item->booking_date?->toDateString(),
            'booking_slot' => $item->booking_slot,
            'product' => $productPayload,
        ], ServiceAreaPricing::orderItemApiFields($item));
    }

    /**
     * @return array<string, mixed>
     */
    private function mapAssignmentOrderForApi(Order $order, ?Visit $visit = null): array
    {
        $order->loadMissing(['user', 'shippingAddress', 'items.product.primaryImage']);

        $items = $order->items
            ->sortBy('id')
            ->values()
            ->map(fn (OrderItem $item) => $this->mapAssignmentOrderItemForApi($item))
            ->all();

        return [
            'id' => $order->id,
            'order_number' => $order->publicOrderNumber(),
            'order_number_short' => $order->publicOrderNumberDigits(),
            'order_status' => $order->order_status,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'total_amount' => $order->total_amount !== null ? (float) $order->total_amount : null,
            'subtotal_amount' => $order->subtotal_amount !== null ? (float) $order->subtotal_amount : null,
            'shipping_amount' => $order->shipping_amount !== null ? (float) $order->shipping_amount : null,
            'tax_amount' => $order->tax_amount !== null ? (float) $order->tax_amount : null,
            'instant_order_fee' => $order->instant_order_fee !== null ? (float) $order->instant_order_fee : null,
            'currency' => strtoupper((string) config('shop.currency', 'AED')),
            'special_instructions' => $order->special_instructions,
            'created_at' => $order->created_at?->toIso8601String(),
            'paid_at' => $order->paid_at?->toIso8601String(),
            'shipping_address' => $order->getShippingAddressForApi(),
            'order_item_id' => $visit?->order_item_id ? (int) $visit->order_item_id : null,
            'items' => $items,
        ];
    }

    private function parseVisitMetaFromNotes(string $notes, ?int $visitOrderId = null): array
    {
        $clean = trim(preg_replace('/^\[DUMMY-SUP-ASSIGN\]\s*/', '', $notes) ?? $notes);
        $parts = array_values(array_filter(array_map('trim', explode('|', $clean)), fn ($p) => $p !== ''));
        $farm = $parts[0] ?? null;
        $service = isset($parts[1]) ? trim($parts[1]) : null;
        if ($service && preg_match('/^(.+?)\s+Visit\s*$/i', $service, $m)) {
            $service = trim($m[1]);
        }
        $location = isset($parts[2]) ? trim($parts[2]) : null;
        $duration_minutes = null;
        if (isset($parts[3]) && preg_match('/(\d+)\s*min/i', $parts[3], $m)) {
            $duration_minutes = (int) $m[1];
        }
        if ($duration_minutes === null) {
            $duration_minutes = $this->durationMinutesFromShopOrderMarker($clean, $visitOrderId);
        }
        $price_display = isset($parts[4]) ? trim($parts[4]) : null;
        $client_name = null;
        $client_email = null;
        $client_phone = null;
        $address = null;
        foreach ($parts as $part) {
            if (! str_contains($part, ':')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode(':', $part, 2));
            $key = strtolower($k);
            if ($key === 'client' && $v !== '') {
                $client_name = $v;
            } elseif ($key === 'email' && $v !== '') {
                $client_email = $v;
            } elseif ($key === 'phone' && $v !== '') {
                $client_phone = $v;
            } elseif ($key === 'address' && $v !== '') {
                $address = $v;
            }
        }
        return [
            'farm_name' => $farm ?: null,
            'service_name' => $service ?: null,
            'location' => $location ?: null,
            'duration_minutes' => $duration_minutes,
            'price_display' => $price_display ?: null,
            'client_name' => $client_name,
            'client_email' => $client_email,
            'client_phone' => $client_phone,
            'address' => $address,
        ];
    }

    private function durationMinutesFromShopOrderMarker(string $notes, ?int $visitOrderId = null): ?int
    {
        $orderId = ($visitOrderId !== null && $visitOrderId > 0) ? $visitOrderId : null;
        if ($orderId === null) {
            if (! preg_match('/\[SHOP-ORDER:(\d+)\]/', $notes, $m)) {
                return null;
            }
            $orderId = (int) ($m[1] ?? 0);
        }
        if ($orderId <= 0) {
            return null;
        }

        static $cache = [];
        if (array_key_exists($orderId, $cache)) {
            return $cache[$orderId];
        }

        $order = Order::query()->find($orderId);
        if (! $order) {
            return null;
        }

        $firstItem = $order->items()->with('product:id,job_duration')->orderBy('id')->first();
        $raw = trim((string) ($firstItem?->product?->job_duration ?? ''));
        if ($raw === '') {
            return null;
        }

        if (preg_match('/(\d+)\s*(?:min|mins|minute|minutes|m)\b/i', $raw, $mm)) {
            return $cache[$orderId] = (int) $mm[1];
        }
        if (preg_match('/(\d+)\s*(?:hour|hours|hr|hrs|h)\b/i', $raw, $hh)) {
            return $cache[$orderId] = ((int) $hh[1]) * 60;
        }
        if (preg_match('/^\d+$/', $raw)) {
            return $cache[$orderId] = (int) $raw;
        }

        return null;
    }

    /** Parse duration and rating from visit notes (e.g. seeded format with "120 min" and "4.6/5"). */
    private function parseVisitMetaForStats(string $notes): array
    {
        $clean = trim(preg_replace('/^\[DUMMY-SUP-ASSIGN\]\s*/', '', $notes) ?? '');
        if ($clean === '') {
            return [];
        }
        $parts = array_values(array_filter(array_map('trim', explode('|', $clean)), fn ($p) => $p !== ''));
        $meta = [];
        if (isset($parts[3]) && preg_match('/(\d+)\s*min/i', $parts[3], $m)) {
            $meta['duration_minutes'] = (int) $m[1];
        }
        if (isset($parts[5]) && preg_match('/([0-9]+(?:\.[0-9]+)?)\s*\/\s*5/', $parts[5], $m)) {
            $meta['rating'] = (float) $m[1];
        } elseif (isset($parts[3]) && preg_match('/([0-9]+(?:\.[0-9]+)?)\s*\/\s*5/', $parts[3], $m)) {
            $meta['rating'] = (float) $m[1];
        }
        return $meta;
    }

    /**
     * POST /api/supervisor/reports/{id}/accept
     * Supervisor accepts the field report. After this, the technician can set the job status to completed.
     */
    public function reportAccept(Request $request, int $id): JsonResponse
    {
        $report = $this->reportsForSupervisorQuery($request)->where('id', $id)->first();

        if (! $report) {
            return response()->json(['success' => false, 'message' => 'Report not found.'], 404);
        }
        if ($report->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'Report is not pending.'], 422);
        }

        $report->status = 'approved';
        $report->approved_by = $request->user()->id;
        $report->approved_at = now();
        $report->save();

        return response()->json([
            'success' => true,
            'message' => 'Report accepted. Technician can now complete the job.',
            'data' => $report->load(['visit', 'visit.technician']),
        ]);
    }

    /**
     * POST /api/supervisor/reports/{id}/reject
     * Supervisor rejects the field report. Technician cannot complete until they resubmit and it is accepted.
     */
    public function reportReject(Request $request, int $id): JsonResponse
    {
        $report = $this->reportsForSupervisorQuery($request)->where('id', $id)->first();

        if (! $report) {
            return response()->json(['success' => false, 'message' => 'Report not found.'], 404);
        }
        if ($report->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'Report is not pending.'], 422);
        }

        $report->status = 'rejected';
        $report->save();

        return response()->json([
            'success' => true,
            'message' => 'Report rejected.',
            'data' => $report->load(['visit', 'visit.technician']),
        ]);
    }

    public function reportsGenerate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'type' => 'nullable|string|max:100',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'format' => 'nullable|string|in:pdf,csv,xlsx',
        ]);

        $report = AdminReport::create([
            'title' => $validated['title'] ?? 'Supervisor Report',
            'type' => $validated['type'] ?? 'operational',
            'status' => 'generated',
            'generated_at' => now(),
            'format' => $validated['format'] ?? 'csv',
            'parameters' => [
                'scope' => 'supervisor',
                'area_ids' => $this->areaIds($request),
                'from' => $validated['from'] ?? null,
                'to' => $validated['to'] ?? null,
            ],
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Report generated successfully.', 'data' => $report], 201);
    }

    /**
     * PUT /api/supervisor/reports/{id}
     * Supervisor Report screen: save supervisor_notes (body key `notes` or `supervisor_notes`) and recommendations[].
     */
    public function reportsUpdate(Request $request, int $id): JsonResponse
    {
        $report = $this->reportsForSupervisorQuery($request)->where('id', $id)->first();

        if (! $report) {
            return response()->json(['success' => false, 'message' => 'Report not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'notes' => 'nullable|string|max:5000',
            'supervisor_notes' => 'nullable|string|max:5000',
            'recommendations' => 'nullable|array',
            'recommendations.*' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $report->supervisor_id = (int) $request->user()->id;

        if ($request->has('supervisor_notes')) {
            $report->supervisor_notes = $request->input('supervisor_notes');
        } elseif ($request->has('notes')) {
            $report->supervisor_notes = $request->input('notes');
        }

        if ($request->has('recommendations')) {
            $report->recommendations = SupervisorReportRecommendations::normalizeSelected($request->input('recommendations', []));
        }

        $report->save();

        $selected = array_values((array) ($report->recommendations ?? []));

        return response()->json([
            'success' => true,
            'message' => 'Supervisor report updated.',
            'data' => [
                'id' => $report->id,
                'visit_id' => $report->visit_id,
                'status' => $report->status,
                'supervisor_notes' => $report->supervisor_notes,
                'notes' => $report->supervisor_notes,
                'recommendations' => $selected,
                'recommendation_options' => SupervisorReportRecommendations::optionsForApi(),
            ],
        ]);
    }

    /**
     * GET /api/supervisor/reports/{id}
     * Show a single field report (from technician). Id is the Report id from the list (GET /reports).
     */
    public function reportsShow(Request $request, int $id): JsonResponse
    {
        $report = $this->reportsForSupervisorQuery($request)
            ->where('id', $id)
            ->with([
                'visit.subscription.client',
                'visit.technician.employee',
                'visit.area',
                'visit.photos',
            ])
            ->first();

        if (! $report) {
            return response()->json(['success' => false, 'message' => 'Report not found.'], 404);
        }

        $visit = $report->visit;
        $technician = $visit?->technician;
        $client = $visit?->subscription?->client;
        $meta = $visit && $visit->notes
            ? $this->parseVisitMetaFromNotes((string) $visit->notes)
            : [];
        $photos = $visit?->photos ?? collect();
        $beforePhotos = $photos->where('type', 'before')->values()->map(fn ($p) => [
            'id' => $p->id,
            'photo_url' => ProfilePictureUploadService::fullUrl($p->photo_path),
            'type' => 'before',
        ])->values()->all();
        $afterPhotos = $photos->where('type', 'after')->values()->map(fn ($p) => [
            'id' => $p->id,
            'photo_url' => ProfilePictureUploadService::fullUrl($p->photo_path),
            'type' => 'after',
        ])->values()->all();

        $data = [
            'id' => $report->id,
            'visit_id' => $report->visit_id,
            'supervisor_id' => $report->supervisor_id,
            'status' => $report->status,
            'technician_name' => $technician?->name,
            'employee_id' => $technician?->employee?->employee_id ?? ($technician ? 'TECH-' . $technician->id : null),
            'location' => $meta['farm_name'] ?? $client?->name ?? $visit?->area?->name ?? null,
            'service' => $meta['service_name'] ?? ($visit?->subscription?->plan ? str_replace('_', ' ', (string) $visit->subscription->plan) : null) ?? 'Visit',
            'submitted_at' => $report->created_at?->toIso8601String(),
            'technician_notes' => $report->technician_notes,
            'supervisor_notes' => $report->supervisor_notes,
            'notes' => $report->supervisor_notes,
            'recommendations' => array_values((array) ($report->recommendations ?? [])),
            'recommendation_options' => SupervisorReportRecommendations::optionsForApi(),
            'before_photos' => $beforePhotos,
            'after_photos' => $afterPhotos,
            'visit' => $visit ? [
                'id' => $visit->id,
                'status' => $visit->status,
                'status_display' => \Illuminate\Support\Str::title(str_replace('_', ' ', $visit->status ?? '')),
                'scheduled_at' => $visit->scheduled_at?->toIso8601String(),
                'client_name' => $client?->name,
                'area_name' => $visit->area?->name,
            ] : null,
        ];

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function reportsDownload(Request $request, int $id): StreamedResponse
    {
        $report = AdminReport::where('id', $id)
            ->where('created_by', $request->user()->id)
            ->firstOrFail();

        $filename = 'supervisor_report_' . $report->id . '.csv';

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['report_id', 'title', 'type', 'status', 'generated_at']);
            fputcsv($out, [$report->id, $report->title, $report->type, $report->status, $report->generated_at]);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * GET /api/supervisor/areas – List all zones (areas) for supervisor to set as service areas in profile.
     * Areas = cities (e.g. UAE). Supervisor picks from this list when updating profile (area_ids).
     */
    public function areasList(Request $request): JsonResponse
    {
        $areas = Area::orderBy('name')->get(['id', 'name', 'description', 'country']);
        $data = $areas->map(fn (Area $a) => [
            'id' => $a->id,
            'name' => $a->name,
            'description' => $a->description,
            'country' => $a->country ?? 'UAE',
        ])->values()->all();
        return response()->json([
            'success' => true,
            'message' => 'Areas (zones) for service area selection. Use these ids in profile update (area_ids).',
            'data' => $data,
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->load('supervisedAreas');

        $visitsQuery = $this->visitsQuery($request);
        $completedVisits = (clone $visitsQuery)->whereIn('status', ['completed', 'approved']);
        $jobsCompleted = $completedVisits->count();
        $totalEarnings = (clone $completedVisits)->get()->sum(fn ($v) => (float) ($v->price ?? 0));

        $serviceAreas = $user->supervisedAreas->map(fn ($a) => [
            'id' => $a->id,
            'name' => $a->name,
            'country' => $a->country ?? 'UAE',
        ])->values()->all();

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'profile_picture' => $user->profile_picture,
                'profile_picture_url' => ProfilePictureUploadService::fullUrl($user->profile_picture),
                'role' => $user->role,
                'service_areas' => $serviceAreas,
                'jobs_completed' => $jobsCompleted,
                'total_earnings' => round($totalEarnings, 2),
                'total_earnings_display' => 'AED ' . number_format($totalEarnings, 2),
                'member_since' => $user->created_at?->toDateString(),
                'rating' => 0,
                'rating_jobs' => 0,
            ],
        ]);
    }

    /**
     * Single profile update API (form-data).
     * Accepts: name, email, phone, profile_picture (file). All fields optional. No password fields.
     * Areas (zones) are assigned by admin only; supervisor cannot set area_ids via profile.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $profileFile = $request->file('profile_picture');
        if (is_array($profileFile)) {
            $profileFile = $profileFile[0] ?? null;
        }

        $input = $request->all();
        $profileRole = strtolower((string) ($user->role ?? 'supervisor'));
        $rules = [
            'name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'email', 'max:255', UserCredentialRules::uniqueEmail($profileRole, $user->id)],
            'phone' => 'nullable|string|max:50',
        ];
        if ($profileFile) {
            $rules['profile_picture'] = 'nullable|image|mimes:jpeg,png,jpg,gif,webp';
        }
        $validator = Validator::make(array_merge($input, ['profile_picture' => $profileFile]), $rules);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        if ($request->has('name')) {
            $user->name = $request->input('name');
        }
        if ($request->has('email')) {
            $user->email = $request->input('email');
        }
        if ($request->has('phone')) {
            $user->phone = $request->input('phone') ?: null;
        }

        // Profile picture: POST has $request->file(); PUT + multipart must be parsed from raw body
        if ($profileFile && is_object($profileFile) && method_exists($profileFile, 'store')) {
            $stored = $profileFile->store('profiles', 'public');
            $user->profile_picture = $stored;
            OptimizePublicDiskImageJob::dispatch($stored, 'user')->afterResponse();
        } elseif ($request->isMethod('PUT') && str_contains((string) $request->header('Content-Type'), 'multipart/form-data')) {
            $stored = ProfilePictureUploadService::storeFromMultipartPut($request);
            if ($stored) {
                $user->profile_picture = $stored;
                OptimizePublicDiskImageJob::dispatch($stored, 'user')->afterResponse();
            }
        }

        $user->save();

        $user->load('supervisedAreas');
        $serviceAreas = $user->supervisedAreas->map(fn ($a) => [
            'id' => $a->id,
            'name' => $a->name,
            'country' => $a->country ?? 'UAE',
        ])->values()->all();

        return response()->json(['success' => true, 'message' => 'Profile updated successfully.', 'data' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'profile_picture' => $user->profile_picture,
            'profile_picture_url' => ProfilePictureUploadService::fullUrl($user->profile_picture),
            'service_areas' => $serviceAreas,
        ]]);
    }

    public function profilePreferences(Request $request): JsonResponse
    {
        $user = $request->user();
        return response()->json([
            'success' => true,
            'data' => [
                'user_id' => $user->id,
                'language' => 'en',
                'timezone' => config('app.timezone', 'UTC'),
                'notifications' => [
                    'push_enabled' => true,
                    'email_enabled' => true,
                ],
            ],
        ]);
    }
}

