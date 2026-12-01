<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\Incident;
use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryTransaction;
use App\Models\Notification;
use App\Models\Patient;
use App\Models\PepSchedule;
use App\Models\Setting;
use App\Models\User;
use App\Services\GoogleOAuthException;
use App\Services\GoogleOAuthService;
use App\Services\Sms\SmsGateway;
use App\Services\Sms\VaccinationReminderService;
use App\Services\WhoExposureClassificationService;
use App\Support\AuthSessionSecurity;
use App\Support\DefaultAdminAccount;
use App\Support\DigosBarangayCoordinates;
use App\Support\InventoryProductCatalog;
use App\Support\PasswordPolicy;
use App\Support\PhoneNumber;
use App\Support\SmsCredentials;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class BitemapApiController extends Controller
{
    private const PEP_DOSE_DAY_OFFSETS = [0, 3, 7, 14, 28];

    private const USER_ROLE_OPTIONS = ['system_admin', 'System Administrator', 'System Admin', 'Admin', 'admin', 'clinic_admin', 'Clinic Admin', 'Clinic Administrator', 'doctor', 'Doctor', 'Health Officer', 'nurse_vaccinator', 'Nurse/Vaccinator', 'Nurse', 'Vaccinator', 'nurse', 'vaccinator'];

    private const PUBLIC_SIGNUP_ROLE_OPTIONS = ['clinic_admin', 'Clinic Admin', 'doctor', 'Doctor', 'Health Officer', 'nurse_vaccinator', 'Nurse/Vaccinator', 'Nurse', 'Vaccinator', 'nurse', 'vaccinator'];

    private const SENSITIVE_SETTING_KEYS = [
        'twilio_account_sid',
        'twilio_auth_token',
        'twilio_from_number',
    ];

    /**
     * Fail-safe allowlist of non-sensitive numeric/boolean security and policy keys
     * whose previous and new values may be included in audit log descriptions.
     * All other settings (contact info, clinic details, SMS sender ID, etc.) log only the key name.
     */
    private const AUDIT_VALUE_LOGGABLE_SETTING_KEYS = [
        'session_timeout_minutes',
        'max_failed_login_attempts',
        'account_lock_minutes',
        'max_sms_retry_attempts',
        'reminder_days_before',
        'strong_passwords_required',
        'force_password_change_approved_users',
        'security_alerts_enabled',
        'retry_failed_sms_enabled',
        'sms_service_failure_alerts_enabled',
        'queue_failure_alerts_enabled',
        'system_failure_alerts_enabled',
        'sms_reminders_enabled',
        'low_stock_alert_enabled',
        'expiring_batch_alert_enabled',
    ];

    public function signIn(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($credentials['email']));
        $throttleKey = $this->loginThrottleKey($email, $request);
        $ipThrottleKey = $this->loginIpThrottleKey($request);
        $maxAttempts = AuthSessionSecurity::maxFailedLoginAttempts();
        $ipMaxAttempts = max($maxAttempts * 4, 20);
        $decaySeconds = AuthSessionSecurity::accountLockMinutes() * 60;

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts) || RateLimiter::tooManyAttempts($ipThrottleKey, $ipMaxAttempts)) {
            $retryAfter = max(1, RateLimiter::availableIn($throttleKey), RateLimiter::availableIn($ipThrottleKey));
            $existingUser = User::where('email', $email)->first();

            $this->writeAudit(
                $request,
                'Login blocked',
                'Authentication',
                $existingUser?->id,
                'Login temporarily blocked due to repeated failed attempts for email: '.$email.'.',
                $existingUser
            );

            return $this->tooManyLoginAttemptsResponse($retryAfter);
        }

        if (DefaultAdminAccount::shouldRepairForLogin($email, $credentials['password'])) {
            DefaultAdminAccount::reset();
        }

        $user = User::where('email', $email)->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            RateLimiter::hit($throttleKey, $decaySeconds);
            RateLimiter::hit($ipThrottleKey, $decaySeconds);
            $this->writeAudit($request, 'Failed login', 'Authentication', $user?->id, 'Failed login attempt for email: '.$email.'.', $user);

            return response()->json([
                'success' => false,
                'error' => 'Invalid email or password.',
            ], 401);
        }

        $approvalError = $this->validateSignInAccountEligibility($request, $user, 'Sign-in');
        if ($approvalError !== null) {
            return $approvalError;
        }

        RateLimiter::clear($throttleKey);

        return $this->issueAuthenticatedSessionResponse($request, $user, 'User signed in.');
    }

    public function googleRedirect(Request $request, GoogleOAuthService $googleOAuth): JsonResponse
    {
        try {
            $redirect = $googleOAuth->createAuthorizationRedirect($request);

            return response()->json([
                'success' => true,
                'authUrl' => $redirect['authUrl'],
                'state' => $redirect['state'],
            ]);
        } catch (GoogleOAuthException $exception) {
            return response()->json([
                'success' => false,
                'error' => $exception->getMessage(),
                'message' => $exception->getMessage(),
            ], $exception->httpStatus);
        }
    }

    public function googleCallback(Request $request, GoogleOAuthService $googleOAuth): JsonResponse|RedirectResponse
    {
        if ($request->isMethod('GET') && ! $request->expectsJson()) {
            return redirect()->away(
                $googleOAuth->frontendLoginRedirectUrl($request->only(['code', 'state', 'error']))
            );
        }

        $ipThrottleKey = $this->loginIpThrottleKey($request);
        $maxAttempts = AuthSessionSecurity::maxFailedLoginAttempts();
        $ipMaxAttempts = max($maxAttempts * 4, 20);
        $decaySeconds = AuthSessionSecurity::accountLockMinutes() * 60;

        if (RateLimiter::tooManyAttempts($ipThrottleKey, $ipMaxAttempts)) {
            $retryAfter = max(1, RateLimiter::availableIn($ipThrottleKey));

            $this->writeAudit(
                $request,
                'Login blocked',
                'Authentication',
                null,
                'Google login temporarily blocked due to repeated failed attempts.',
                null
            );

            return $this->tooManyLoginAttemptsResponse($retryAfter);
        }

        if ($request->filled('error')) {
            RateLimiter::hit($ipThrottleKey, $decaySeconds);
            $this->writeAudit(
                $request,
                'Failed login',
                'Authentication',
                null,
                'Google sign-in cancelled or denied by provider.',
                null
            );

            return response()->json([
                'success' => false,
                'error' => 'Google sign-in was cancelled or denied.',
                'message' => 'Google sign-in was cancelled or denied.',
            ], 401);
        }

        $validated = $request->validate([
            'code' => ['required', 'string'],
            'state' => ['required', 'string'],
        ]);

        try {
            $googleIdentity = $googleOAuth->authenticateCode((string) $validated['code'], (string) $validated['state'], $request);
        } catch (GoogleOAuthException $exception) {
            if ($exception->httpStatus !== 503) {
                RateLimiter::hit($ipThrottleKey, $decaySeconds);
                $this->writeAudit(
                    $request,
                    'Failed login',
                    'Authentication',
                    null,
                    'Failed Google login attempt: '.$exception->getMessage(),
                    null
                );
            }

            return response()->json([
                'success' => false,
                'error' => $exception->getMessage(),
                'message' => $exception->getMessage(),
            ], $exception->httpStatus);
        }

        $email = $googleIdentity['email'];
        $throttleKey = $this->loginThrottleKey($email, $request);

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            $retryAfter = max(1, RateLimiter::availableIn($throttleKey));
            $existingUser = User::where('email', $email)->first();

            $this->writeAudit(
                $request,
                'Login blocked',
                'Authentication',
                $existingUser?->id,
                'Google login temporarily blocked due to repeated failed attempts for email: '.$email.'.',
                $existingUser
            );

            return $this->tooManyLoginAttemptsResponse($retryAfter);
        }

        $matchedUsers = User::whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
        $user = $matchedUsers->count() === 1 ? $matchedUsers->first() : null;

        if (! $user) {
            RateLimiter::hit($throttleKey, $decaySeconds);
            RateLimiter::hit($ipThrottleKey, $decaySeconds);
            $this->writeAudit(
                $request,
                'Failed login',
                'Authentication',
                null,
                'Google sign-in rejected for unregistered email: '.$email.'.',
                null
            );

            $responsePayload = [
                'success' => false,
                'error' => 'Your Google account is not registered as a BITEMAP staff account. Please contact your administrator.',
                'message' => 'Your Google account is not registered as a BITEMAP staff account. Please contact your administrator.',
            ];

            if ($matchedUsers->isEmpty()) {
                $responsePayload['code'] = 'unregistered_google_account';
                $responsePayload['email'] = $email;
            }

            return response()->json($responsePayload, 403);
        }

        $approvalError = $this->validateSignInAccountEligibility($request, $user, 'Google sign-in');
        if ($approvalError !== null) {
            RateLimiter::hit($throttleKey, $decaySeconds);
            RateLimiter::hit($ipThrottleKey, $decaySeconds);

            return $approvalError;
        }

        RateLimiter::clear($throttleKey);

        return $this->issueAuthenticatedSessionResponse(
            $request,
            $user,
            'User signed in with Google ('.$user->email.').'
        );
    }

    private function validateSignInAccountEligibility(Request $request, User $user, string $auditPrefix): ?JsonResponse
    {
        $approvalStatus = AuthSessionSecurity::approvalStatus($user);

        if ($approvalStatus === 'pending') {
            $this->writeAudit($request, 'Failed login', 'Authentication', $user->id, $auditPrefix.' denied for pending account: '.$user->email.'.', $user);

            return response()->json([
                'success' => false,
                'error' => 'Your account request is still waiting for admin approval.',
            ], 403);
        }

        if ($approvalStatus === 'rejected') {
            $this->writeAudit($request, 'Failed login', 'Authentication', $user->id, $auditPrefix.' denied for rejected account: '.$user->email.'.', $user);

            return response()->json([
                'success' => false,
                'error' => 'Your account request was rejected. Please contact the system administrator.',
            ], 403);
        }

        if (! $user->is_active) {
            $this->writeAudit($request, 'Failed login', 'Authentication', $user->id, $auditPrefix.' denied for inactive account: '.$user->email.'.', $user);

            return response()->json([
                'success' => false,
                'error' => 'This account is inactive.',
            ], 403);
        }

        return null;
    }

    private function issueAuthenticatedSessionResponse(Request $request, User $user, string $auditDescription): JsonResponse
    {
        $now = now();
        $user->forceFill(['last_login_at' => $now])->save();
        $this->writeAudit($request, 'Login', 'Authentication', $user->id, $auditDescription, $user);

        $expiresAt = AuthSessionSecurity::nextTokenExpiration($now, $now);
        $newAccessToken = $user->createToken('bitemap-web', ['*'], $expiresAt);
        $newAccessToken->accessToken->forceFill([
            'last_used_at' => $now,
            'expires_at' => $expiresAt,
        ])->save();

        return response()->json([
            'success' => true,
            'accessToken' => $newAccessToken->plainTextToken,
            'expiresAt' => $expiresAt->toISOString(),
            'sessionTimeoutMinutes' => AuthSessionSecurity::sessionTimeoutMinutes(),
            'user' => $this->userPayload($user->fresh()),
        ]);
    }

    private function tooManyLoginAttemptsResponse(int $retryAfter): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'Too many failed login attempts. Please wait '.$retryAfter.' seconds before trying again.',
            'message' => 'Too many failed login attempts. Please wait '.$retryAfter.' seconds before trying again.',
            'retry_after' => $retryAfter,
        ], 429, [
            'Retry-After' => (string) $retryAfter,
        ]);
    }

    public function signUp(Request $request): JsonResponse
    {
        $request->merge([
            'full_name' => $request->input('full_name', $request->input('fullName')),
        ]);
        $hasStructuredName = $request->filled('first_name')
            || $request->filled('middle_name')
            || $request->filled('last_name')
            || $request->filled('suffix');

        $data = $request->validate([
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => PasswordPolicy::rules(true),
            'first_name' => [$hasStructuredName ? 'required' : 'nullable', 'string', 'max:80'],
            'middle_name' => ['nullable', 'string', 'max:80'],
            'last_name' => [$hasStructuredName ? 'required' : 'nullable', 'string', 'max:80'],
            'suffix' => ['nullable', 'string', 'max:20'],
            'full_name' => [$hasStructuredName ? 'nullable' : 'required', 'string', 'max:255'],
            'role' => ['required', Rule::in(self::PUBLIC_SIGNUP_ROLE_OPTIONS)],
            'phone' => ['nullable', 'string', 'max:30'],
        ]);

        $structuredName = $hasStructuredName ? User::composeDisplayName($data) : '';
        $displayName = $structuredName !== ''
            ? $structuredName
            : (User::normalizeNamePart($data['full_name'] ?? null) ?? '');

        $values = [
            'name' => $displayName,
            'first_name' => User::normalizeNamePart($data['first_name'] ?? null),
            'middle_name' => User::normalizeNamePart($data['middle_name'] ?? null),
            'last_name' => User::normalizeNamePart($data['last_name'] ?? null),
            'suffix' => User::normalizeNamePart($data['suffix'] ?? null),
            'email' => strtolower(trim($data['email'])),
            'password' => $data['password'],
            'role' => $this->storableUserRole($data['role']),
            'phone' => $data['phone'] ?? null,
            'is_active' => false,
        ];

        if (Schema::hasColumn('users', 'approval_status')) {
            $values['approval_status'] = 'pending';
        }

        $user = User::create($values);
        $this->writeAudit(
            $request,
            'Request account',
            'Authentication',
            $user->id,
            'Account request submitted for '.$user->email.' with requested role '.$this->canonicalUserRole($user->role).'.',
            $user
        );

        return response()->json([
            'success' => true,
            'message' => 'Account request submitted. Please wait for admin approval before signing in.',
            'user' => $this->userPayload($user),
        ], 201);
    }

    public function session(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! ($user instanceof User) || ! AuthSessionSecurity::isUserActiveAndApproved($user)) {
            if ($user instanceof User) {
                $user->tokens()->delete();
            }

            return response()->json([
                'success' => false,
                'message' => 'Your account is inactive or not approved.',
                'error' => 'Your account is inactive or not approved.',
            ], 403);
        }

        $currentToken = $user->currentAccessToken();
        $expiresAt = $currentToken instanceof PersonalAccessToken && $currentToken->expires_at
            ? $currentToken->expires_at
            : AuthSessionSecurity::nextTokenExpiration(
                $currentToken instanceof PersonalAccessToken ? $currentToken->created_at : null,
                $currentToken instanceof PersonalAccessToken ? ($currentToken->last_used_at ?? $currentToken->created_at) : null
            );

        return response()->json([
            'success' => true,
            'expiresAt' => $expiresAt->toISOString(),
            'sessionTimeoutMinutes' => AuthSessionSecurity::sessionTimeoutMinutes(),
            'user' => $this->userPayload($user),
        ]);
    }

    public function signOut(Request $request): JsonResponse
    {
        $this->writeAudit($request, 'Logout', 'Authentication', $request->user()?->id, 'User signed out.');
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'success' => true,
            'message' => 'Signed out successfully.',
        ]);
    }

    public function dashboardStats(): JsonResponse
    {
        $todayStr = today()->toDateString();

        $totalCases = Incident::count();
        $activeCases = Incident::where('status', 'Active')->count();
        $completedVaccinations = Incident::where('status', 'Completed')->count();
        $caseCompletionRate = $totalCases > 0 ? (int) round(($completedVaccinations / $totalCases) * 100) : 0;
        $highRiskBarangays = Barangay::has('incidents', '>=', 5)->count();

        $recentIncidents = Incident::with(['patient', 'barangay'])
            ->latest('incident_date')
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (Incident $incident) => $this->incidentPayload($incident))
            ->values();

        $lowStockItems = Inventory::whereColumn('current_stock', '<=', 'reorder_level')
            ->orderBy('current_stock')
            ->get()
            ->map(fn (Inventory $item) => $this->inventoryPayload($item))
            ->values();

        // Monthly bite incident trends (last 6 calendar months)
        $monthlyTrends = collect(range(5, 0))->map(function (int $monthsAgo) {
            $monthDate = now()->subMonthsNoOverflow($monthsAgo);
            $start = $monthDate->copy()->startOfMonth()->toDateString();
            $end = $monthDate->copy()->endOfMonth()->toDateString();
            $cases = Incident::where(function ($q) use ($start, $end) {
                $q->whereBetween('incident_date', [$start, $end])
                  ->orWhere(function ($q2) use ($start, $end) {
                      $q2->whereNull('incident_date')
                         ->whereBetween('created_at', [$start.' 00:00:00', $end.' 23:59:59']);
                  });
            })->count();
            $vaccinated = PepSchedule::whereIn('status', ['Done', 'Completed'])
                ->where(function ($q) use ($start, $end) {
                    $q->whereBetween('administered_date', [$start, $end])
                      ->orWhere(function ($q2) use ($start, $end) {
                          $q2->whereNull('administered_date')
                             ->whereBetween('scheduled_date', [$start, $end]);
                      });
                })
                ->count();
            return [
                'month' => $monthDate->format('M'),
                'cases' => $cases,
                'vaccinated' => $vaccinated,
            ];
        })->values();

        // Vaccination compliance breakdown (purely PEP dose scope so counts & % sum cleanly)
        $completedDoses = PepSchedule::whereIn('status', ['Done', 'Completed'])->count();
        $rescheduledDosesCount = PepSchedule::where('status', 'Rescheduled')
            ->where(function ($q) use ($todayStr) {
                $q->whereNull('scheduled_date')
                    ->orWhereDate('scheduled_date', '>=', $todayStr);
            })
            ->count();
        $pendingDosesCount = PepSchedule::whereIn('status', ['Pending', 'Upcoming'])
            ->where(function ($q) use ($todayStr) {
                $q->whereNull('scheduled_date')
                    ->orWhereDate('scheduled_date', '>=', $todayStr);
            })
            ->count();
        $overdueDosesCount = PepSchedule::where(function ($q) use ($todayStr) {
            $q->whereIn('status', ['Overdue', 'Missed'])
              ->orWhere(function ($q2) use ($todayStr) {
                  $q2->whereIn('status', ['Pending', 'Upcoming', 'Rescheduled'])
                     ->whereDate('scheduled_date', '<', $todayStr);
              });
        })->count();

        $pendingDoses = $pendingDosesCount + $rescheduledDosesCount;
        $totalTracked = $completedDoses + $rescheduledDosesCount + $pendingDosesCount + $overdueDosesCount;
        $complianceRate = $totalTracked > 0 ? (int) round(($completedDoses / $totalTracked) * 100) : 0;

        $vaccinationCompliance = [
            ['name' => 'Completed', 'value' => $completedDoses, 'color' => '#0D9488'],
            ['name' => 'Rescheduled', 'value' => $rescheduledDosesCount, 'color' => '#06B6D4'],
            ['name' => 'Pending', 'value' => $pendingDosesCount, 'color' => '#F59E0B'],
            ['name' => 'Missed Dose', 'value' => $overdueDosesCount, 'color' => '#F43F5E'],
        ];

        // Animal type distribution
        $animalPalette = ['#0D9488', '#06B6D4', '#F59E0B', '#64748B', '#8B5CF6'];
        $animalGroups = Incident::query()
            ->selectRaw("COALESCE(NULLIF(TRIM(animal_type), ''), 'Other') as animal, count(*) as total")
            ->groupBy('animal')
            ->orderByDesc('total')
            ->get();
        $totalIncidentsWithAnimal = $animalGroups->sum('total');
        $animalTypeDistribution = $animalGroups->map(function ($item, $index) use ($totalIncidentsWithAnimal, $animalPalette) {
            $count = (int) $item->total;
            $pct = $totalIncidentsWithAnimal > 0 ? (int) round(($count / $totalIncidentsWithAnimal) * 100) : 0;
            return [
                'type' => ucfirst(strtolower($item->animal)),
                'count' => $count,
                'pct' => $pct,
                'color' => $animalPalette[$index % count($animalPalette)],
            ];
        })->values();

        // High risk / top barangays
        $highRiskBarangaysList = Barangay::withCount('incidents')
            ->orderByDesc('incidents_count')
            ->orderBy('name')
            ->limit(5)
            ->get()
            ->map(function (Barangay $b) {
                $count = (int) $b->incidents_count;
                $level = match (true) {
                    $count >= 15 => 'Critical',
                    $count >= 8 => 'High',
                    $count >= 3 => 'Moderate',
                    default => 'Low',
                };
                $dotColor = match ($level) {
                    'Critical' => '#E11D48',
                    'High' => '#F43F5E',
                    'Moderate' => '#F59E0B',
                    default => '#0D9488',
                };
                $badgeClass = match ($level) {
                    'Critical' => 'text-destructive bg-destructive-bg',
                    'High' => 'text-warning bg-warning-bg',
                    'Moderate' => 'text-accent bg-accent-bg',
                    default => 'text-teal-700 bg-teal-50',
                };
                return [
                    'name' => $b->name,
                    'cases' => $count,
                    'level' => $level,
                    'dotColor' => $dotColor,
                    'badgeClass' => $badgeClass,
                ];
            })->values();

        // Today's PEP schedule for nurse dashboard
        $todaySchedules = PepSchedule::with(['incident.patient'])
            ->whereDate('scheduled_date', $todayStr)
            ->whereNotIn('status', ['Done', 'Completed', 'Cancelled', 'Skipped'])
            ->orderBy('id')
            ->limit(5)
            ->get()
            ->map(function (PepSchedule $schedule) {
                return [
                    'id' => $schedule->id,
                    'patient' => $schedule->incident?->patient?->full_name ?? 'Patient record pending',
                    'dose' => 'Day '.$schedule->dose_day,
                    'time' => '08:00 AM',
                    'status' => 'Due today',
                ];
            })->values();

        // Reminder & notification counts
        $dosesDueToday = PepSchedule::whereDate('scheduled_date', $todayStr)
            ->whereNotIn('status', ['Done', 'Completed', 'Cancelled', 'Skipped'])
            ->count();
        $remindersSentToday = Notification::whereDate('sent_at', $todayStr)
            ->where('status', 'Sent')
            ->count();
        $remindersPending = Notification::where('status', 'Pending')->count();
        $totalNotifications = Notification::count();

        return response()->json([
            'success' => true,
            'stats' => [
                'totalCases' => $totalCases,
                'activeCases' => $activeCases,
                'completedVaccinations' => $completedVaccinations,
                'caseCompletionRate' => $caseCompletionRate,
                'completedDoses' => $completedDoses,
                'totalDoses' => $totalTracked,
                'pendingDoses' => $pendingDoses,
                'highRiskBarangays' => $highRiskBarangays,
                'dosesDueToday' => $dosesDueToday,
                'overdueDoses' => $overdueDosesCount,
                'remindersSentToday' => $remindersSentToday,
                'remindersPending' => $remindersPending,
                'totalNotifications' => $totalNotifications,
                'complianceRate' => $complianceRate,
            ],
            'monthlyTrends' => $monthlyTrends,
            'vaccinationCompliance' => $vaccinationCompliance,
            'animalTypeDistribution' => $animalTypeDistribution,
            'highRiskBarangaysList' => $highRiskBarangaysList,
            'todaySchedules' => $todaySchedules,
            'recentIncidents' => $recentIncidents,
            'lowStockItems' => $lowStockItems,
        ]);
    }

    public function barangays(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => Cache::remember(
                'reference.barangays.v2',
                now()->addHours(12),
                fn () => Barangay::orderBy('name')->get()->toArray()
            ),
        ]);
    }

    public function patients(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', Rule::in([5, 10, 20, 25, 50])],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'barangay_id' => ['sometimes', 'nullable', 'integer', 'exists:barangays,id'],
        ]);
        $perPage = (int) ($filters['per_page'] ?? 20);
        $search = trim((string) ($filters['search'] ?? ''));
        $selectedBarangayName = filled($filters['barangay_id'] ?? null)
            ? Barangay::whereKey($filters['barangay_id'])->value('name')
            : null;

        $query = Patient::query()
            ->select([
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'suffix',
                'full_name',
                'age',
                'sex',
                'residence_barangay',
                'barangay_id',
                'contact_number',
                'created_at',
            ])
            ->with('barangay:id,name')
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function ($searchQuery) use ($like): void {
                    $searchQuery
                        ->where('full_name', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('middle_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('residence_barangay', 'like', $like)
                        ->orWhereHas('barangay', fn ($barangayQuery) => $barangayQuery->where('name', 'like', $like));
                });
            })
            ->when(
                filled($filters['barangay_id'] ?? null),
                fn ($query) => $query->where(function ($barangayFilterQuery) use ($filters, $selectedBarangayName): void {
                    $barangayFilterQuery->where('barangay_id', $filters['barangay_id']);
                    if (filled($selectedBarangayName)) {
                        $barangayFilterQuery->orWhereRaw('LOWER(residence_barangay) = ?', [strtolower((string) $selectedBarangayName)]);
                    }
                })
            )
            ->latest('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', (int) ($filters['page'] ?? 1));

        return response()->json([
            'success' => true,
            'data' => collect($paginator->items())->map(fn (Patient $patient) => $this->patientListPayload($patient))->values(),
            'pagination' => $this->paginationPayload($paginator),
        ]);
    }

    public function showPatient(Request $request, Patient $patient): JsonResponse
    {
        $patient->load(['barangay', 'incidents.barangay', 'incidents.pepSchedules', 'notifications']);

        $this->writeAudit($request, 'View record', 'Patients', $patient->id, 'Viewed patient record #'.$patient->id.'.');

        return response()->json([
            'success' => true,
            'data' => array_merge($this->patientPayload($patient), [
                'incidents' => $patient->incidents->map(fn (Incident $incident) => $this->incidentPayload($incident))->values(),
                'notifications' => $patient->notifications->values(),
            ]),
        ]);
    }

    public function storePatient(Request $request): JsonResponse
    {
        $data = $this->validatePatient($request, true);
        $patient = Patient::create($data);

        $this->writeAudit($request, 'Create record', 'Patients', $patient->id, 'Created patient record #'.$patient->id.'.');

        return response()->json([
            'success' => true,
            'data' => $this->patientPayload($patient->load('barangay')),
        ], 201);
    }

    public function updatePatient(Request $request, Patient $patient): JsonResponse
    {
        $patient->update($this->validatePatient($request, false));

        $this->writeAudit($request, 'Edit record', 'Patients', $patient->id, 'Updated patient record #'.$patient->id.'.');

        return response()->json([
            'success' => true,
            'data' => $this->patientPayload($patient->fresh('barangay')),
        ]);
    }

    public function deletePatient(Request $request, Patient $patient): JsonResponse
    {
        $patientId = $patient->id;

        DB::transaction(function () use ($request, $patient, $patientId): void {
            $patient->delete();
            $this->writeAudit($request, 'Delete record', 'Patients', $patientId, 'Deleted patient record #'.$patientId.'.');
        });

        return response()->json([
            'success' => true,
            'message' => 'Patient deleted.',
        ]);
    }

    public function incidents(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', Rule::in([5, 10, 20, 25, 50])],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', Rule::in(['Active', 'Completed', 'Missed', 'Lost to Follow-up'])],
            'barangay_id' => ['sometimes', 'nullable', 'integer', 'exists:barangays,id'],
        ]);
        $perPage = (int) ($filters['per_page'] ?? 20);
        $search = trim((string) ($filters['search'] ?? ''));

        $query = Incident::query()
            ->select([
                'id',
                'patient_id',
                'barangay_id',
                'incident_date',
                'animal_type',
                'bite_site',
                'who_category',
                'status',
            ])
            ->with([
                'patient:id,first_name,middle_name,last_name,suffix,full_name,contact_number',
                'barangay:id,name',
            ])
            ->withCount([
                'pepSchedules',
                'pepSchedules as completed_pep_schedules_count' => fn ($scheduleQuery) => $scheduleQuery
                    ->where(function ($completedQuery): void {
                        $completedQuery
                            ->whereNotNull('administered_date')
                            ->orWhereIn('status', ['Done', 'Completed']);
                    }),
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.$search.'%';
                $categorySearch = preg_replace('/^category\s+/i', '', $search) ?: $search;
                $categoryLike = '%'.$categorySearch.'%';
                $query->where(function ($searchQuery) use ($like, $categoryLike): void {
                    $searchQuery
                        ->where('animal_type', 'like', $like)
                        ->orWhere('bite_site', 'like', $like)
                        ->orWhere('who_category', 'like', $categoryLike)
                        ->orWhereHas('patient', function ($patientQuery) use ($like): void {
                            $patientQuery
                                ->where('full_name', 'like', $like)
                                ->orWhere('first_name', 'like', $like)
                                ->orWhere('middle_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like);
                        })
                        ->orWhereHas('barangay', fn ($barangayQuery) => $barangayQuery->where('name', 'like', $like));
                });
            })
            ->when(
                filled($filters['status'] ?? null),
                fn ($query) => $query->where('status', $filters['status'])
            )
            ->when(
                filled($filters['barangay_id'] ?? null),
                fn ($query) => $query->where('barangay_id', $filters['barangay_id'])
            )
            ->latest('incident_date')
            ->latest('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', (int) ($filters['page'] ?? 1));

        return response()->json([
            'success' => true,
            'data' => collect($paginator->items())->map(fn (Incident $incident) => $this->incidentListPayload($incident))->values(),
            'pagination' => $this->paginationPayload($paginator),
        ]);
    }

    public function showIncident(Request $request, Incident $incident): JsonResponse
    {
        $this->writeAudit($request, 'View record', 'Incidents', $incident->id, 'Viewed incident record #'.$incident->id.'.');

        return response()->json([
            'success' => true,
            'data' => $this->incidentPayload($incident->load(['patient', 'barangay', 'pepSchedules', 'whoCategoryConfirmer'])),
        ]);
    }

    public function storeIncident(Request $request): JsonResponse
    {
        $incident = DB::transaction(function () use ($request): Incident {
            $patient = $this->resolveIncidentPatient($request);
            $incident = Incident::create($this->incidentData($request, $patient));
            $this->createPepScheduleForIncident($incident);

            return $incident;
        });

        $this->writeAudit($request, 'Create record', 'Incidents', $incident->id, 'Created incident record #'.$incident->id.'.');

        return response()->json([
            'success' => true,
            'data' => $this->incidentPayload($incident->fresh(['patient', 'barangay', 'pepSchedules', 'whoCategoryConfirmer'])),
        ], 201);
    }

    public function updateIncident(Request $request, Incident $incident): JsonResponse
    {
        DB::transaction(function () use ($request, $incident): void {
            $patient = $this->resolveIncidentPatient($request, $incident->patient);
            $incidentData = $this->incidentData($request, $patient, $incident);
            $pepStartDateChanged = $incident->pep_start_date?->toDateString() !== $incidentData['pep_start_date'];

            if ($pepStartDateChanged && $incident->pepSchedules()->where(function ($query): void {
                $query->whereNotNull('administered_date')->orWhereIn('status', ['Done', 'Completed']);
            })->exists()) {
                throw ValidationException::withMessages([
                    'pep_start_date' => 'PEP Start Date cannot be changed after a dose has been completed.',
                ]);
            }

            if ($pepStartDateChanged && $incident->pepSchedules()->exists() && ! $request->boolean('confirm_pep_schedule_recalculation')) {
                throw ValidationException::withMessages([
                    'pep_start_date' => 'Confirm recalculation of the pending PEP schedule from the new Day 0 date.',
                ]);
            }

            $incident->update($incidentData);
            $updatedIncident = $incident->fresh();
            $this->syncPepScheduleForIncident($updatedIncident, $pepStartDateChanged);
        });

        $this->writeAudit($request, 'Edit record', 'Incidents', $incident->id, 'Updated incident record #'.$incident->id.'.');

        return response()->json([
            'success' => true,
            'data' => $this->incidentPayload($incident->fresh(['patient', 'barangay', 'pepSchedules', 'whoCategoryConfirmer'])),
        ]);
    }

    public function deleteIncident(Request $request, Incident $incident): JsonResponse
    {
        $patient = $incident->patient;
        $incidentId = $incident->id;

        DB::transaction(function () use ($request, $incident, $incidentId, $patient): void {
            $incident->delete();
            $this->writeAudit($request, 'Delete record', 'Incidents', $incidentId, 'Deleted incident record #'.$incidentId.'.');

            if ($patient && ! $patient->incidents()->exists()) {
                $patient->delete();
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Incident deleted.',
        ]);
    }

    public function pepSchedule(): JsonResponse
    {
        $schedule = PepSchedule::query()
            ->select([
                'id',
                'incident_id',
                'dose_day',
                'scheduled_date',
                'administered_date',
                'administration_route',
                'vaccine_type',
                'vaccine_lot_number',
                'administered_by',
                'status',
                'notes',
                'inventory_batch_id',
            ])
            ->with([
                'incident' => fn ($query) => $query->select([
                    'id',
                    'patient_id',
                    'barangay_id',
                    'pep_start_date',
                    'who_category',
                ]),
                'incident.patient' => fn ($query) => $query->select([
                    'id',
                    'first_name',
                    'middle_name',
                    'last_name',
                    'suffix',
                    'full_name',
                    'contact_number',
                    'sms_consent',
                ]),
                'incident.barangay:id,name',
                'administrator:id,name',
                'inventoryBatch:id',
                'inventoryTransaction:id,pep_schedule_id',
            ])
            ->orderBy('scheduled_date')
            ->get()
            ->map(fn (PepSchedule $item) => $this->pepScheduleListPayload($item))
            ->values();

        return response()->json(['success' => true, 'data' => $schedule]);
    }

    public function pepDoseInventoryOptions(): JsonResponse
    {
        try {
            $hasBrand = Schema::hasColumn('inventory', 'brand');
            $columns = ['id', 'item_name', 'item_type', 'current_stock'];
            if ($hasBrand) {
                $columns[] = 'brand';
            }

            $items = Inventory::query()
                ->select($columns)
                ->whereHas('batches', fn ($query) => $query
                    ->where('quantity_remaining', '>', 0)
                    ->whereDate('expiry_date', '>=', today()))
                ->with(['batches' => fn ($query) => $query
                    ->select([
                        'id',
                        'inventory_id',
                        'batch_number',
                        'quantity_remaining',
                        'expiry_date',
                    ])
                    ->where('quantity_remaining', '>', 0)
                    ->whereDate('expiry_date', '>=', today())
                    ->orderBy('expiry_date')
                    ->orderBy('id')])
                ->orderBy('item_name')
                ->get()
                ->filter(fn (Inventory $inventory) => $this->isSelectablePepVaccineInventory($inventory))
                ->map(function (Inventory $inventory) {
                    $usableBatchStock = (int) $inventory->batches->sum('quantity_remaining');
                    $effectiveStock = (int) $inventory->current_stock > 0
                        ? (int) $inventory->current_stock
                        : $usableBatchStock;

                    return [
                        'id' => $inventory->id,
                        'item_name' => $inventory->item_name,
                        'current_stock' => $effectiveStock,
                        'batches' => $inventory->batches->map(fn (InventoryBatch $batch) => [
                            'id' => $batch->id,
                            'inventory_id' => $batch->inventory_id,
                            'batch_number' => $batch->batch_number,
                            'quantity_remaining' => $batch->quantity_remaining,
                            'expiry_date' => optional($batch->expiry_date)->toDateString(),
                        ])->values(),
                    ];
                })
                ->values();

            // Vaccine products without a usable lot/batch cannot be selected:
            // doses must be traceable to a specific unexpired batch with remaining quantity.
            $eligibleIds = $items->pluck('id')->all();
            $unavailable = Inventory::query()
                ->select($columns)
                ->whereNotIn('id', $eligibleIds)
                ->withCount([
                    'batches',
                    'batches as unexpired_batches_count' => fn ($query) => $query->whereDate('expiry_date', '>=', today()),
                    'batches as usable_batches_count' => fn ($query) => $query
                        ->where('quantity_remaining', '>', 0)
                        ->whereDate('expiry_date', '>=', today()),
                ])
                ->orderBy('item_name')
                ->get()
                ->filter(fn (Inventory $inventory) => $this->isEligiblePepVaccineInventory($inventory))
                ->map(fn (Inventory $inventory) => [
                    'id' => $inventory->id,
                    'item_name' => $inventory->item_name,
                    'current_stock' => $inventory->current_stock,
                    'reason' => match (true) {
                        (int) $inventory->batches_count === 0 => 'no_batch',
                        (int) $inventory->unexpired_batches_count === 0 => 'batches_expired',
                        (int) $inventory->usable_batches_count > 0 => 'product_stock_zero',
                        default => 'batches_depleted',
                    },
                ])
                ->values();

            return response()->json([
                'success' => true,
                'data' => $items,
                'meta' => ['unavailable' => $unavailable],
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to load PEP dose inventory options', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to load vaccine inventory options: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function updatePepSchedule(Request $request, PepSchedule $schedule): JsonResponse
    {
        $data = $request->validate([
            'administered_date' => ['nullable', 'date'],
            'scheduled_date' => ['nullable', 'date'],
            'vaccine_type' => ['nullable', 'string', 'max:100'],
            'vaccine_lot_number' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['Pending', 'Upcoming', 'Done', 'Completed', 'Missed', 'Skipped', 'Rescheduled', 'Cancelled'])],
            'notes' => ['nullable', 'string'],
        ]);

        if ($schedule->administered_date || in_array($schedule->status, ['Done', 'Completed'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Completed doses are read-only.',
            ], 409);
        }

        if (in_array($data['status'] ?? null, ['Done', 'Completed'], true) || ! empty($data['administered_date'])) {
            return response()->json([
                'success' => false,
                'message' => 'Use the record-dose operation to complete a PEP dose.',
            ], 422);
        }

        $schedule->update($data);
        $action = match ($data['status'] ?? null) {
            'Completed', 'Done' => 'Mark vaccination as completed',
            'Rescheduled' => 'Reschedule appointment',
            'Cancelled' => 'Cancel appointment',
            default => 'Edit record',
        };
        $this->writeAudit($request, $action, 'PEP Schedule', $schedule->id, 'Updated PEP schedule dose day '.$schedule->dose_day.'.');

        return response()->json([
            'success' => true,
            'data' => $this->pepSchedulePayload($schedule->fresh(['incident.patient', 'administrator', 'inventoryBatch.inventory', 'inventoryTransaction.batch'])),
        ]);
    }

    public function recordPepDose(Request $request, PepSchedule $schedule): JsonResponse
    {
        $data = $request->validate([
            'administered_date' => ['required', 'date', 'before_or_equal:today'],
            'administration_route' => ['required', Rule::in(['Intradermal', 'Intramuscular'])],
            'inventory_id' => ['required', 'integer'],
            'inventory_batch_id' => ['required', 'integer'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $result = DB::transaction(function () use ($request, $schedule, $data) {
            $lockedSchedule = PepSchedule::query()
                ->whereKey($schedule->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSchedule->administered_date || in_array($lockedSchedule->status, ['Done', 'Completed'], true)) {
                abort(response()->json([
                    'success' => false,
                    'message' => 'This dose has already been recorded.',
                ], 409));
            }

            $inventory = Inventory::query()
                ->whereKey($data['inventory_id'])
                ->lockForUpdate()
                ->first();

            if (! $inventory) {
                throw ValidationException::withMessages([
                    'inventory_id' => 'The selected vaccine inventory item does not exist.',
                ]);
            }

            $batch = InventoryBatch::query()
                ->whereKey($data['inventory_batch_id'])
                ->lockForUpdate()
                ->first();

            if (! $batch) {
                throw ValidationException::withMessages([
                    'inventory_batch_id' => 'The selected vaccine batch does not exist.',
                ]);
            }

            if ((int) $batch->inventory_id !== (int) $inventory->id) {
                throw ValidationException::withMessages([
                    'inventory_batch_id' => 'The selected batch does not belong to this inventory item.',
                ]);
            }

            $matchedCatalog = InventoryProductCatalog::match($inventory->item_name, $inventory->brand ?? null);

            if (! $this->isEligiblePepVaccineInventory($inventory)) {
                if (strcasecmp(trim((string) $inventory->item_type), 'Vaccine') !== 0 && ($matchedCatalog['item_type'] ?? null) !== 'Vaccine') {
                    throw ValidationException::withMessages([
                        'inventory_id' => 'The selected inventory item is not classified as a vaccine.',
                    ]);
                }

                throw ValidationException::withMessages([
                    'inventory_id' => 'The selected inventory item is not an eligible vaccine product for this PEP dose.',
                ]);
            }

            $administeredDate = Carbon::parse($data['administered_date'])->startOfDay();
            if (! $batch->expiry_date || $batch->expiry_date->startOfDay()->lt($administeredDate) || $batch->expiry_date->startOfDay()->lt(today())) {
                throw ValidationException::withMessages([
                    'inventory_batch_id' => 'The selected vaccine batch has expired.',
                ]);
            }

            $doseQuantity = 1;
            if ((int) $batch->quantity_remaining < $doseQuantity) {
                throw ValidationException::withMessages([
                    'inventory_batch_id' => 'The selected vaccine batch is out of stock.',
                ]);
            }

            $effectiveInventoryStock = (int) $inventory->current_stock > 0
                ? (int) $inventory->current_stock
                : ($matchedCatalog !== null ? (int) $inventory->batches()->where('quantity_remaining', '>', 0)->whereDate('expiry_date', '>=', today())->sum('quantity_remaining') : 0);

            if ($effectiveInventoryStock < $doseQuantity) {
                throw ValidationException::withMessages([
                    'inventory_id' => 'The selected vaccine inventory item is out of stock.',
                ]);
            }

            $batch->update([
                'quantity_remaining' => (int) $batch->quantity_remaining - $doseQuantity,
            ]);

            $inventoryUpdates = [
                'current_stock' => max(0, $effectiveInventoryStock - $doseQuantity),
                'updated_by' => $request->user()->id,
            ];
            if ($matchedCatalog !== null && ! empty($matchedCatalog['item_type']) && $inventory->item_type !== $matchedCatalog['item_type']) {
                $inventoryUpdates['item_type'] = $matchedCatalog['item_type'];
            }

            $inventory->update($inventoryUpdates);
            $this->syncInventoryNearestExpiry($inventory->fresh());

            InventoryTransaction::create([
                'inventory_id' => $inventory->id,
                'inventory_batch_id' => $batch->id,
                'pep_schedule_id' => $lockedSchedule->id,
                'transaction_type' => 'Used',
                'quantity' => $doseQuantity,
                'transaction_date' => $administeredDate->toDateString(),
                'notes' => 'PEP Dose Day '.$lockedSchedule->dose_day.' ('.$data['administration_route'].') administered.'.(blank($data['remarks'] ?? null) ? '' : ' '.trim($data['remarks'])),
                'created_by' => $request->user()->id,
            ]);

            $lockedSchedule->update([
                'status' => 'Done',
                'administered_date' => $administeredDate->toDateString(),
                'administration_route' => $data['administration_route'],
                'administered_by' => $request->user()->id,
                'vaccine_type' => $inventory->item_name,
                'vaccine_lot_number' => $batch->batch_number,
                'inventory_batch_id' => $batch->id,
                'notes' => blank($data['remarks'] ?? null) ? null : trim($data['remarks']),
            ]);

            $this->writeAudit(
                $request,
                'Mark vaccination as completed',
                'PEP Schedule',
                $lockedSchedule->id,
                'Recorded PEP dose day '.$lockedSchedule->dose_day.' via '.$data['administration_route'].' using vaccine batch '.$batch->batch_number.' and deducted 1 '.$inventory->unit.' from inventory.'
            );

            return [
                'schedule' => $lockedSchedule->fresh(['incident.patient', 'incident.barangay', 'administrator', 'inventoryBatch.inventory', 'inventoryTransaction.batch']),
            ];
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Dose recorded and vaccine inventory updated.',
            'already_recorded' => false,
            'inventory_automatically_deducted' => true,
            'data' => $this->pepSchedulePayload($result['schedule']),
        ]);
    }

    public function reschedulePepSchedule(Request $request, PepSchedule $schedule): JsonResponse
    {
        $data = $request->validate([
            'scheduled_date' => ['required', 'date', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        if ($schedule->administered_date || in_array($schedule->status, ['Done', 'Completed'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Completed doses cannot be rescheduled.',
            ], 422);
        }

        if (! $schedule->scheduled_date || ! $schedule->scheduled_date->isBefore(today())) {
            return response()->json([
                'success' => false,
                'message' => 'Only overdue doses can be rescheduled.',
            ], 422);
        }

        $originalDate = $schedule->scheduled_date->toDateString();
        $newDate = Carbon::parse($data['scheduled_date'])->toDateString();
        $historyEntry = sprintf(
            'Manually rescheduled from %s to %s by %s. Reason: %s',
            $originalDate,
            $newDate,
            $request->user()?->name ?? $request->user()?->full_name ?? 'Authorized staff',
            trim($data['reason'])
        );

        $schedule->update([
            'scheduled_date' => $newDate,
            'status' => 'Upcoming',
            'notes' => collect([$schedule->notes, $historyEntry])->filter()->implode("\n"),
        ]);

        $this->writeAudit(
            $request,
            'Reschedule appointment',
            'PEP Schedule',
            $schedule->id,
            'Rescheduled PEP dose day '.$schedule->dose_day.' from '.$originalDate.' to '.$newDate.'.'
        );

        return response()->json([
            'success' => true,
            'data' => $this->pepSchedulePayload($schedule->fresh(['incident.patient', 'administrator'])),
        ]);
    }

    public function inventory(): JsonResponse
    {
        $items = Inventory::with(['batches', 'transactions'])
            ->orderBy('item_name')
            ->get()
            ->map(fn (Inventory $item) => $this->inventoryPayload($item))
            ->values();

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => [
                'catalog' => InventoryProductCatalog::all(),
            ],
        ]);
    }

    public function storeInventory(Request $request): JsonResponse
    {
        if (! $request->has('current_stock') || $request->input('current_stock') === '' || $request->input('current_stock') === null) {
            $request->merge(['current_stock' => 0]);
        }

        $data = $this->inventoryData($request);

        if ($this->findDuplicateInventoryItem($data['item_name'])) {
            throw ValidationException::withMessages([
                'item_name' => 'This product is already registered in Inventory. Use Add Batch / Restock to add a new lot and stock quantity.',
            ]);
        }

        $requiresInitialBatch = (int) $data['current_stock'] > 0 || $request->filled('batch_number');
        $batchData = [];

        if ($requiresInitialBatch) {
            $batchData = $request->validate([
                'batch_number' => ['required', 'string', 'max:100'],
                'expiry_date' => ['required', 'date'],
                'received_date' => ['nullable', 'date', 'before_or_equal:today'],
                'supplier' => ['nullable', 'string', 'max:150'],
                'notes' => ['nullable', 'string'],
            ], [
                'batch_number.required' => 'Batch / lot number is required when registering initial stock greater than 0.',
                'expiry_date.required' => 'Expiry date is required when registering initial stock greater than 0.',
            ]);

            if ((int) $data['current_stock'] < 1) {
                throw ValidationException::withMessages([
                    'current_stock' => 'Initial stock must be at least 1 when recording an initial lot/batch.',
                ]);
            }
        }

        $item = DB::transaction(function () use ($request, $data, $requiresInitialBatch, $batchData) {
            $item = Inventory::create([
                ...$data,
                'updated_by' => $request->user()?->id,
            ]);

            if ($requiresInitialBatch) {
                $receivedDate = $batchData['received_date'] ?? now()->toDateString();
                $batch = $item->batches()->create([
                    'batch_number' => trim($batchData['batch_number']),
                    'quantity_received' => (int) $data['current_stock'],
                    'quantity_remaining' => (int) $data['current_stock'],
                    'expiry_date' => $batchData['expiry_date'],
                    'received_date' => $receivedDate,
                    'supplier' => $batchData['supplier'] ?? null,
                    'notes' => $batchData['notes'] ?? null,
                    'created_by' => $request->user()?->id,
                ]);

                $this->syncInventoryNearestExpiry($item->fresh());

                InventoryTransaction::create([
                    'inventory_id' => $item->id,
                    'inventory_batch_id' => $batch->id,
                    'transaction_type' => 'Restocked',
                    'quantity' => (int) $data['current_stock'],
                    'transaction_date' => $receivedDate,
                    'notes' => 'Initial Batch/Lot '.trim($batchData['batch_number']).' received.'.(! empty($batchData['notes']) ? ' '.$batchData['notes'] : ''),
                    'created_by' => $request->user()?->id,
                ]);
            }

            $this->writeAudit(
                $request,
                'Create record',
                'Inventory',
                $item->id,
                'Created inventory product '.$item->item_name.' (stock: '.$item->current_stock.' '.$item->unit.').'
            );

            return $item;
        });

        return response()->json([
            'success' => true,
            'data' => $this->inventoryPayload($item->fresh(['batches', 'transactions'])),
        ], 201);
    }

    public function updateInventory(Request $request, Inventory $inventory): JsonResponse
    {
        if ($this->isNurseVaccinator($request->user()) && collect($request->only(['item_name', 'item_type', 'unit', 'reorder_level', 'expiry_date']))->filter(fn ($value) => $value !== null && $value !== '')->isNotEmpty()) {
            return response()->json([
                'success' => false,
                'error' => 'Nurse/Vaccinator can record usage but cannot edit inventory item details.',
            ], 403);
        }

        $oldStock = (int) $inventory->current_stock;
        $data = $this->inventoryData($request, true);
        $isStockTransaction = $request->filled('transaction_type');

        // Editing product metadata (without a stock transaction) must never silently modify current_stock.
        if (! $isStockTransaction) {
            unset($data['current_stock']);
        }

        if (isset($data['item_name']) && $this->findDuplicateInventoryItem($data['item_name'], $inventory->id)) {
            throw ValidationException::withMessages([
                'item_name' => 'This product is already registered in Inventory. Use Add Batch / Restock to add a new lot and stock quantity.',
            ]);
        }

        $newStock = array_key_exists('current_stock', $data) ? (int) $data['current_stock'] : $oldStock;
        $stockDelta = $newStock - $oldStock;
        $batch = null;

        if ($this->isNurseVaccinator($request->user())) {
            if (! in_array($request->input('transaction_type'), ['Used', 'Dispensed'], true) || $stockDelta >= 0) {
                return response()->json([
                    'success' => false,
                    'error' => 'Nurse/Vaccinator can only record used or dispensed stock.',
                ], 403);
            }

            if ($inventory->batches()->where('quantity_remaining', '>', 0)->exists() && ! $request->filled('inventory_batch_id')) {
                return response()->json([
                    'success' => false,
                    'error' => 'Please select the affected batch/lot.',
                ], 422);
            }
        }

        if ($request->filled('inventory_batch_id')) {
            $batch = $inventory->batches()->whereKey($request->input('inventory_batch_id'))->first();

            if (! $batch) {
                return response()->json([
                    'success' => false,
                    'error' => 'Selected batch was not found for this inventory item.',
                ], 422);
            }

            if ($stockDelta < 0 && abs($stockDelta) > (int) $batch->quantity_remaining) {
                return response()->json([
                    'success' => false,
                    'error' => 'Selected batch does not have enough remaining stock.',
                ], 422);
            }
        }

        DB::transaction(function () use ($request, $inventory, $data, $oldStock, $stockDelta, $batch, $isStockTransaction) {
            $data['updated_by'] = $request->user()?->id;
            $inventory->update($data);

            if ($batch && $stockDelta !== 0) {
                $nextBatchRemaining = (int) $batch->quantity_remaining + $stockDelta;
                $batch->update([
                    'quantity_remaining' => max(0, $nextBatchRemaining),
                    'quantity_received' => max((int) $batch->quantity_received, max(0, $nextBatchRemaining)),
                ]);
                $totalBatchStock = (int) $inventory->batches()->sum('quantity_remaining');
                $inventory->update(['current_stock' => max(0, $totalBatchStock)]);
                $this->syncInventoryNearestExpiry($inventory->fresh());
            }

            if ($isStockTransaction || $oldStock !== (int) $inventory->current_stock) {
                $txType = $this->normalizeTransactionType($request->input('transaction_type'));
                $txQty = abs((int) $inventory->current_stock - $oldStock);

                InventoryTransaction::create([
                    'inventory_id' => $inventory->id,
                    'inventory_batch_id' => $batch?->id,
                    'transaction_type' => $txType,
                    'quantity' => $txQty,
                    'transaction_date' => $request->input('transaction_date') ?: now()->toDateString(),
                    'notes' => $request->input('notes'),
                    'created_by' => $request->user()?->id,
                ]);

                $this->writeAudit(
                    $request,
                    'Adjust stock',
                    'Inventory',
                    $inventory->id,
                    'Adjusted stock ('.$txType.') for '.$inventory->item_name.' from '.$oldStock.' to '.$inventory->current_stock.' '.$inventory->unit.'.'
                );
            } else {
                $this->writeAudit(
                    $request,
                    'Edit record',
                    'Inventory',
                    $inventory->id,
                    'Updated inventory product details for '.$inventory->item_name.'.'
                );
            }
        });

        return response()->json([
            'success' => true,
            'data' => $this->inventoryPayload($inventory->fresh(['batches', 'transactions'])),
        ]);
    }

    public function deleteInventory(Request $request, Inventory $inventory): JsonResponse
    {
        $hasPepDoseReferences = PepSchedule::query()
            ->whereIn('inventory_batch_id', $inventory->batches()->select('id'))
            ->exists()
            || $inventory->transactions()->whereNotNull('pep_schedule_id')->exists();

        if ($hasPepDoseReferences) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete '.$inventory->item_name.' because it is referenced by recorded PEP vaccination dose(s). Clinical records cannot be orphaned.',
            ], 422);
        }

        $batchCount = $inventory->batches()->count();
        if ($batchCount > 0) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete '.$inventory->item_name.' because it still has '.$batchCount.' recorded lot/batch(es). Open View Lots to delete unused test lots first; if a lot has clinical or transaction history, the product must be retained.',
            ], 422);
        }

        if ($inventory->transactions()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete '.$inventory->item_name.' because it has existing stock transaction history. Products with historical stock movements cannot be permanently deleted.',
            ], 422);
        }

        $itemId = $inventory->id;
        $itemName = $inventory->item_name;
        $stock = (int) $inventory->current_stock;
        $unit = $inventory->unit;

        DB::transaction(function () use ($request, $inventory, $itemId, $itemName, $stock, $unit): void {
            $inventory->delete();
            $this->writeAudit(
                $request,
                'Delete record',
                'Inventory',
                $itemId,
                'Deleted inventory product '.$itemName.' (stock: '.$stock.' '.$unit.').'
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Inventory product '.$itemName.' deleted permanently.',
        ]);
    }

    public function inventoryBatches(Inventory $inventory): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $inventory->batches()
                ->orderBy('expiry_date')
                ->get()
                ->map(fn (InventoryBatch $batch) => $this->inventoryBatchPayload($batch))
                ->values(),
        ]);
    }

    public function storeInventoryBatch(Request $request, Inventory $inventory): JsonResponse
    {
        $data = $request->validate([
            'batch_number' => ['required', 'string', 'max:100', Rule::unique('inventory_batches')->where('inventory_id', $inventory->id)],
            'quantity_received' => ['required', 'integer', 'min:1'],
            'expiry_date' => ['required', 'date'],
            'received_date' => ['required', 'date', 'before_or_equal:today'],
            'supplier' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string'],
        ]);

        $batch = DB::transaction(function () use ($request, $inventory, $data) {
            $hadExistingBatches = $inventory->batches()->exists();

            $batch = $inventory->batches()->create([
                ...$data,
                'quantity_remaining' => $data['quantity_received'],
                'created_by' => $request->user()?->id,
            ]);

            $catalogMatch = InventoryProductCatalog::match($inventory->item_name, $inventory->brand ?? null);
            $usableBatchStock = (int) $inventory->batches()
                ->where('quantity_remaining', '>', 0)
                ->whereDate('expiry_date', '>=', today())
                ->sum('quantity_remaining');

            $nextStock = $hadExistingBatches
                ? max((int) $inventory->current_stock + (int) $data['quantity_received'], $usableBatchStock)
                : (int) $data['quantity_received'];

            $inventoryUpdates = [
                'current_stock' => $nextStock,
                'updated_by' => $request->user()?->id,
            ];
            if ($catalogMatch !== null && ! empty($catalogMatch['item_type']) && $inventory->item_type !== $catalogMatch['item_type']) {
                $inventoryUpdates['item_type'] = $catalogMatch['item_type'];
            }

            $inventory->update($inventoryUpdates);
            $this->syncInventoryNearestExpiry($inventory->fresh());

            InventoryTransaction::create([
                'inventory_id' => $inventory->id,
                'inventory_batch_id' => $batch->id,
                'transaction_type' => 'Restocked',
                'quantity' => $data['quantity_received'],
                'transaction_date' => $data['received_date'],
                'notes' => 'Batch/Lot '.$data['batch_number'].' received.'.(! empty($data['notes']) ? ' '.$data['notes'] : ''),
                'created_by' => $request->user()?->id,
            ]);

            $this->writeAudit(
                $request,
                'Add batch',
                'Inventory',
                $batch->id,
                'Added lot/batch '.$batch->batch_number.' ('.$batch->quantity_received.' '.$inventory->unit.') for '.$inventory->item_name.'.'
            );

            return $batch;
        });

        return response()->json([
            'success' => true,
            'data' => $this->inventoryPayload($inventory->fresh(['batches', 'transactions'])),
            'batch' => $this->inventoryBatchPayload($batch->fresh()),
        ], 201);
    }

    public function deleteInventoryBatch(Request $request, Inventory $inventory, InventoryBatch $batch): JsonResponse
    {
        if ((int) $batch->inventory_id !== (int) $inventory->id) {
            return response()->json([
                'success' => false,
                'message' => 'The selected lot/batch does not belong to this inventory product.',
            ], 422);
        }

        $hasPepDoseReference = $batch->pepSchedules()->exists()
            || $batch->transactions()->whereNotNull('pep_schedule_id')->exists();

        if ($hasPepDoseReference) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete lot/batch '.$batch->batch_number.' because it is referenced by a recorded PEP vaccination dose. Clinical vaccination records cannot be altered. Use Adjust Stock if you need to correct remaining quantity.',
            ], 422);
        }

        if ($this->batchHasDependentTransactions($batch)) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete lot/batch '.$batch->batch_number.' because it has linked stock transactions or recorded usage. Use Adjust Stock to correct or zero out remaining stock without removing transaction history.',
            ], 422);
        }

        $batchId = $batch->id;
        $batchNumber = $batch->batch_number;
        $removedQty = (int) $batch->quantity_remaining;

        DB::transaction(function () use ($request, $inventory, $batch, $batchId, $batchNumber, $removedQty): void {
            // Remove the auto-created initial receiving transaction for this unused batch so no orphan log remains.
            $batch->transactions()->delete();
            $batch->delete();

            $remainingBatchCount = $inventory->batches()->count();
            $nextStock = $remainingBatchCount > 0
                ? (int) $inventory->batches()->sum('quantity_remaining')
                : max(0, (int) $inventory->current_stock - $removedQty);

            $inventory->update([
                'current_stock' => $nextStock,
                'updated_by' => $request->user()?->id,
            ]);
            $this->syncInventoryNearestExpiry($inventory->fresh());

            $this->writeAudit(
                $request,
                'Delete record',
                'Inventory',
                $batchId,
                'Deleted unused lot/batch '.$batchNumber.' ('.$removedQty.' '.$inventory->unit.') from '.$inventory->item_name.'.'
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Lot/batch '.$batchNumber.' deleted permanently and stock total updated.',
            'data' => $this->inventoryPayload($inventory->fresh(['batches', 'transactions'])),
        ]);
    }

    private function batchHasDependentTransactions(InventoryBatch $batch): bool
    {
        if ((int) $batch->quantity_remaining !== (int) $batch->quantity_received) {
            return true;
        }

        $transactions = $batch->transactions()->get();
        if ($transactions->isEmpty()) {
            return false;
        }

        if ($transactions->count() > 1) {
            return true;
        }

        /** @var InventoryTransaction $onlyTransaction */
        $onlyTransaction = $transactions->first();
        if ($onlyTransaction->pep_schedule_id !== null || $onlyTransaction->transaction_type !== 'Restocked') {
            return true;
        }

        if ((int) $onlyTransaction->quantity !== (int) $batch->quantity_received) {
            return true;
        }

        $notes = trim((string) $onlyTransaction->notes);
        $expectedBatchPrefix = 'Batch/Lot '.$batch->batch_number.' received.';
        $expectedInitialPrefix = 'Initial Batch/Lot '.$batch->batch_number.' received.';

        return ! str_starts_with($notes, $expectedBatchPrefix)
            && ! str_starts_with($notes, $expectedInitialPrefix);
    }

    public function users(Request $request): JsonResponse
    {
        $query = User::query();

        if (Schema::hasColumn('users', 'approval_status')) {
            $query->orderByRaw("CASE approval_status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END");
        } else {
            $query->orderBy('is_active');
        }

        if (Schema::hasColumn('users', 'last_name')) {
            $query->orderByRaw("CASE WHEN last_name IS NULL OR last_name = '' THEN name ELSE last_name END")
                ->orderByRaw("CASE WHEN first_name IS NULL OR first_name = '' THEN name ELSE first_name END");
        } else {
            $query->orderBy('name');
        }

        $users = $query->get();

        if ($this->isClinicAdmin($request->user())) {
            $users = $users->reject(fn (User $user) => $this->isSystemAdminUser($user));
        }

        return response()->json([
            'success' => true,
            'data' => $users
                ->map(fn (User $user) => $this->userPayload($user))
                ->values(),
        ]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'role' => ['required', Rule::in(self::USER_ROLE_OPTIONS)],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => PasswordPolicy::rules(false),
            'status' => ['nullable', Rule::in(['Active', 'Inactive'])],
        ]);

        if ($this->isClinicAdmin($request->user()) && $this->canonicalUserRole($data['role']) === 'system_admin') {
            return $this->systemAdminUserForbiddenResponse();
        }

        $values = [
            'name' => $data['name'],
            'email' => strtolower(trim($data['email'])),
            'role' => $this->storableUserRole($data['role']),
            'phone' => $data['phone'] ?? null,
            'password' => $data['password'] ?? DefaultAdminAccount::PASSWORD,
            'is_active' => ($data['status'] ?? 'Active') === 'Active',
        ];

        if (Schema::hasColumn('users', 'approval_status')) {
            $values['approval_status'] = 'approved';
        }

        $user = User::create($values);
        $this->writeAudit(
            $request,
            'Create record',
            'User Management',
            $user->id,
            'Created user account for '.$user->name.' ('.$user->email.', role: '.$this->canonicalUserRole($user->role).').'
        );

        return response()->json(['success' => true, 'data' => $this->userPayload($user)], 201);
    }

    public function updateUser(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'first_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'suffix' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'email', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['sometimes', Rule::in(self::USER_ROLE_OPTIONS)],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => PasswordPolicy::rules(false),
            'status' => ['nullable', Rule::in(['Active', 'Inactive'])],
        ]);

        if (array_key_exists('password', $data) && blank($data['password'])) {
            unset($data['password']);
        }

        if ($this->isClinicAdmin($request->user())) {
            if ($this->isSystemAdminUser($user) || (isset($data['role']) && $this->canonicalUserRole($data['role']) === 'system_admin')) {
                return $this->systemAdminUserForbiddenResponse();
            }
        }

        $actor = $request->user();
        $isSelfUpdate = $actor instanceof User && (int) $actor->id === (int) $user->id;

        if ($isSelfUpdate) {
            if (array_key_exists('status', $data) && $data['status'] === 'Inactive') {
                return response()->json([
                    'success' => false,
                    'message' => 'You cannot deactivate your own account.',
                    'error' => 'You cannot deactivate your own account.',
                ], 403);
            }

            if (isset($data['role']) && $this->canonicalUserRole($data['role']) !== $this->canonicalUserRole($user->role)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You cannot change or demote your own role.',
                    'error' => 'You cannot change or demote your own role.',
                ], 403);
            }
        }

        if (array_key_exists('status', $data)) {
            $data['is_active'] = $data['status'] === 'Active';
            unset($data['status']);
        }

        $structuredNameFields = ['first_name', 'middle_name', 'last_name', 'suffix'];
        $hasStructuredNameUpdate = collect($structuredNameFields)->contains(fn (string $field) => array_key_exists($field, $data));

        if ($hasStructuredNameUpdate) {
            $nameAttributes = array_merge($user->only($structuredNameFields), $data);
            $nameAttributes = array_map(
                fn ($value) => User::normalizeNamePart(is_string($value) ? $value : null),
                array_intersect_key($nameAttributes, array_flip($structuredNameFields))
            );

            if (blank($nameAttributes['first_name'] ?? null) || blank($nameAttributes['last_name'] ?? null)) {
                return response()->json([
                    'success' => false,
                    'message' => 'First name and last name are required when using structured name fields.',
                    'errors' => [
                        'first_name' => blank($nameAttributes['first_name'] ?? null) ? ['The first name field is required.'] : [],
                        'last_name' => blank($nameAttributes['last_name'] ?? null) ? ['The last name field is required.'] : [],
                    ],
                ], 422);
            }

            $data = array_merge($data, $nameAttributes);
            $data['name'] = User::composeDisplayName($nameAttributes);
        } elseif (array_key_exists('name', $data)) {
            $data['name'] = User::normalizeNamePart($data['name']) ?? '';
        }

        $wasActive = (bool) $user->is_active;
        $oldCanonicalRole = $this->canonicalUserRole($user->role);
        $passwordChanged = array_key_exists('password', $data) && ! blank($data['password']);

        if (isset($data['role'])) {
            $data['role'] = $this->storableUserRole($data['role']);
        }

        $user->update($data);

        $isNowActive = (bool) $user->is_active;
        $newCanonicalRole = $this->canonicalUserRole($user->role);
        $roleChanged = $oldCanonicalRole !== $newCanonicalRole;
        $deactivated = $wasActive && ! $isNowActive;
        $activated = ! $wasActive && $isNowActive;

        if ($deactivated || $passwordChanged || $roleChanged) {
            $user->tokens()->delete();
        }

        $loggedSecurityEvent = false;

        if ($roleChanged) {
            $this->writeAudit(
                $request,
                'Update role',
                'User Management',
                $user->id,
                'Updated role for '.$user->name.' ('.$user->email.') from '.$oldCanonicalRole.' to '.$newCanonicalRole.' and revoked active sessions.'
            );
            $loggedSecurityEvent = true;
        }

        if ($passwordChanged) {
            $passwordDescription = $isSelfUpdate
                ? 'Changed own account password for '.$user->name.' ('.$user->email.').'
                : 'Reset password for user account '.$user->name.' ('.$user->email.') and revoked active sessions.';
            $this->writeAudit($request, 'Reset password', 'User Management', $user->id, $passwordDescription);
            $loggedSecurityEvent = true;
        }

        if ($deactivated) {
            $this->writeAudit(
                $request,
                'Deactivate user',
                'User Management',
                $user->id,
                'Deactivated user account for '.$user->name.' ('.$user->email.') and revoked active sessions.'
            );
            $loggedSecurityEvent = true;
        } elseif ($activated) {
            $this->writeAudit(
                $request,
                'Activate user',
                'User Management',
                $user->id,
                'Activated user account for '.$user->name.' ('.$user->email.').'
            );
            $loggedSecurityEvent = true;
        }

        if (! $loggedSecurityEvent) {
            $this->writeAudit(
                $request,
                'Edit record',
                'User Management',
                $user->id,
                'Updated user account details for '.$user->name.' ('.$user->email.').'
            );
        }

        return response()->json(['success' => true, 'data' => $this->userPayload($user->fresh())]);
    }

    public function approveUser(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'role' => ['nullable', Rule::in(self::USER_ROLE_OPTIONS)],
        ]);

        if ($this->isClinicAdmin($request->user())) {
            if ($this->isSystemAdminUser($user) || (! blank($data['role'] ?? null) && $this->canonicalUserRole($data['role']) === 'system_admin')) {
                return $this->systemAdminUserForbiddenResponse();
            }
        }

        $updates = ['is_active' => true];

        if (Schema::hasColumn('users', 'approval_status')) {
            $updates['approval_status'] = 'approved';
        }

        if (! blank($data['role'] ?? null)) {
            $updates['role'] = $this->storableUserRole($data['role']);
        }

        $user->update($updates);
        $this->writeAudit(
            $request,
            'Approve user',
            'User Management',
            $user->id,
            'Approved account request for '.$user->name.' ('.$user->email.') with role '.$this->canonicalUserRole($user->role).'.'
        );

        return response()->json([
            'success' => true,
            'message' => 'Account approved successfully.',
            'data' => $this->userPayload($user->fresh()),
        ]);
    }

    public function rejectUser(Request $request, User $user): JsonResponse
    {
        if ($this->isClinicAdmin($request->user()) && $this->isSystemAdminUser($user)) {
            return $this->systemAdminUserForbiddenResponse();
        }

        if ($request->user() instanceof User && (int) $request->user()->id === (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot deactivate your own account.',
                'error' => 'You cannot deactivate your own account.',
            ], 403);
        }

        $updates = ['is_active' => false];

        if (Schema::hasColumn('users', 'approval_status')) {
            $updates['approval_status'] = 'rejected';
        }

        $user->update($updates);
        $user->tokens()->delete();
        $this->writeAudit(
            $request,
            'Reject user',
            'User Management',
            $user->id,
            'Rejected account request for '.$user->name.' ('.$user->email.') and revoked active sessions.'
        );

        return response()->json([
            'success' => true,
            'message' => 'Account request rejected.',
            'data' => $this->userPayload($user->fresh()),
        ]);
    }

    public function settings(): JsonResponse
    {
        $role = $this->canonicalUserRole(request()->user()?->role);
        $keys = array_values(array_diff($this->allowedSettingKeysForRole($role), self::SENSITIVE_SETTING_KEYS));

        return response()->json([
            'success' => true,
            'data' => Setting::whereIn('setting_key', $keys)
                ->whereNotIn('setting_key', self::SENSITIVE_SETTING_KEYS)
                ->orderBy('setting_key')
                ->get(),
            'meta' => [
                'sms_credentials_configured' => $role === 'system_admin' ? $this->smsCredentialsConfigured() : false,
            ],
        ]);
    }

    public function updateSetting(Request $request, string $key): JsonResponse
    {
        if (
            in_array($key, self::SENSITIVE_SETTING_KEYS, true)
            || ! in_array($key, $this->allowedSettingKeysForRole($request->user()?->role), true)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'This setting is not available for your role.',
                'error' => 'This setting is not available for your role.',
            ], 403);
        }

        if (! $request->exists('value')) {
            throw ValidationException::withMessages([
                'value' => ['The value field is required.'],
            ]);
        }

        $normalizedValue = $this->validateAndNormalizeSettingValue($key, $request->input('value'));
        $previousValue = Setting::where('setting_key', $key)->value('setting_value');

        $setting = Setting::updateOrCreate(
            ['setting_key' => $key],
            [
                'setting_value' => $normalizedValue,
                'updated_by' => $request->user()?->id,
            ]
        );

        $auditDescription = $this->shouldLogSettingValuesInAudit($key)
            ? 'Updated setting '.$key.' from '.($previousValue !== null && $previousValue !== '' ? $previousValue : 'default').' to '.($normalizedValue !== '' ? $normalizedValue : 'empty').'.'
            : 'Updated setting '.$key.'.';

        $this->writeAudit($request, 'Edit record', 'Settings', $setting->id, $auditDescription);

        return response()->json(['success' => true, 'data' => $setting]);
    }

    public function updateSmsCredentials(Request $request): JsonResponse
    {
        if (! SmsCredentials::databaseOverridesAllowed()) {
            return response()->json([
                'success' => false,
                'error' => 'SMS credentials are managed through server environment variables (TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN, TWILIO_FROM_NUMBER) in this environment.',
            ], 403);
        }

        $data = $request->validate([
            'account_sid' => ['required', 'string', 'max:255'],
            'auth_token' => ['required', 'string', 'max:255'],
            'from_number' => ['required', 'string', 'max:30'],
        ]);

        foreach ([
            'twilio_account_sid' => $data['account_sid'],
            'twilio_auth_token' => $data['auth_token'],
            'twilio_from_number' => $data['from_number'],
        ] as $key => $value) {
            Setting::updateOrCreate(
                ['setting_key' => $key],
                [
                    'setting_value' => $value,
                    'updated_by' => $request->user()?->id,
                ]
            );
        }

        $this->writeAudit($request, 'Edit record', 'Settings', null, 'Updated SMS service credentials.');

        return response()->json([
            'success' => true,
            'message' => 'SMS credentials updated.',
            'meta' => [
                'sms_credentials_configured' => $this->smsCredentialsConfigured(),
            ],
        ]);
    }

    public function testSms(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'regex:/^(09|\+639)\d{9}$/'],
            'message' => ['required', 'string', 'max:320'],
        ]);

        $phone = PhoneNumber::toE164($data['phone']);
        $result = app(SmsGateway::class)->send($phone, $data['message'], ['source' => 'settings_test']);
        [$status, $deliveryResponse] = $result->toTuple();

        $this->writeAudit($request, 'Send SMS', 'Settings', null, 'Sent test SMS to '.PhoneNumber::mask($phone).' marked as '.$status.'.');

        $messageText = $result->simulated
            ? 'Test SMS recorded in simulation mode (no real SMS was sent).'
            : ($status === 'Sent'
                ? 'Test SMS accepted by '.$result->provider.' gateway (awaiting handset delivery).'
                : 'Test SMS '.$status.'.');

        return response()->json([
            'success' => $status !== 'Failed',
            'message' => $messageText,
            'data' => [
                'status' => $status,
                'simulated' => $result->simulated,
                'provider' => $result->provider,
                'delivery_response' => $deliveryResponse,
            ],
        ], $status === 'Failed' ? 422 : 200);
    }

    public function todayScheduleAlerts(): JsonResponse
    {
        $schedules = PepSchedule::with(['incident.patient', 'incident.barangay'])
            ->whereDate('scheduled_date', '<=', today())
            ->whereNotIn('status', ['Done', 'Completed', 'Cancelled', 'Skipped'])
            ->orderBy('scheduled_date')
            ->orderBy('id')
            ->get()
            ->map(function (PepSchedule $schedule) {
                $incident = $schedule->incident;
                $patient = $incident?->patient;
                $barangay = $incident?->barangay;

                return [
                    'id' => $schedule->id,
                    'incident_id' => $schedule->incident_id,
                    'patient_name' => $patient?->full_name ?? 'Unknown Patient',
                    'contact_number' => $patient?->contact_number,
                    'barangay' => $barangay?->name ?? 'Unknown',
                    'dose_day' => $schedule->dose_day,
                    'scheduled_date' => optional($schedule->scheduled_date)->toDateString(),
                    'status' => $schedule->status,
                    'alert_type' => $schedule->scheduled_date?->isBefore(today()) ? 'overdue' : 'due_today',
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'count' => $schedules->count(),
            'data' => $schedules,
            'message' => $schedules->count() === 0
                ? 'No due or overdue PEP reminders.'
                : $schedules->count().' PEP reminder(s) require attention.',
        ]);
    }

    public function notifications(): JsonResponse
    {
        $notifications = Notification::with(['patient', 'incident'])
            ->latest('id')
            ->get()
            ->map(fn (Notification $notification) => [
                ...$notification->toArray(),
                'type' => $notification->notification_type,
                'sentAt' => optional($notification->sent_at)->format('Y-m-d H:i'),
                'read' => $notification->status !== 'Pending',
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => $notifications,
            'meta' => $this->notificationSummaryMeta(),
        ]);
    }

    public function notificationSummary(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'meta' => $this->notificationSummaryMeta(),
        ]);
    }

    public function sendSms(Request $request): JsonResponse
    {
        return $this->storeNotificationLog($request, 'SMS');
    }

    public function sendEmail(Request $request): JsonResponse
    {
        return $this->storeNotificationLog($request, 'Email');
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $filters = $this->auditLogFilters($request);
        $query = $this->auditLogQuery($filters);
        $total = (clone $query)->count();
        $todayCount = (clone $query)->whereDate('created_at', today())->count();
        $hasActionType = Schema::hasColumn('audit_logs', 'action_type');
        $criticalActions = [
            'Delete record',
            'Approve user',
            'Reject user',
            'Update role',
            'Reset password',
            'Activate user',
            'Deactivate user',
            'Failed login',
            'Login blocked',
        ];
        $criticalQuery = clone $query;
        $criticalCount = $hasActionType
            ? $criticalQuery->whereIn('action_type', $criticalActions)->count()
            : $criticalQuery->whereIn('action', $criticalActions)->count();
        $paginator = (clone $query)
            ->latest('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        return response()->json([
            'success' => true,
            'data' => collect($paginator->items())->map(fn (AuditLog $log) => $this->auditLogPayload($log))->values(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'summary' => [
                'total' => $total,
                'today' => $todayCount,
                'critical' => $criticalCount,
            ],
        ]);
    }

    public function downloadAuditLogs(Request $request)
    {
        $filters = $this->auditLogFilters($request);
        $format = $filters['format'];
        $logs = $this->auditLogQuery($filters)->latest('id')->get();
        $report = $this->auditLogReport($logs, $filters);
        $config = [
            'date_from' => $filters['date_from'],
            'date_to' => $filters['date_to'],
            'barangay' => 'All',
            'format' => $format,
        ];
        $baseName = $this->reportFileBaseName($report['title'], $config);

        $this->writeAudit($request, 'Export report', 'Audit Logs', null, 'Exported audit log report as '.$format.'.');

        if ($format === 'Excel') {
            $excel = $this->reportExcelContent($report, $config);

            return response($excel['content'], 200, [
                'Content-Type' => $excel['mime'],
                'Content-Disposition' => 'attachment; filename="'.$baseName.'.'.$excel['extension'].'"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        }

        return response($this->reportPdfContent($report, $config), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$baseName.'.pdf"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function devStatus(): JsonResponse
    {
        // Development diagnostics only. Fail closed: anything other than local/testing
        // (production, staging, or an unset environment) gets an opaque 404 before any
        // query runs, so no metadata or raw exception text can leak.
        if (! app()->environment(['local', 'testing'])) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        try {
            $admin = User::where('email', DefaultAdminAccount::EMAIL)->first();

            return response()->json([
                'success' => true,
                'database' => 'connected',
                'counts' => [
                    'users' => User::count(),
                    'barangays' => Barangay::count(),
                    'patients' => Patient::count(),
                    'incidents' => Incident::count(),
                    'inventory' => Inventory::count(),
                ],
                'admin' => [
                    'exists' => (bool) $admin,
                    'active' => (bool) $admin?->is_active,
                    'role' => $admin?->role,
                    'password_matches_seed' => $admin ? Hash::check(DefaultAdminAccount::PASSWORD, $admin->password) : false,
                ],
            ]);
        } catch (\Throwable $exception) {
            return response()->json([
                'success' => false,
                'database' => 'error',
                'error' => $exception->getMessage(),
            ], 500);
        }
    }

    public function reportSummary(Request $request): JsonResponse
    {
        $config = $this->reportConfig($request);
        $report = $this->buildReportData($config);

        return response()->json([
            'success' => true,
            'data' => $this->reportSummaryPayload($report, $config),
        ]);
    }

    public function downloadReport(Request $request)
    {
        $config = $this->reportConfig($request);
        $report = $this->buildReportData($config);
        $baseName = $this->reportFileBaseName($report['title'], $config);

        if ($config['format'] === 'Excel') {
            $excel = $this->reportExcelContent($report, $config);

            $this->writeAudit($request, 'Export report', 'Reports', null, 'Exported '.$report['title'].' as Excel.');

            return response($excel['content'], 200, [
                'Content-Type' => $excel['mime'],
                'Content-Disposition' => 'attachment; filename="'.$baseName.'.'.$excel['extension'].'"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        }

        $this->writeAudit($request, 'Export report', 'Reports', null, 'Exported '.$report['title'].' as PDF.');

        return response($this->reportPdfContent($report, $config), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$baseName.'.pdf"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    private function reportConfig(Request $request): array
    {
        $data = $request->validate([
            'type' => ['nullable', Rule::in(['monthly-incident', 'annual-vaccination', 'inventory', 'compliance', 'barangay-analysis'])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'barangay' => ['nullable', 'string', 'max:150'],
            'format' => ['nullable', Rule::in(['PDF', 'Excel'])],
        ]);

        $dateFrom = Carbon::parse($data['date_from'] ?? now()->startOfMonth()->toDateString())->startOfDay();
        $dateTo = Carbon::parse($data['date_to'] ?? now()->toDateString())->endOfDay();

        if ($dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo->copy()->startOfDay(), $dateFrom->copy()->endOfDay()];
        }

        return [
            'type' => $data['type'] ?? 'monthly-incident',
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'barangay' => $data['barangay'] ?? 'All',
            'format' => $data['format'] ?? 'PDF',
        ];
    }

    private function buildReportData(array $config): array
    {
        return match ($config['type']) {
            'annual-vaccination' => $this->vaccinationReportData($config),
            'inventory' => $this->inventoryReportData($config),
            'compliance' => $this->complianceReportData($config),
            'barangay-analysis' => $this->barangayReportData($config),
            default => $this->incidentReportData($config),
        };
    }

    private function incidentReportData(array $config): array
    {
        $incidents = $this->filteredIncidentQuery($config)
            ->with(['patient', 'barangay'])
            ->orderBy('incident_date')
            ->get();

        $categoryCounts = $incidents->groupBy(fn (Incident $incident) => $this->displayCategory($incident->who_category))
            ->map->count()
            ->sortKeys();
        $animalCounts = $incidents->groupBy('animal_type')->map->count()->sortKeys();
        $barangayCounts = $incidents->groupBy(fn (Incident $incident) => $incident->barangay?->name ?? 'Unknown')
            ->map->count()
            ->sortDesc();

        return [
            'title' => 'Monthly Incident Report',
            'sections' => ['Executive Summary', 'Cases by Barangay', 'WHO Category Distribution', 'Animal Type Breakdown', 'Patient Demographics', 'Incident Register'],
            'summary' => [
                ['label' => 'Total Bite Cases', 'value' => $incidents->count()],
                ['label' => 'Active Cases', 'value' => $incidents->where('status', 'Active')->count()],
                ['label' => 'Completed Cases', 'value' => $incidents->where('status', 'Completed')->count()],
                ['label' => 'Top Barangay', 'value' => $barangayCounts->keys()->first() ?? 'None'],
                ['label' => 'Top Animal Type', 'value' => $animalCounts->sortDesc()->keys()->first() ?? 'None'],
            ],
            'headers' => ['Date', 'Patient', 'Age/Sex', 'Barangay', 'Animal', 'Bite Site', 'WHO', 'Status'],
            'rows' => $incidents->map(fn (Incident $incident) => [
                optional($incident->incident_date)->toDateString(),
                $incident->patient?->full_name ?? 'Unknown',
                ($incident->patient?->age ?? '-').'/'.($incident->patient?->sex ?? '-'),
                $incident->barangay?->name ?? 'Unknown',
                $incident->animal_type,
                $incident->bite_site,
                $this->displayCategory($incident->who_category),
                $incident->status,
            ])->values()->all(),
            'breakdowns' => [
                'WHO Categories' => $this->collectionToPairs($categoryCounts),
                'Animal Types' => $this->collectionToPairs($animalCounts),
                'Barangays' => $this->collectionToPairs($barangayCounts),
            ],
        ];
    }

    private function vaccinationReportData(array $config): array
    {
        $schedules = $this->filteredPepScheduleQuery($config)
            ->with(['incident.patient', 'incident.barangay', 'administrator'])
            ->orderBy('scheduled_date')
            ->get();

        $done = $schedules->where('status', 'Done')->count();
        $total = $schedules->count();
        $statusCounts = $schedules->groupBy('status')->map->count()->sortKeys();

        return [
            'title' => 'Annual Vaccination Summary',
            'sections' => ['Dose Summary', 'PEP Completion', 'Doses by Status', 'Vaccination Register'],
            'summary' => [
                ['label' => 'Scheduled Doses', 'value' => $total],
                ['label' => 'Completed Doses', 'value' => $done],
                ['label' => 'Pending/Upcoming', 'value' => $schedules->whereIn('status', ['Pending', 'Upcoming'])->count()],
                ['label' => 'Missed Doses', 'value' => $schedules->where('status', 'Missed')->count()],
                ['label' => 'Completion Rate', 'value' => $total > 0 ? round(($done / $total) * 100, 1).'%' : '0%'],
            ],
            'headers' => ['Schedule Date', 'Patient', 'Barangay', 'Dose Day', 'Status', 'Administered Date', 'Vaccine', 'Administered By'],
            'rows' => $schedules->map(fn (PepSchedule $schedule) => [
                optional($schedule->scheduled_date)->toDateString(),
                $schedule->incident?->patient?->full_name ?? 'Unknown',
                $schedule->incident?->barangay?->name ?? 'Unknown',
                'Day '.$schedule->dose_day,
                $schedule->status,
                optional($schedule->administered_date)->toDateString() ?? '-',
                $schedule->vaccine_type,
                $schedule->administrator?->name ?? '-',
            ])->values()->all(),
            'breakdowns' => [
                'Dose Status' => $this->collectionToPairs($statusCounts),
            ],
        ];
    }

    private function inventoryReportData(array $config): array
    {
        $items = Inventory::with('updatedBy')->orderBy('item_name')->get();
        $transactions = InventoryTransaction::whereBetween('created_at', [$config['date_from'], $config['date_to']])->count();
        $lowStock = $items->filter(fn (Inventory $item) => $item->current_stock > 0 && $item->current_stock < $item->reorder_level)->count();
        $critical = $items->where('current_stock', '<=', 0)->count();

        return [
            'title' => 'Inventory Report',
            'sections' => ['Current Stock Levels', 'Low Stock Alerts', 'Critical Items', 'Reorder Recommendations'],
            'summary' => [
                ['label' => 'Total Items', 'value' => $items->count()],
                ['label' => 'Low Stock Items', 'value' => $lowStock],
                ['label' => 'Critical Items', 'value' => $critical],
                ['label' => 'Transactions in Period', 'value' => $transactions],
            ],
            'headers' => ['Item', 'Type', 'Current Stock', 'Unit', 'Reorder Level', 'Status', 'Expiry Date', 'Last Updated By'],
            'rows' => $items->map(function (Inventory $item) {
                $status = $item->current_stock <= 0 ? 'Critical' : ($item->current_stock < $item->reorder_level ? 'Low' : 'OK');

                return [
                    $item->item_name,
                    $item->item_type,
                    $item->current_stock,
                    $item->unit,
                    $item->reorder_level,
                    $status,
                    optional($item->expiry_date)->toDateString() ?? '-',
                    $item->updatedBy?->name ?? '-',
                ];
            })->values()->all(),
            'breakdowns' => [
                'Stock Status' => [
                    ['label' => 'OK', 'value' => $items->count() - $lowStock - $critical],
                    ['label' => 'Low', 'value' => $lowStock],
                    ['label' => 'Critical', 'value' => $critical],
                ],
            ],
        ];
    }

    private function complianceReportData(array $config): array
    {
        $incidents = $this->filteredIncidentQuery($config)
            ->with(['patient', 'barangay', 'pepSchedules'])
            ->orderBy('incident_date')
            ->get();

        $totalSchedules = $incidents->flatMap(fn (Incident $incident) => $incident->pepSchedules)->count();
        $doneSchedules = $incidents->flatMap(fn (Incident $incident) => $incident->pepSchedules)->where('status', 'Done')->count();

        return [
            'title' => 'PEP Compliance Report',
            'sections' => ['Overall Compliance Rate', 'Compliance by Patient', 'Missed Appointments', 'Follow-up Priorities'],
            'summary' => [
                ['label' => 'Patients/Incidents Reviewed', 'value' => $incidents->count()],
                ['label' => 'Total PEP Doses', 'value' => $totalSchedules],
                ['label' => 'Completed Doses', 'value' => $doneSchedules],
                ['label' => 'Missed Doses', 'value' => $incidents->flatMap(fn (Incident $incident) => $incident->pepSchedules)->where('status', 'Missed')->count()],
                ['label' => 'Overall Compliance', 'value' => $totalSchedules > 0 ? round(($doneSchedules / $totalSchedules) * 100, 1).'%' : '0%'],
            ],
            'headers' => ['Patient', 'Barangay', 'Incident Date', 'WHO', 'Completed Doses', 'Total Doses', 'Compliance', 'Case Status'],
            'rows' => $incidents->map(function (Incident $incident) {
                $total = $incident->pepSchedules->count();
                $done = $incident->pepSchedules->where('status', 'Done')->count();

                return [
                    $incident->patient?->full_name ?? 'Unknown',
                    $incident->barangay?->name ?? 'Unknown',
                    optional($incident->incident_date)->toDateString(),
                    $this->displayCategory($incident->who_category),
                    $done,
                    $total,
                    $total > 0 ? round(($done / $total) * 100, 1).'%' : '0%',
                    $incident->status,
                ];
            })->values()->all(),
            'breakdowns' => [],
        ];
    }

    private function barangayReportData(array $config): array
    {
        $incidents = $this->filteredIncidentQuery($config)
            ->with(['barangay', 'pepSchedules'])
            ->get();

        $groups = $incidents->groupBy(fn (Incident $incident) => $incident->barangay?->name ?? 'Unknown')->sortKeys();

        return [
            'title' => 'Barangay Analysis Report',
            'sections' => ['Barangay Risk Summary', 'Incident Density', 'Animal Type Patterns', 'PEP Compliance by Barangay'],
            'summary' => [
                ['label' => 'Barangays With Cases', 'value' => $groups->count()],
                ['label' => 'Total Incidents', 'value' => $incidents->count()],
                ['label' => 'High Risk Barangays', 'value' => $groups->filter(fn ($items) => $items->count() >= 21)->count()],
                ['label' => 'Moderate Risk Barangays', 'value' => $groups->filter(fn ($items) => $items->count() >= 11 && $items->count() <= 20)->count()],
            ],
            'headers' => ['Barangay', 'Total Incidents', 'Risk Level', 'Top Animal Type', 'Category I', 'Category II', 'Category III', 'PEP Compliance'],
            'rows' => $groups->map(function ($items, string $barangay) {
                $total = $items->count();
                $pepSchedules = $items->flatMap(fn (Incident $incident) => $incident->pepSchedules);
                $pepTotal = $pepSchedules->count();
                $pepDone = $pepSchedules->where('status', 'Done')->count();
                $animalCounts = $items->groupBy('animal_type')->map->count()->sortDesc();

                return [
                    $barangay,
                    $total,
                    $this->riskLevelForIncidentCount($total),
                    $animalCounts->keys()->first() ?? 'None',
                    $items->where('who_category', 'I')->count(),
                    $items->where('who_category', 'II')->count(),
                    $items->where('who_category', 'III')->count(),
                    $pepTotal > 0 ? round(($pepDone / $pepTotal) * 100, 1).'%' : '0%',
                ];
            })->values()->all(),
            'breakdowns' => [],
        ];
    }

    private function filteredIncidentQuery(array $config)
    {
        $query = Incident::query()
            ->whereBetween('incident_date', [
                $config['date_from']->toDateString(),
                $config['date_to']->toDateString(),
            ]);

        if (($config['barangay'] ?? 'All') !== 'All') {
            $query->whereHas('barangay', fn ($barangayQuery) => $barangayQuery->where('name', $config['barangay']));
        }

        return $query;
    }

    private function filteredPepScheduleQuery(array $config)
    {
        $query = PepSchedule::query()
            ->whereBetween('scheduled_date', [
                $config['date_from']->toDateString(),
                $config['date_to']->toDateString(),
            ]);

        if (($config['barangay'] ?? 'All') !== 'All') {
            $query->whereHas('incident.barangay', fn ($barangayQuery) => $barangayQuery->where('name', $config['barangay']));
        }

        return $query;
    }

    private function reportSummaryPayload(array $report, array $config): array
    {
        return [
            'title' => $report['title'],
            'period' => $config['date_from']->toDateString().' to '.$config['date_to']->toDateString(),
            'barangay' => $config['barangay'],
            'format' => $config['format'],
            'sections' => $report['sections'],
            'summary' => $report['summary'],
            'headers' => $report['headers'],
            'rows' => array_slice($report['rows'], 0, 10),
            'row_count' => count($report['rows']),
            'breakdowns' => $report['breakdowns'],
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    private function reportExcelContent(array $report, array $config): array
    {
        if (! class_exists(\ZipArchive::class)) {
            return [
                'content' => $this->reportCsvContent($report, $config),
                'extension' => 'csv',
                'mime' => 'text/csv; charset=UTF-8',
            ];
        }

        $tempDir = storage_path('app/reports');

        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $tempPath = tempnam($tempDir, 'bitemap_report_');
        $zip = new \ZipArchive;

        if ($tempPath === false || $zip->open($tempPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return [
                'content' => $this->reportCsvContent($report, $config),
                'extension' => 'csv',
                'mime' => 'text/csv; charset=UTF-8',
            ];
        }

        $zip->addFromString('[Content_Types].xml', $this->xlsxContentTypes());
        $zip->addFromString('_rels/.rels', $this->xlsxRootRels());
        $zip->addFromString('docProps/app.xml', $this->xlsxAppXml());
        $zip->addFromString('docProps/core.xml', $this->xlsxCoreXml($report['title']));
        $zip->addFromString('xl/workbook.xml', $this->xlsxWorkbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->xlsxWorkbookRels());
        $zip->addFromString('xl/styles.xml', $this->xlsxStylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->xlsxWorksheetXml($report, $config));
        $zip->close();

        $content = file_get_contents($tempPath) ?: $this->reportCsvContent($report, $config);
        @unlink($tempPath);

        return [
            'content' => $content,
            'extension' => 'xlsx',
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
    }

    private function reportCsvContent(array $report, array $config): string
    {
        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, ['BITEMAP '.$report['title']]);
        fputcsv($handle, ['Period', $config['date_from']->toDateString().' to '.$config['date_to']->toDateString()]);
        fputcsv($handle, ['Barangay', $config['barangay']]);
        fputcsv($handle, ['Generated', now()->toDateTimeString()]);
        fputcsv($handle, []);
        fputcsv($handle, ['Summary']);

        foreach ($report['summary'] as $item) {
            fputcsv($handle, [$item['label'], $item['value']]);
        }

        fputcsv($handle, []);
        fputcsv($handle, ['Report Details']);
        fputcsv($handle, $report['headers']);

        foreach ($report['rows'] as $row) {
            fputcsv($handle, array_map(fn ($value) => (string) $value, $row));
        }

        foreach ($report['breakdowns'] as $title => $pairs) {
            fputcsv($handle, []);
            fputcsv($handle, [$title]);
            foreach ($pairs as $pair) {
                fputcsv($handle, [$pair['label'], $pair['value']]);
            }
        }

        rewind($handle);
        $content = stream_get_contents($handle) ?: '';
        fclose($handle);

        return "\xEF\xBB\xBF".$content;
    }

    private function xlsxWorksheetXml(array $report, array $config): string
    {
        $rows = [];
        $merges = [];
        $maxColumns = max(count($report['headers']), 6);
        $lastColumn = $this->xlsxColumnName($maxColumns);
        $rowNumber = 1;

        $rows[] = $this->xlsxRow($rowNumber, [
            $this->xlsxCell($rowNumber, 1, 'BITEMAP '.$report['title'], 1),
        ], 28);
        $merges[] = 'A1:'.$lastColumn.'1';
        $rowNumber++;

        $metadata = [
            ['Period', $config['date_from']->toDateString().' to '.$config['date_to']->toDateString()],
            ['Barangay', $config['barangay']],
            ['Generated', now()->toDateTimeString()],
        ];

        foreach ($metadata as $item) {
            $rows[] = $this->xlsxRow($rowNumber, [
                $this->xlsxCell($rowNumber, 1, $item[0], 2),
                $this->xlsxCell($rowNumber, 2, $item[1], 0),
            ]);
            $rowNumber++;
        }

        $rowNumber++;
        $rows[] = $this->xlsxRow($rowNumber, [$this->xlsxCell($rowNumber, 1, 'Executive Summary', 3)], 22);
        $merges[] = 'A'.$rowNumber.':'.$lastColumn.$rowNumber;
        $rowNumber++;

        foreach ($report['summary'] as $summary) {
            $rows[] = $this->xlsxRow($rowNumber, [
                $this->xlsxCell($rowNumber, 1, $summary['label'], 6),
                $this->xlsxCell($rowNumber, 2, $summary['value'], 7),
            ]);
            $rowNumber++;
        }

        $rowNumber++;
        $rows[] = $this->xlsxRow($rowNumber, [$this->xlsxCell($rowNumber, 1, 'Report Details', 3)], 22);
        $merges[] = 'A'.$rowNumber.':'.$lastColumn.$rowNumber;
        $rowNumber++;
        $tableHeaderRow = $rowNumber;

        $headerCells = [];
        foreach ($report['headers'] as $index => $header) {
            $headerCells[] = $this->xlsxCell($rowNumber, $index + 1, $header, 4);
        }
        $rows[] = $this->xlsxRow($rowNumber, $headerCells, 22);
        $rowNumber++;

        if ($report['rows'] === []) {
            $rows[] = $this->xlsxRow($rowNumber, [$this->xlsxCell($rowNumber, 1, 'No rows found for this report filter.', 5)]);
            $merges[] = 'A'.$rowNumber.':'.$lastColumn.$rowNumber;
            $rowNumber++;
        } else {
            foreach ($report['rows'] as $rowIndex => $row) {
                $cells = [];
                foreach ($row as $cellIndex => $value) {
                    $cells[] = $this->xlsxCell($rowNumber, $cellIndex + 1, $value, $rowIndex % 2 === 0 ? 5 : 8);
                }
                $rows[] = $this->xlsxRow($rowNumber, $cells);
                $rowNumber++;
            }
        }

        foreach ($report['breakdowns'] as $title => $pairs) {
            $rowNumber++;
            $rows[] = $this->xlsxRow($rowNumber, [$this->xlsxCell($rowNumber, 1, $title, 3)], 22);
            $merges[] = 'A'.$rowNumber.':B'.$rowNumber;
            $rowNumber++;

            foreach ($pairs as $pair) {
                $rows[] = $this->xlsxRow($rowNumber, [
                    $this->xlsxCell($rowNumber, 1, $pair['label'], 6),
                    $this->xlsxCell($rowNumber, 2, $pair['value'], 7),
                ]);
                $rowNumber++;
            }
        }

        $columnWidths = $this->xlsxColumnWidths($report['headers'], $maxColumns);
        $cols = '<cols>';
        foreach ($columnWidths as $index => $width) {
            $column = $index + 1;
            $cols .= '<col min="'.$column.'" max="'.$column.'" width="'.$width.'" customWidth="1"/>';
        }
        $cols .= '</cols>';

        $mergeXml = '';
        if ($merges !== []) {
            $mergeXml = '<mergeCells count="'.count($merges).'">'.implode('', array_map(fn ($range) => '<mergeCell ref="'.$range.'"/>', $merges)).'</mergeCells>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="'.max(1, $tableHeaderRow).'" topLeftCell="A'.($tableHeaderRow + 1).'" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="18"/>'
            .$cols
            .'<sheetData>'.implode('', $rows).'</sheetData>'
            .$mergeXml
            .'<autoFilter ref="A'.$tableHeaderRow.':'.$this->xlsxColumnName(max(1, count($report['headers']))).max($tableHeaderRow, $tableHeaderRow + count($report['rows'])).'"/>'
            .'<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            .'</worksheet>';
    }

    private function xlsxRow(int $rowNumber, array $cells, ?int $height = null): string
    {
        $heightAttribute = $height ? ' ht="'.$height.'" customHeight="1"' : '';

        return '<row r="'.$rowNumber.'"'.$heightAttribute.'>'.implode('', $cells).'</row>';
    }

    private function xlsxCell(int $row, int $column, mixed $value, int $style = 0): string
    {
        $reference = $this->xlsxColumnName($column).$row;
        $styleAttribute = $style > 0 ? ' s="'.$style.'"' : '';

        if (is_int($value) || is_float($value)) {
            return '<c r="'.$reference.'"'.$styleAttribute.'><v>'.$value.'</v></c>';
        }

        $text = htmlspecialchars((string) $value, ENT_QUOTES | ENT_XML1, 'UTF-8');

        return '<c r="'.$reference.'" t="inlineStr"'.$styleAttribute.'><is><t>'.$text.'</t></is></c>';
    }

    private function xlsxColumnName(int $column): string
    {
        $name = '';
        while ($column > 0) {
            $column--;
            $name = chr(65 + ($column % 26)).$name;
            $column = intdiv($column, 26);
        }

        return $name;
    }

    private function xlsxColumnWidths(array $headers, int $maxColumns): array
    {
        $signature = implode('|', $headers);
        $widths = match ($signature) {
            'Item|Type|Current Stock|Unit|Reorder Level|Status|Expiry Date|Last Updated By' => [28, 18, 16, 12, 16, 14, 16, 24],
            'Date|Patient|Age/Sex|Barangay|Animal|Bite Site|WHO|Status' => [14, 26, 12, 18, 14, 22, 16, 18],
            'Schedule Date|Patient|Barangay|Dose Day|Status|Administered Date|Vaccine|Administered By' => [16, 24, 18, 12, 14, 18, 22, 24],
            'Patient|Barangay|Incident Date|WHO|Completed Doses|Total Doses|Compliance|Case Status' => [24, 18, 16, 14, 18, 14, 14, 20],
            'Barangay|Total Incidents|Risk Level|Top Animal Type|Category I|Category II|Category III|PEP Compliance' => [20, 16, 18, 22, 14, 14, 14, 18],
            default => [],
        };

        if ($widths === []) {
            $widths = array_fill(0, max(1, count($headers)), 18);
        }

        while (count($widths) < $maxColumns) {
            $widths[] = 14;
        }

        return array_slice($widths, 0, $maxColumns);
    }

    private function xlsxContentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            .'<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            .'</Types>';
    }

    private function xlsxRootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            .'</Relationships>';
    }

    private function xlsxWorkbookXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="bitemap-report" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }

    private function xlsxWorkbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    private function xlsxAppXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            .'<Application>BITEMAP</Application>'
            .'</Properties>';
    }

    private function xlsxCoreXml(string $title): string
    {
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $created = now()->toAtomString();

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:title>'.$safeTitle.'</dc:title>'
            .'<dc:creator>BITEMAP</dc:creator>'
            .'<cp:lastModifiedBy>BITEMAP</cp:lastModifiedBy>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">'.$created.'</dcterms:created>'
            .'<dcterms:modified xsi:type="dcterms:W3CDTF">'.$created.'</dcterms:modified>'
            .'</cp:coreProperties>';
    }

    private function xlsxStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="4">'
            .'<font><sz val="11"/><color rgb="FF111827"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="16"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FF14532D"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="6">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF16A34A"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFEAF7EF"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF7FBF8"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFD9EAD3"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="2">'
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border><left style="thin"><color rgb="FFD1D5DB"/></left><right style="thin"><color rgb="FFD1D5DB"/></right><top style="thin"><color rgb="FFD1D5DB"/></top><bottom style="thin"><color rgb="FFD1D5DB"/></bottom><diagonal/></border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="9">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="3" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"><alignment vertical="top" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1"><alignment vertical="top" wrapText="1"/></xf>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    private function reportPdfContent(array $report, array $config): string
    {
        return $this->structuredReportPdf($report, $config);
    }

    private function structuredReportPdf(array $report, array $config): string
    {
        $pageWidth = 842;
        $pageHeight = 595;
        $margin = 36;
        $contentWidth = $pageWidth - ($margin * 2);
        $bottomY = 48;
        $headers = $report['headers'];
        $widths = $this->reportColumnWidths($headers, $contentWidth);
        $rowHeights = array_map(fn ($row) => $this->reportRowHeight($row, $widths), $report['rows']);
        $summaryHeight = max(58, (int) ceil(max(1, count($report['summary'])) / 4) * 58);
        $pages = [];
        $currentRows = [];
        $currentHeights = [];
        $currentHeight = 0;
        $pageIndex = 0;

        foreach ($report['rows'] as $index => $row) {
            $isFirstPage = $pageIndex === 0;
            $tableStartY = $isFirstPage ? (466 - $summaryHeight) : 462;
            $availableHeight = $tableStartY - $bottomY - 32;
            $rowHeight = $rowHeights[$index];

            if ($currentRows !== [] && ($currentHeight + $rowHeight) > $availableHeight) {
                $pages[] = ['rows' => $currentRows, 'heights' => $currentHeights, 'first' => $pageIndex === 0];
                $currentRows = [];
                $currentHeights = [];
                $currentHeight = 0;
                $pageIndex++;
            }

            $currentRows[] = $row;
            $currentHeights[] = $rowHeight;
            $currentHeight += $rowHeight;
        }

        if ($currentRows !== [] || $pages === []) {
            $pages[] = ['rows' => $currentRows, 'heights' => $currentHeights, 'first' => $pageIndex === 0];
        }

        $totalPages = count($pages);
        $streams = [];

        foreach ($pages as $index => $page) {
            $streams[] = $this->reportPdfPageStream($report, $config, $page, $headers, $widths, $index + 1, $totalPages, $pageWidth, $pageHeight, $margin, $contentWidth);
        }

        return $this->pdfFromStreams($streams, $pageWidth, $pageHeight);
    }

    private function reportPdfPageStream(array $report, array $config, array $page, array $headers, array $widths, int $pageNumber, int $totalPages, int $pageWidth, int $pageHeight, int $margin, int $contentWidth): string
    {
        $ops = [];
        $this->pdfRect($ops, 0, $pageHeight - 78, $pageWidth, 78, [0.07, 0.50, 0.22]);
        $this->pdfRect($ops, $margin, $pageHeight - 58, 34, 34, [1, 1, 1]);
        $this->pdfText($ops, '!', $margin + 13, $pageHeight - 38, 18, true, [0.07, 0.50, 0.22]);
        $this->pdfText($ops, 'BITEMAP', $margin + 48, $pageHeight - 30, 18, true, [1, 1, 1]);
        $this->pdfText($ops, $report['title'], $margin + 48, $pageHeight - 50, 11, false, [0.90, 1, 0.93]);

        $metaX = $pageWidth - 312;
        $this->pdfText($ops, 'Period: '.$config['date_from']->toDateString().' to '.$config['date_to']->toDateString(), $metaX, $pageHeight - 30, 9, false, [1, 1, 1]);
        $this->pdfText($ops, 'Barangay: '.$config['barangay'], $metaX, $pageHeight - 46, 9, false, [1, 1, 1]);
        $this->pdfText($ops, 'Generated: '.now()->toDateTimeString(), $metaX, $pageHeight - 62, 9, false, [1, 1, 1]);

        $y = $pageHeight - 104;
        if ($page['first']) {
            $this->pdfText($ops, 'Executive Summary', $margin, $y, 12, true, [0.08, 0.12, 0.18]);
            $y -= 12;
            $cardGap = 10;
            $cardWidth = ($contentWidth - ($cardGap * 3)) / 4;
            $cardHeight = 46;

            foreach ($report['summary'] as $index => $item) {
                $col = $index % 4;
                $row = intdiv($index, 4);
                $x = $margin + ($col * ($cardWidth + $cardGap));
                $cardY = $y - ($row * ($cardHeight + 10)) - $cardHeight;
                $this->pdfRect($ops, $x, $cardY, $cardWidth, $cardHeight, [0.94, 0.98, 0.95]);
                $this->pdfStrokeRect($ops, $x, $cardY, $cardWidth, $cardHeight, [0.78, 0.88, 0.80]);
                $this->pdfText($ops, (string) $item['label'], $x + 9, $cardY + 28, 7.5, false, [0.34, 0.41, 0.49]);
                $this->pdfText($ops, (string) $item['value'], $x + 9, $cardY + 12, 13, true, [0.03, 0.23, 0.11]);
            }

            $summaryRows = (int) ceil(max(1, count($report['summary'])) / 4);
            $y -= ($summaryRows * 56) + 22;
        }

        $this->pdfText($ops, 'Report Details', $margin, $y, 12, true, [0.08, 0.12, 0.18]);
        $y -= 22;
        $tableTop = $y;
        $headerHeight = 24;
        $this->pdfRect($ops, $margin, $tableTop - $headerHeight, $contentWidth, $headerHeight, [0.07, 0.50, 0.22]);

        $x = $margin;
        foreach ($headers as $index => $header) {
            $this->pdfText($ops, (string) $header, $x + 5, $tableTop - 15, 7.2, true, [1, 1, 1]);
            if ($index > 0) {
                $this->pdfLine($ops, $x, $tableTop, $x, $tableTop - $headerHeight, [0.58, 0.80, 0.64], 0.5);
            }
            $x += $widths[$index];
        }

        $y = $tableTop - $headerHeight;

        if ($page['rows'] === []) {
            $this->pdfRect($ops, $margin, $y - 34, $contentWidth, 34, [0.98, 0.99, 0.98]);
            $this->pdfStrokeRect($ops, $margin, $y - 34, $contentWidth, 34, [0.86, 0.90, 0.86]);
            $this->pdfText($ops, 'No rows found for this report filter.', $margin + 10, $y - 21, 9, false, [0.36, 0.42, 0.48]);
            $y -= 34;
        } else {
            foreach ($page['rows'] as $rowIndex => $row) {
                $rowHeight = $page['heights'][$rowIndex];
                $fill = $rowIndex % 2 === 0 ? [1, 1, 1] : [0.97, 0.99, 0.98];
                $this->pdfRect($ops, $margin, $y - $rowHeight, $contentWidth, $rowHeight, $fill);
                $this->pdfStrokeRect($ops, $margin, $y - $rowHeight, $contentWidth, $rowHeight, [0.86, 0.90, 0.86]);

                $x = $margin;
                foreach ($row as $cellIndex => $cell) {
                    if ($cellIndex > 0) {
                        $this->pdfLine($ops, $x, $y, $x, $y - $rowHeight, [0.90, 0.93, 0.90], 0.4);
                    }
                    $lines = $this->pdfWrapCell((string) $cell, $widths[$cellIndex], 7.3, 3);
                    foreach ($lines as $lineIndex => $line) {
                        $this->pdfText($ops, $line, $x + 5, $y - 13 - ($lineIndex * 10), 7.3, false, [0.10, 0.13, 0.18]);
                    }
                    $x += $widths[$cellIndex];
                }

                $y -= $rowHeight;
            }
        }

        $this->pdfLine($ops, $margin, 35, $pageWidth - $margin, 35, [0.82, 0.86, 0.82], 0.5);
        $this->pdfText($ops, 'BITEMAP - GIS-Based Anti-Rabies Vaccination Monitoring', $margin, 20, 7.5, false, [0.38, 0.45, 0.52]);
        $this->pdfText($ops, 'Page '.$pageNumber.' of '.$totalPages, $pageWidth - 92, 20, 7.5, false, [0.38, 0.45, 0.52]);

        return implode("\n", $ops);
    }

    private function reportColumnWidths(array $headers, int $contentWidth): array
    {
        $signature = implode('|', $headers);
        $widths = match ($signature) {
            'Item|Type|Current Stock|Unit|Reorder Level|Status|Expiry Date|Last Updated By' => [170, 95, 80, 55, 85, 70, 95, 120],
            'Date|Patient|Age/Sex|Barangay|Animal|Bite Site|WHO|Status' => [75, 150, 65, 115, 75, 120, 75, 95],
            'Schedule Date|Patient|Barangay|Dose Day|Status|Administered Date|Vaccine|Administered By' => [85, 130, 95, 65, 75, 90, 120, 110],
            'Patient|Barangay|Incident Date|WHO|Completed Doses|Total Doses|Compliance|Case Status' => [145, 110, 90, 70, 90, 75, 85, 105],
            'Barangay|Total Incidents|Risk Level|Top Animal Type|Category I|Category II|Category III|PEP Compliance' => [125, 85, 100, 120, 70, 70, 70, 130],
            default => [],
        };

        if ($widths === []) {
            return array_fill(0, count($headers), $contentWidth / max(1, count($headers)));
        }

        $scale = $contentWidth / array_sum($widths);

        return array_map(fn ($width) => $width * $scale, $widths);
    }

    private function reportRowHeight(array $row, array $widths): int
    {
        $maxLines = 1;
        foreach ($row as $index => $cell) {
            $maxLines = max($maxLines, count($this->pdfWrapCell((string) $cell, $widths[$index] ?? 80, 7.3, 3)));
        }

        return max(24, 12 + ($maxLines * 10));
    }

    private function pdfWrapCell(string $value, float $width, float $fontSize, int $maxLines): array
    {
        $value = $this->pdfSafeText($value);
        $maxChars = max(8, (int) floor(($width - 10) / ($fontSize * 0.52)));
        $wrapped = explode("\n", wordwrap($value === '' ? '-' : $value, $maxChars, "\n", true));
        $lines = array_slice($wrapped, 0, $maxLines);

        if (count($wrapped) > $maxLines) {
            $last = $lines[$maxLines - 1] ?? '';
            $lines[$maxLines - 1] = rtrim(substr($last, 0, max(0, $maxChars - 3))).'...';
        }

        return $lines ?: ['-'];
    }

    private function pdfFromStreams(array $streams, int $pageWidth, int $pageHeight): string
    {
        $objects = [];
        $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $pageObjectNumbers = [];
        $contentObjectNumbers = [];
        $nextObject = 5;

        foreach ($streams as $_) {
            $pageObjectNumbers[] = $nextObject++;
            $contentObjectNumbers[] = $nextObject++;
        }

        $kids = implode(' ', array_map(fn ($number) => $number.' 0 R', $pageObjectNumbers));
        $objects[] = '<< /Type /Pages /Kids ['.$kids.'] /Count '.count($streams).' >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';

        foreach ($streams as $index => $stream) {
            $contentObject = $contentObjectNumbers[$index];
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$pageWidth.' '.$pageHeight.'] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.$contentObject.' 0 R >>';
            $objects[] = '<< /Length '.strlen($stream).' >>'."\nstream\n".$stream."\nendstream";
        }

        $pdf = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= str_pad((string) $offsets[$i], 10, '0', STR_PAD_LEFT)." 00000 n \n";
        }

        return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xrefOffset."\n%%EOF";
    }

    private function pdfText(array &$ops, string $text, float $x, float $y, float $size, bool $bold = false, array $color = [0, 0, 0]): void
    {
        $font = $bold ? 'F2' : 'F1';
        $ops[] = 'BT /'.$font.' '.$size.' Tf '.$color[0].' '.$color[1].' '.$color[2].' rg '.$x.' '.$y.' Td ('.$this->pdfEscape($this->pdfSafeText($text)).') Tj ET';
    }

    private function pdfRect(array &$ops, float $x, float $y, float $width, float $height, array $color): void
    {
        $ops[] = 'q '.$color[0].' '.$color[1].' '.$color[2].' rg '.$x.' '.$y.' '.$width.' '.$height.' re f Q';
    }

    private function pdfStrokeRect(array &$ops, float $x, float $y, float $width, float $height, array $color, float $lineWidth = 0.5): void
    {
        $ops[] = 'q '.$color[0].' '.$color[1].' '.$color[2].' RG '.$lineWidth.' w '.$x.' '.$y.' '.$width.' '.$height.' re S Q';
    }

    private function pdfLine(array &$ops, float $x1, float $y1, float $x2, float $y2, array $color, float $lineWidth = 0.5): void
    {
        $ops[] = 'q '.$color[0].' '.$color[1].' '.$color[2].' RG '.$lineWidth.' w '.$x1.' '.$y1.' m '.$x2.' '.$y2.' l S Q';
    }

    private function pdfSafeText(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value)) ?? '';
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($converted !== false) {
            $value = $converted;
        }

        return preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';
    }

    private function pdfEscape(string $value): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);
    }

    private function reportFileBaseName(string $title, array $config): string
    {
        $slug = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $title));
        $slug = trim($slug, '-') ?: 'report';

        return 'bitemap-'.$slug.'-'.$config['date_from']->toDateString().'-'.$config['date_to']->toDateString();
    }

    private function collectionToPairs($collection): array
    {
        return $collection->map(fn ($value, $label) => [
            'label' => (string) $label,
            'value' => $value,
        ])->values()->all();
    }

    public function publicStatistics(): JsonResponse
    {
        try {
            $year = (int) now()->year;
            $currentMonth = (int) now()->month;
            $incidents = Incident::with(['barangay', 'patient'])
                ->whereYear('incident_date', $year)
                ->get();

            $incidentIds = $incidents->pluck('id');
            $pepSchedules = PepSchedule::whereIn('incident_id', $incidentIds)->get();
            $totalDoses = $pepSchedules->count();
            $completedDoses = $pepSchedules->where('status', 'Done')->count();
            $vaccinationRate = $totalDoses > 0 ? round(($completedDoses / $totalDoses) * 100, 1) : 0;
            $animalCounts = $incidents
                ->groupBy(fn (Incident $incident) => $incident->animal_type ?: 'Unknown')
                ->map(fn ($group) => $group->count())
                ->sortDesc();
            $barangayCounts = $incidents
                ->filter(fn (Incident $incident) => $incident->barangay_id !== null)
                ->groupBy(fn (Incident $incident) => $incident->barangay?->name ?? 'Unknown')
                ->map(fn ($group) => $group->count())
                ->sortDesc();

            $monthlyCases = collect(range(1, $currentMonth))
                ->map(fn (int $month) => [
                    'month' => Carbon::create($year, $month, 1)->format('M'),
                    'cases' => $incidents
                        ->filter(fn (Incident $incident) => optional($incident->incident_date)->month === $month)
                        ->count(),
                ])
                ->values();

            $ageGroups = [
                ['group' => '0-17', 'min' => 0, 'max' => 17],
                ['group' => '18-35', 'min' => 18, 'max' => 35],
                ['group' => '36-50', 'min' => 36, 'max' => 50],
                ['group' => '51+', 'min' => 51, 'max' => null],
            ];

            $ageGroupDistribution = collect($ageGroups)
                ->map(fn (array $range) => [
                    'group' => $range['group'],
                    'cases' => $incidents
                        ->filter(function (Incident $incident) use ($range): bool {
                            $age = $incident->patient?->age;

                            if ($age === null) {
                                return false;
                            }

                            return $age >= $range['min'] && ($range['max'] === null || $age <= $range['max']);
                        })
                        ->count(),
                ])
                ->values();

            return response()->json([
                'success' => true,
                'year' => $year,
                'totalCases' => $incidents->count(),
                'activeCases' => $incidents->where('status', 'Active')->count(),
                'completedVaccinations' => $incidents->where('status', 'Completed')->count(),
                'completedDoses' => $completedDoses,
                'pendingDoses' => $pepSchedules->whereIn('status', ['Pending', 'Upcoming'])->count(),
                'vaccinationRate' => $vaccinationRate,
                'highRiskBarangays' => $barangayCounts->filter(fn (int $count) => $count >= 21)->count(),
                'averageCasesPerMonth' => $currentMonth > 0 ? round($incidents->count() / $currentMonth, 1) : 0,
                'topBarangay' => $barangayCounts->keys()->first() ?? 'N/A',
                'topAnimalType' => $animalCounts->keys()->first() ?? 'N/A',
                'monthlyCases' => $monthlyCases,
                'animalTypeDistribution' => $animalCounts
                    ->map(fn (int $count, string $animal) => ['name' => $animal, 'value' => $count])
                    ->values(),
                'ageGroupDistribution' => $ageGroupDistribution,
            ]);
        } catch (\Throwable $exception) {
            return $this->publicApiFailure(
                $exception,
                'Public statistics are temporarily unavailable. Please try again later.',
                'PUBLIC_STATISTICS_UNAVAILABLE'
            );
        }
    }

    public function gisHeatmap(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), $this->heatmapFilterRules(), [
            'date_from.date_format' => 'Date From must use the YYYY-MM-DD format.',
            'date_to.date_format' => 'Date To must use the YYYY-MM-DD format.',
            'date_to.after_or_equal' => 'Date To must be on or after Date From.',
            'animal_type.in' => 'Animal type must be Dog, Cat, Other, or All.',
            'who_category.in' => 'WHO category must be Category I, II, III, or All.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid GIS filter parameters.',
                'error' => $validator->errors()->first(),
                'errors' => $validator->errors(),
                'code' => 'GIS_FILTER_VALIDATION_FAILED',
            ], 422);
        }

        $filters = $validator->validated();

        try {
            return response()->json($this->heatmapPayload($filters, true));
        } catch (\Throwable $exception) {
            Log::error('GIS heatmap request failed', [
                'exception' => $exception,
                'user_id' => $request->user()?->id,
                'filters' => $filters,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to load live GIS incident data.',
                'error' => 'Unable to load live GIS incident data.',
                'code' => 'GIS_HEATMAP_UNAVAILABLE',
            ], 500);
        }
    }

    public function publicHeatmap(Request $request): JsonResponse
    {
        // Support both query conventions:
        // 1) Public portal: year, month_start, month_end, animal_type, risk_level
        // 2) Standard GIS filters: date_from, date_to, animal_type, who_category
        $query = $request->query();

        if (isset($query['year']) || isset($query['month_start']) || isset($query['month_end'])) {
            $year = (int) ($query['year'] ?? now()->year);
            $monthStart = (int) ($query['month_start'] ?? 1);
            $monthEnd = (int) ($query['month_end'] ?? 12);

            $dateFrom = Carbon::create($year, $monthStart, 1)->startOfMonth()->format('Y-m-d');
            $dateTo = Carbon::create($year, $monthEnd, 1)->endOfMonth()->format('Y-m-d');

            $query['date_from'] = $dateFrom;
            $query['date_to'] = $dateTo;
        }

        $validator = Validator::make($query, $this->heatmapFilterRules());

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid heatmap filter parameters.',
                'error' => $validator->errors()->first(),
                'errors' => $validator->errors(),
                'code' => 'PUBLIC_MAP_FILTER_VALIDATION_FAILED',
            ], 422);
        }

        try {
            $validated = $validator->validated();
            $payload = $this->heatmapPayload($validated, false);

            // Compute public summary and privacy-safe aggregate data
            $rawBarangays = collect($payload['data'] ?? []);
            $cityTotal = (int) $rawBarangays->sum('total_incident_count');
            $recordedBarangays = $rawBarangays->where('total_incident_count', '>', 0)->count();
            $cityAverage = $recordedBarangays > 0 ? round($cityTotal / $recordedBarangays, 1) : 0;
            $highestBarangay = $rawBarangays->sortByDesc('total_incident_count')->first();

            // Total PEP schedules across filtered incidents
            $incidentIds = $rawBarangays->flatMap(fn ($b) => $b['incident_ids'] ?? [])->filter()->values();
            $pepSchedules = $incidentIds->isNotEmpty()
                ? PepSchedule::whereIn('incident_id', $incidentIds)->get()
                : collect();
            $pepTotal = $pepSchedules->count();
            $pepDone = $pepSchedules->whereIn('status', ['Done', 'Completed'])->count();
            $pepRate = $pepTotal > 0 ? round(($pepDone / $pepTotal) * 100, 1) : null;

            $publicBarangays = Barangay::orderBy('name')->get()->map(function (Barangay $barangay) use ($rawBarangays, $cityAverage) {
                $item = $rawBarangays->firstWhere('barangay_name', $barangay->name);
                $count = (int) ($item['total_incident_count'] ?? 0);
                $suppressed = $count > 0 && $count < 5;
                $riskLevel = $count === 0 ? 'NO DATA' : ($suppressed ? 'SUPPRESSED' : ($count <= 10 ? 'LOW' : ($count <= 20 ? 'MODERATE' : 'HIGH')));
                $countLabel = $suppressed
                    ? 'Fewer than 5 incidents'
                    : ($count === 0 ? 'No recorded data' : "{$count} incidents");
                $topAnimal = ! $suppressed && $count > 0 ? ($item['top_animal_type'] ?? null) : null;
                $ratePer1000 = ($suppressed || ! $barangay->population)
                    ? null
                    : round(($count / $barangay->population) * 1000, 2);
                $comparison = ($suppressed || $count === 0)
                    ? null
                    : round($count - $cityAverage, 1);

                $coords = DigosBarangayCoordinates::POINTS[$barangay->name] ?? null;
                $lat = $coords ? $coords['lat'] : (float) $barangay->latitude;
                $lng = $coords ? $coords['lng'] : (float) $barangay->longitude;

                return [
                    'barangay_name' => $barangay->name,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'incident_count' => $suppressed ? null : $count,
                    'count_label' => $countLabel,
                    'suppressed' => $suppressed,
                    'risk_level' => $riskLevel,
                    'incident_rate_per_1000' => $ratePer1000,
                    'most_common_animal' => $topAnimal,
                    'comparison_to_city_average' => $comparison,
                    // Keep compatibility with tests and callers expecting total_incident_count
                    'total_incident_count' => $count,
                ];
            });

            // If a specific risk level filter was requested (LOW, MODERATE, HIGH)
            $requestedRisk = strtoupper((string) ($request->query('risk_level') ?? 'All'));
            if ($requestedRisk !== 'ALL') {
                $publicBarangays = $publicBarangays->filter(fn ($b) => $b['risk_level'] === $requestedRisk)->values();
            }

            $fromMonth = isset($query['month_start']) ? (int) $query['month_start'] : 1;
            $toMonth = isset($query['month_end']) ? (int) $query['month_end'] : (int) now()->month;
            $reportingYear = isset($query['year']) ? (int) $query['year'] : (int) now()->year;
            $monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            $reportingLabel = ($fromMonth >= 1 && $toMonth <= 12 && $fromMonth <= $toMonth)
                ? "{$monthNames[$fromMonth - 1]}–{$monthNames[$toMonth - 1]} {$reportingYear}"
                : "{$reportingYear}";

            $payload['summary'] = [
                'total_incidents' => $cityTotal >= 5 ? $cityTotal : null,
                'total_incidents_label' => ($cityTotal > 0 && $cityTotal < 5) ? 'Fewer than 5 incidents' : ($cityTotal === 0 ? 'No recorded data' : "{$cityTotal} incidents"),
                'barangays_with_recorded_incidents' => $recordedBarangays,
                'highest_reported_barangay' => ($highestBarangay && $highestBarangay['total_incident_count'] >= 5)
                    ? $highestBarangay['barangay_name']
                    : ($highestBarangay ? $highestBarangay['barangay_name'] : null),
                'pep_completion_rate' => $pepRate,
                'city_average_incidents' => $recordedBarangays > 0 ? $cityAverage : null,
            ];

            $payload['reporting_period'] = [
                'year' => $reportingYear,
                'month_start' => $fromMonth,
                'month_end' => $toMonth,
                'label' => $reportingLabel,
            ];

            $payload['classification_basis'] = 'Case count: Low 5–10, Moderate 11–20, High 21+. Counts below 5 are suppressed.';
            $payload['data'] = $publicBarangays->values()->all();

            return response()->json($payload);
        } catch (\Throwable $exception) {
            return $this->publicApiFailure($exception, 'Unable to load map data.', 'PUBLIC_MAP_UNAVAILABLE');
        }
    }

    private function heatmapFilterRules(): array
    {
        return [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'animal_type' => ['nullable', Rule::in(['All', 'Dog', 'Cat', 'Other'])],
            'who_category' => ['nullable', Rule::in(['All', 'I', 'II', 'III', 'Category I', 'Category II', 'Category III'])],
        ];
    }

    private function heatmapPayload(array $filters, bool $includeIncidentPoints): array
    {
        $query = Incident::with(['barangay', 'pepSchedules'])
            ->where(function ($scopeQuery): void {
                $scopeQuery->where('location_scope', 'within_digos')
                    ->orWhereNull('location_scope');
            });

        if (! blank($filters['date_from'] ?? null)) {
            $query->whereDate('incident_date', '>=', $filters['date_from']);
        }

        if (! blank($filters['date_to'] ?? null)) {
            $query->whereDate('incident_date', '<=', $filters['date_to']);
        }

        if (! blank($filters['animal_type'] ?? null) && strtolower($filters['animal_type']) !== 'all') {
            $query->where('animal_type', $this->normalizeAnimalType($filters['animal_type']));
        }

        if (! blank($filters['who_category'] ?? null) && strtolower($filters['who_category']) !== 'all') {
            $query->where('who_category', $this->normalizeWhoCategory($filters['who_category']));
        }

        $incidents = $query->get()
            ->map(fn (Incident $incident) => [
                'incident' => $incident,
                'aggregate_location' => $this->barangayMapLocation($incident->barangay),
                'exact_location' => $this->exactIncidentMapLocation($incident),
            ])
            ->filter(fn (array $item) => $item['incident']->barangay !== null
                && filled($item['incident']->barangay->name)
                && $item['aggregate_location'] !== null)
            ->values();

        $data = $incidents
            ->groupBy(fn (array $item) => $item['incident']->barangay->name)
            ->map(function ($group, string $barangayName): array {
                $totalIncidents = $group->count();
                $pepSchedules = $group->flatMap(fn (array $item) => $item['incident']->pepSchedules);
                $pepScheduleCount = $pepSchedules->count();
                $pepDoneCount = $pepSchedules->where('status', 'Done')->count();
                $topAnimalType = $group
                    ->groupBy(fn (array $item) => $item['incident']->animal_type)
                    ->map(fn ($animalGroup) => $animalGroup->count())
                    ->sortDesc()
                    ->keys()
                    ->first() ?? 'N/A';
                $latestIncident = $group->sortByDesc(fn (array $item) => $item['incident']->id)->first()['incident'] ?? null;
                $aggregateLocation = $group->first()['aggregate_location'];

                return [
                    'incident_id' => $latestIncident?->id,
                    'incident_ids' => $group->map(fn (array $item) => $item['incident']->id)->values(),
                    'barangay_name' => $barangayName,
                    'latitude' => round((float) $aggregateLocation['lat'], 8),
                    'longitude' => round((float) $aggregateLocation['lng'], 8),
                    'coordinate_source' => $aggregateLocation['source'],
                    'total_incident_count' => $totalIncidents,
                    'total_incidents' => $totalIncidents,
                    'top_animal_type' => $topAnimalType,
                    'pep_compliance_rate' => $pepScheduleCount > 0
                        ? round(($pepDoneCount / $pepScheduleCount) * 100, 1)
                        : 0,
                    'risk_level' => $this->riskLevelForIncidentCount($totalIncidents),
                ];
            })
            ->sortByDesc('total_incident_count')
            ->values();

        $heatPoints = $data->map(fn (array $item) => [
            'barangay_name' => $item['barangay_name'],
            'latitude' => $item['latitude'],
            'longitude' => $item['longitude'],
            'intensity' => $this->heatIntensityForIncidentCount($item['total_incident_count']),
            'total_incident_count' => $item['total_incident_count'],
        ])->values();

        $payload = [
            'success' => true,
            'data' => $data,
            'heat_points' => $heatPoints,
            'bounds' => [
                'southwest' => [DigosBarangayCoordinates::BOUNDS['south'], DigosBarangayCoordinates::BOUNDS['west']],
                'northeast' => [DigosBarangayCoordinates::BOUNDS['north'], DigosBarangayCoordinates::BOUNDS['east']],
            ],
            'center' => [DigosBarangayCoordinates::CENTER['lat'], DigosBarangayCoordinates::CENTER['lng']],
            'zoom' => 11,
            'generated_at' => now()->toDateTimeString(),
        ];

        if ($includeIncidentPoints) {
            $payload['incident_points'] = $incidents
                ->filter(fn (array $item) => $item['exact_location'] !== null)
                ->map(fn (array $item) => [
                    'incident_id' => $item['incident']->id,
                    'barangay_name' => $item['incident']->barangay->name,
                    'latitude' => $item['exact_location']['lat'],
                    'longitude' => $item['exact_location']['lng'],
                ])
                ->values();
        }

        return $payload;
    }

    public function publicBarangayStats(): JsonResponse
    {
        try {
            $year = (int) now()->year;
            $stats = Barangay::withCount([
                'incidents' => fn ($query) => $query->whereYear('incident_date', $year),
            ])
                ->orderByDesc('incidents_count')
                ->get()
                ->mapWithKeys(fn (Barangay $barangay) => [$barangay->name => $barangay->incidents_count]);

            return response()->json(['success' => true, 'year' => $year, 'data' => $stats]);
        } catch (\Throwable $exception) {
            return $this->publicApiFailure(
                $exception,
                'Public statistics are temporarily unavailable. Please try again later.',
                'PUBLIC_BARANGAY_STATISTICS_UNAVAILABLE'
            );
        }
    }

    public function publicClinics(): JsonResponse
    {
        try {
            $keys = [
                'clinic_public_listing_enabled',
                'clinic_name',
                'clinic_type',
                'clinic_address',
                'clinic_barangay',
                'contact_email',
                'contact_number',
                'clinic_operating_hours',
                'clinic_services',
                'clinic_latitude',
                'clinic_longitude',
                'clinic_public_notes',
                'clinic_verified_at',
            ];
            $settings = Setting::query()
                ->whereIn('setting_key', $keys)
                ->pluck('setting_value', 'setting_key');

            $clinics = [];

            if (filter_var($settings->get('clinic_public_listing_enabled', false), FILTER_VALIDATE_BOOL)) {
                $name = trim((string) $settings->get('clinic_name', ''));
                if ($name !== '') {
                    $servicesValue = $settings->get('clinic_services');
                    $services = [];
                    if (is_string($servicesValue) && $servicesValue !== '') {
                        $decoded = json_decode($servicesValue, true);
                        $services = is_array($decoded)
                            ? array_values(array_filter($decoded, 'is_string'))
                            : array_values(array_filter(array_map('trim', explode(',', $servicesValue))));
                    }

                    $latitude = is_numeric($settings->get('clinic_latitude')) ? (float) $settings->get('clinic_latitude') : null;
                    $longitude = is_numeric($settings->get('clinic_longitude')) ? (float) $settings->get('clinic_longitude') : null;
                    $verifiedAt = $settings->get('clinic_verified_at');
                    $lastUpdated = Setting::query()->whereIn('setting_key', $keys)->max('updated_at');

                    $clinics[] = [
                        'public_id' => 'primary-clinic',
                        'name' => $name,
                        'clinic_type' => $settings->get('clinic_type') ?: 'BITEMAP Partner Animal Bite Center',
                        'address' => $settings->get('clinic_address') ?: null,
                        'barangay' => $settings->get('clinic_barangay') ?: null,
                        'phone' => $settings->get('contact_number') ?: null,
                        'public_email' => $settings->get('contact_email') ?: null,
                        'operating_hours' => $settings->get('clinic_operating_hours') ?: null,
                        'services' => $services,
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                        'public_notes' => $settings->get('clinic_public_notes') ?: null,
                        'verified' => ! blank($verifiedAt),
                        'is_partner' => true,
                        'source' => 'bitemap_partner',
                        'last_verified_at' => $verifiedAt ?: null,
                        'last_updated_at' => $lastUpdated ? Carbon::parse($lastUpdated)->toDateString() : null,
                        'open_now' => null,
                    ];
                }
            }

            foreach ($this->getPublicClinicDirectory() as $externalClinic) {
                $clinics[] = $externalClinic;
            }

            return response()->json([
                'success' => true,
                'data' => $clinics,
            ]);
        } catch (\Throwable $exception) {
            return $this->publicApiFailure(
                $exception,
                'Unable to load clinic information. Please try again later.',
                'PUBLIC_CLINIC_DIRECTORY_UNAVAILABLE'
            );
        }
    }

    /**
     * Curated verified directory of Animal Bite Centers and hospitals providing
     * rabies post-exposure prophylaxis in Digos City, Davao del Sur.
     *
     * Note: BITEMAP's management system remains exclusive to the partner private ABC.
     * Other clinics displayed on the public map are directory references only.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getPublicClinicDirectory(): array
    {
        return [
            [
                'public_id' => 'abtc-digos-cho',
                'name' => 'Digos City Animal Bite Treatment Center',
                'clinic_type' => 'Public / LGU Animal Bite Treatment Center',
                'address' => 'Lim Street, Barangay Zone 3, Digos City, Davao del Sur',
                'barangay' => 'Zone 3',
                'phone' => '(082) 553-2470',
                'public_email' => null,
                'operating_hours' => 'Monday-Friday, 8:00 AM-5:00 PM',
                'services' => [
                    'Animal bite assessment',
                    'Anti-rabies vaccination',
                    'PEP schedule follow-up',
                    'Wound care',
                    'PhilHealth Animal Bite Package',
                ],
                'latitude' => 6.7490,
                'longitude' => 125.3565,
                'public_notes' => 'City Health Office public ABTC. PhilHealth-accredited rabies post-exposure prophylaxis facility.',
                'verified' => true,
                'is_partner' => false,
                'source' => 'Public Health Directory',
                'last_verified_at' => '2026-01-15',
                'last_updated_at' => '2026-01-15',
                'open_now' => null,
            ],
            [
                'public_id' => 'abtc-ddsph',
                'name' => 'Davao del Sur Provincial Hospital - ABTC',
                'clinic_type' => 'Public Provincial Hospital ABTC',
                'address' => 'OPD Building, Lapu-Lapu Street, Barangay Zone 2, Digos City, Davao del Sur',
                'barangay' => 'Zone 2',
                'phone' => '(082) 553-2550',
                'public_email' => null,
                'operating_hours' => 'Monday-Friday, 8:00 AM-5:00 PM (Emergency 24/7)',
                'services' => [
                    'Animal bite assessment',
                    'Anti-rabies vaccination',
                    'Rabies Immunoglobulin (eRIG/hRIG)',
                    'Wound care',
                    'Tetanus immunization',
                ],
                'latitude' => 6.7535,
                'longitude' => 125.3530,
                'public_notes' => 'Provincial government tertiary hospital providing anti-rabies vaccination and emergency post-exposure care.',
                'verified' => true,
                'is_partner' => false,
                'source' => 'Public Health Directory',
                'last_verified_at' => '2026-01-15',
                'last_updated_at' => '2026-01-15',
                'open_now' => null,
            ],
            [
                'public_id' => 'abc-jgmd-digos',
                'name' => 'JGMD Digos City Animal Bite Center and Medical Clinic',
                'clinic_type' => 'Private Animal Bite Center',
                'address' => 'Vinzon Street, Barangay Zone 3, Digos City, Davao del Sur',
                'barangay' => 'Zone 3',
                'phone' => '0915-350-3565',
                'public_email' => null,
                'operating_hours' => 'Monday-Saturday, 8:00 AM-5:00 PM',
                'services' => [
                    'Animal bite assessment',
                    'Anti-rabies vaccination',
                    'Rabies Immunoglobulin (eRIG/hRIG)',
                    'Wound care',
                    'PEP schedule follow-up',
                ],
                'latitude' => 6.7485,
                'longitude' => 125.3582,
                'public_notes' => 'Private animal bite clinic offering consultation, active vaccination, and rabies immunoglobulin.',
                'verified' => true,
                'is_partner' => false,
                'source' => 'Public Health Directory',
                'last_verified_at' => '2026-01-15',
                'last_updated_at' => '2026-01-15',
                'open_now' => null,
            ],
            [
                'public_id' => 'abc-darc-digos',
                'name' => 'Digos Animal Bite Care Center (DARC)',
                'clinic_type' => 'Private Animal Bite Center',
                'address' => 'Lapu-Lapu Extension, Purok Cabbage, Barangay San Jose, Digos City, Davao del Sur',
                'barangay' => 'San Jose',
                'phone' => '0977-299-4167',
                'public_email' => null,
                'operating_hours' => 'Monday-Saturday, 8:00 AM-5:00 PM',
                'services' => [
                    'Animal bite assessment',
                    'Anti-rabies vaccination',
                    'PEP schedule follow-up',
                    'Wound care',
                ],
                'latitude' => 6.7472,
                'longitude' => 125.3540,
                'public_notes' => 'Private outpatient animal bite care center.',
                'verified' => true,
                'is_partner' => false,
                'source' => 'Public Health Directory',
                'last_verified_at' => '2026-01-15',
                'last_updated_at' => '2026-01-15',
                'open_now' => null,
            ],
            [
                'public_id' => 'hospital-mcdc-digos',
                'name' => 'Medical Center of Digos Cooperative (MCDC Hospital)',
                'clinic_type' => 'Private Cooperative Tertiary Hospital',
                'address' => 'National Highway, Barangay Tres de Mayo, Digos City, Davao del Sur',
                'barangay' => 'Tres De Mayo',
                'phone' => '(082) 553-3333',
                'public_email' => null,
                'operating_hours' => 'Open 24 Hours (Emergency & OPD)',
                'services' => [
                    'Animal bite assessment',
                    'Anti-rabies vaccination',
                    'Rabies Immunoglobulin (hRIG)',
                    'Wound care',
                    'Emergency bite trauma management',
                ],
                'latitude' => 6.7680,
                'longitude' => 125.3395,
                'public_notes' => 'Tertiary cooperative hospital with 24/7 emergency department for animal exposure and rabies treatment.',
                'verified' => true,
                'is_partner' => false,
                'source' => 'Public Health Directory',
                'last_verified_at' => '2026-01-15',
                'last_updated_at' => '2026-01-15',
                'open_now' => null,
            ],
            [
                'public_id' => 'hospital-digos-doctors',
                'name' => 'Digos Doctors Hospital',
                'clinic_type' => 'Private Tertiary Hospital',
                'address' => 'McArthur Highway, Barangay Kiagot, Digos City, Davao del Sur',
                'barangay' => 'Kiagot',
                'phone' => '(082) 553-2771',
                'public_email' => null,
                'operating_hours' => 'Open 24 Hours (Emergency Room)',
                'services' => [
                    'Animal bite assessment',
                    'Anti-rabies vaccination',
                    'Rabies Immunoglobulin (eRIG/hRIG)',
                    'Wound care',
                    'Specialist consultation',
                ],
                'latitude' => 6.7812,
                'longitude' => 125.3578,
                'public_notes' => 'Private general hospital equipped for 24-hour bite management and PEP protocols.',
                'verified' => true,
                'is_partner' => false,
                'source' => 'Public Health Directory',
                'last_verified_at' => '2026-01-15',
                'last_updated_at' => '2026-01-15',
                'open_now' => null,
            ],
        ];
    }

    private function publicApiFailure(\Throwable $exception, string $message, string $code): JsonResponse
    {
        Log::error('Public API request failed', [
            'exception' => $exception,
            'error_code' => $code,
        ]);

        return response()->json([
            'success' => false,
            'message' => $message,
            'error' => $message,
            'code' => $code,
        ], 500);
    }

    public function animals(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [],
            'message' => 'Animal registry is not part of the current MySQL schema.',
        ]);
    }

    private function validatePatient(Request $request, bool $creating): array
    {
        $input = $request->all();
        if (blank($input['full_name'] ?? null) && filled($input['patient_name'] ?? null)) {
            $input['full_name'] = $input['patient_name'];
        }
        $structuredNameFields = ['first_name', 'middle_name', 'last_name', 'suffix'];
        $structuredAddressFields = ['address_line', 'residence_barangay', 'city_municipality', 'province'];
        $hasStructuredName = collect($structuredNameFields)->contains(fn (string $field): bool => $request->exists($field));
        $hasStructuredAddress = collect($structuredAddressFields)->contains(fn (string $field): bool => $request->exists($field));

        foreach (array_merge($structuredNameFields, $structuredAddressFields, ['full_name', 'address', 'contact_number']) as $field) {
            if (array_key_exists($field, $input) && is_string($input[$field])) {
                $input[$field] = Patient::normalizeText($input[$field]);
            }
        }

        $nameRule = ['nullable', 'string', 'min:1', 'max:50', 'regex:/^(?=.*\p{L})[\p{L}\p{M}]+(?:[ \'\x{2019}-][\p{L}\p{M}]+)*$/u'];
        $validator = Validator::make($input, [
            'first_name' => [$hasStructuredName ? 'required' : 'nullable', 'string', 'min:2', 'max:50', 'regex:/^(?=.*\p{L})[\p{L}\p{M}]+(?:[ \'\x{2019}-][\p{L}\p{M}]+)*$/u'],
            'middle_name' => $nameRule,
            'last_name' => [$hasStructuredName ? 'required' : 'nullable', 'string', 'min:2', 'max:50', 'regex:/^(?=.*\p{L})[\p{L}\p{M}]+(?:[ \'\x{2019}-][\p{L}\p{M}]+)*$/u'],
            'suffix' => ['nullable', Rule::in(['Jr.', 'Sr.', 'II', 'III', 'IV', 'V'])],
            'full_name' => [$hasStructuredName ? 'nullable' : 'required', 'string', 'max:150'],
            'age' => ['required', 'integer', 'min:0', 'max:120'],
            'sex' => ['required', Rule::in(['Male', 'Female'])],
            'address_line' => [$hasStructuredAddress ? 'required' : 'nullable', 'string', 'min:3', 'max:150'],
            'residence_barangay' => [$hasStructuredAddress ? 'required' : 'nullable', 'string', 'min:2', 'max:80'],
            'city_municipality' => [$hasStructuredAddress ? 'required' : 'nullable', 'string', 'min:2', 'max:80'],
            'province' => [$hasStructuredAddress ? 'required' : 'nullable', 'string', 'min:2', 'max:80'],
            'address' => [$hasStructuredAddress ? 'nullable' : 'required', 'string', 'max:500'],
            'barangay_id' => ['nullable', 'exists:barangays,id'],
            'contact_number' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'sms_consent' => ['sometimes', 'nullable', 'boolean'],
        ], [
            'first_name.regex' => 'First name may contain letters, spaces, hyphens, and apostrophes only.',
            'middle_name.regex' => 'Middle name may contain letters, spaces, hyphens, and apostrophes only.',
            'last_name.regex' => 'Last name may contain letters, spaces, hyphens, and apostrophes only.',
            'age.max' => 'Age must not be greater than 120.',
        ]);

        $validator->after(function ($validator) use ($input): void {
            $contact = (string) ($input['contact_number'] ?? '');
            $smsConsent = filter_var($input['sms_consent'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($contact !== '' && (preg_match('/^\d+$/', $contact) !== 1 || strlen($contact) !== 11)) {
                $validator->errors()->add('contact_number', 'Contact number must contain exactly 11 digits.');
            } elseif ($contact !== '' && ! str_starts_with($contact, '09')) {
                $validator->errors()->add('contact_number', 'Contact number must start with 09.');
            }

            if ($smsConsent && $contact === '') {
                $validator->errors()->add('contact_number', 'A valid contact number is required to enable SMS reminders.');
            }
        });

        $data = $validator->validate();
        if ($hasStructuredName) {
            $data['full_name'] = Patient::composeFullName($data);
        }
        if ($hasStructuredAddress) {
            $data['address'] = Patient::composeAddress($data);
        }

        $data['barangay_id'] = blank($data['barangay_id'] ?? null) ? null : $data['barangay_id'];
        $data['contact_number'] = blank($data['contact_number'] ?? null) ? null : $data['contact_number'];
        if ($creating) {
            $data['sms_consent'] = $request->boolean('sms_consent', false);
        } elseif ($request->has('sms_consent')) {
            $data['sms_consent'] = $request->boolean('sms_consent');
        } else {
            unset($data['sms_consent']);
        }

        return $data;
    }

    private function resolveIncidentPatient(Request $request, ?Patient $fallback = null): Patient
    {
        if ($request->filled('patient_id') || $request->input('patient_type') === 'existing') {
            $data = $request->validate([
                'patient_id' => ['required', 'integer', 'exists:patients,id'],
            ], [
                'patient_id.required' => 'Select an existing patient.',
                'patient_id.exists' => 'The selected patient could not be found.',
            ]);

            return Patient::findOrFail($data['patient_id']);
        }

        if ($fallback) {
            return $fallback;
        }

        $patientData = $this->validatePatient($request, true);
        $patientData['barangay_id'] = null;

        return Patient::create($patientData)->fresh();
    }

    private function incidentData(Request $request, Patient $patient, ?Incident $incident = null): array
    {
        $hasStoredAssessment = $incident?->exposure_contact_types !== null;
        $hasAssessmentInput = $request->exists('exposure_contact_types');
        $requiresStructuredAssessment = $incident === null || $hasStoredAssessment || $hasAssessmentInput;
        $requiresPepStartDate = $incident === null || $incident->pep_start_date !== null || $request->exists('pep_start_date');

        $validator = Validator::make($request->all(), [
            'incident_date' => ['required', 'date', 'before_or_equal:today'],
            'incident_time' => ['nullable'],
            'first_consult_date' => ['nullable', 'date', 'after_or_equal:incident_date', 'before_or_equal:today'],
            'pep_start_date' => [Rule::requiredIf($requiresPepStartDate), 'nullable', 'date', 'after_or_equal:incident_date'],
            'animal_type' => ['nullable', 'string'],
            'bite_location' => ['nullable', 'string', 'max:150'],
            'bite_site' => ['nullable', 'string', 'max:150'],
            'exposure_contact_types' => [
                Rule::requiredIf($requiresStructuredAssessment),
                'nullable',
                'array',
                'min:1',
            ],
            'exposure_contact_types.*' => [
                'string',
                'distinct',
                Rule::in(['touching_or_feeding', 'lick', 'nibbling', 'scratch', 'bite', 'bat_contact', 'other']),
            ],
            'exposure_skin_condition' => ['nullable', Rule::in(['intact', 'broken', 'unknown'])],
            'exposure_bleeding_present' => ['nullable', 'boolean'],
            'exposure_transdermal' => ['nullable', 'boolean'],
            'exposure_saliva_contact_site' => ['nullable', Rule::in(['none', 'intact_skin', 'broken_skin', 'mucous_membrane', 'unknown'])],
            'exposure_direct_bat_contact' => ['nullable', 'boolean'],
            'who_category' => [Rule::requiredIf($requiresStructuredAssessment), 'nullable', Rule::in(['I', 'II', 'III', 'Category I', 'Category II', 'Category III'])],
            'who_category_confirmed' => ['nullable', 'boolean'],
            'who_category_override_reason' => ['nullable', 'string', 'max:1000'],
            'status' => ['nullable', 'string'],
            'location_scope' => ['required', Rule::in(['within_digos', 'outside_digos'])],
            'barangay_id' => [
                Rule::requiredIf($request->input('location_scope') === 'within_digos'),
                'nullable',
                'exists:barangays,id',
                'prohibited_if:location_scope,outside_digos',
            ],
            'location_lat' => [
                'nullable',
                'numeric',
                'between:-90,90',
                'required_with:location_lng',
                'prohibited_if:location_scope,outside_digos',
            ],
            'location_lng' => [
                'nullable',
                'numeric',
                'between:-180,180',
                'required_with:location_lat',
                'prohibited_if:location_scope,outside_digos',
            ],
            'incident_city_municipality' => [
                Rule::requiredIf($request->input('location_scope') === 'outside_digos'),
                'nullable',
                'string',
                'min:2',
                'max:100',
                'prohibited_if:location_scope,within_digos',
            ],
            'incident_province' => [
                Rule::requiredIf($request->input('location_scope') === 'outside_digos'),
                'nullable',
                'string',
                'min:2',
                'max:100',
                'prohibited_if:location_scope,within_digos',
            ],
            'incident_specific_location' => [
                'nullable',
                'string',
                'max:200',
                'prohibited_if:location_scope,within_digos',
            ],
            'notes' => ['nullable', 'string'],
            'sms_consent' => ['sometimes', 'nullable', 'boolean'],
        ], [
            'location_scope.required' => 'Select whether the incident occurred within or outside Digos City.',
            'barangay_id.required' => 'Barangay of Incident is required for incidents within Digos City.',
            'incident_city_municipality.required' => 'City / Municipality of Incident is required for incidents outside Digos City.',
            'incident_province.required' => 'Province of Incident is required for incidents outside Digos City.',
            'exposure_contact_types.required' => 'Select at least one nature of contact for the exposure assessment.',
            'who_category.required' => 'A clinic professional must select the final WHO category.',
            'pep_start_date.required' => 'Enter the first vaccine dose date to generate the PEP schedule.',
            'pep_start_date.after_or_equal' => 'PEP Start Date cannot be earlier than Date of Incident.',
            'first_consult_date.after_or_equal' => 'Date of First Consult cannot be earlier than Date of Incident.',
        ]);

        $data = $validator->validate();
        $incidentDate = Carbon::parse($data['incident_date'])->toDateString();
        $firstConsultDate = blank($data['first_consult_date'] ?? null) ? null : Carbon::parse($data['first_consult_date'])->toDateString();
        $pepStartDate = blank($data['pep_start_date'] ?? null) ? null : Carbon::parse($data['pep_start_date'])->toDateString();

        if ($firstConsultDate && $pepStartDate && Carbon::parse($pepStartDate)->lt(Carbon::parse($firstConsultDate))) {
            throw ValidationException::withMessages([
                'pep_start_date' => 'PEP Start Date cannot be earlier than Date of First Consult.',
            ]);
        }

        if (! $requiresStructuredAssessment && $incident && $request->filled('who_category')) {
            $submittedCategory = $this->normalizeWhoCategory($request->string('who_category')->toString());
            if ($submittedCategory !== $incident->who_category) {
                throw ValidationException::withMessages([
                    'exposure_contact_types' => 'Complete the structured exposure assessment before changing a legacy WHO category.',
                ]);
            }
        }

        $classificationData = $requiresStructuredAssessment
            ? $this->whoClassificationData($request, $data, $incident)
            : [
                'who_category' => $incident?->who_category ?? $this->normalizeWhoCategory($data['who_category'] ?? 'Category II'),
                'exposure_contact_types' => $incident?->exposure_contact_types,
                'exposure_skin_condition' => $incident?->exposure_skin_condition,
                'exposure_bleeding_present' => $incident?->exposure_bleeding_present,
                'exposure_transdermal' => $incident?->exposure_transdermal,
                'exposure_saliva_contact_site' => $incident?->exposure_saliva_contact_site,
                'exposure_direct_bat_contact' => $incident?->exposure_direct_bat_contact,
                'suggested_who_category' => $incident?->suggested_who_category,
                'who_category_suggestion_reason' => $incident?->who_category_suggestion_reason,
                'who_category_override_reason' => $incident?->who_category_override_reason,
                'who_category_confirmed_by' => $incident?->who_category_confirmed_by,
                'who_category_confirmed_at' => $incident?->who_category_confirmed_at,
            ];

        return array_merge([
            'patient_id' => $patient->id,
            'location_scope' => $data['location_scope'],
            'barangay_id' => $data['location_scope'] === 'within_digos' ? $data['barangay_id'] : null,
            'incident_date' => $incidentDate,
            'incident_time' => $data['incident_time'] ?? null,
            'first_consult_date' => $firstConsultDate,
            'pep_start_date' => $pepStartDate,
            'animal_type' => $this->normalizeAnimalType($data['animal_type'] ?? 'Dog'),
            'animal_description' => $request->input('animal_description'),
            'bite_site' => $data['bite_site'] ?? $data['bite_location'] ?? 'Not specified',
            'location_lat' => $data['location_scope'] === 'within_digos' ? ($data['location_lat'] ?? null) : null,
            'location_lng' => $data['location_scope'] === 'within_digos' ? ($data['location_lng'] ?? null) : null,
            'incident_city_municipality' => $data['location_scope'] === 'outside_digos'
                ? trim($data['incident_city_municipality'])
                : null,
            'incident_province' => $data['location_scope'] === 'outside_digos'
                ? trim($data['incident_province'])
                : null,
            'incident_specific_location' => $data['location_scope'] === 'outside_digos'
                ? (blank($data['incident_specific_location'] ?? null) ? null : trim($data['incident_specific_location']))
                : null,
            'status' => $this->normalizeIncidentStatus($data['status'] ?? 'Active'),
            'reported_by' => $request->user()?->id,
            'notes' => $data['notes'] ?? null,
        ], $classificationData);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function whoClassificationData(Request $request, array $data, ?Incident $incident): array
    {
        $contactTypes = collect($data['exposure_contact_types'] ?? [])->sort()->values()->all();
        $hasWoundContact = in_array('bite', $contactTypes, true) || in_array('scratch', $contactTypes, true);
        $assessment = [
            'exposure_contact_types' => $contactTypes,
            'exposure_skin_condition' => $hasWoundContact ? ($data['exposure_skin_condition'] ?? null) : null,
            'exposure_bleeding_present' => $hasWoundContact ? ($data['exposure_bleeding_present'] ?? null) : null,
            'exposure_transdermal' => $hasWoundContact ? ($data['exposure_transdermal'] ?? null) : null,
            'exposure_saliva_contact_site' => in_array('lick', $contactTypes, true) ? ($data['exposure_saliva_contact_site'] ?? null) : null,
            'exposure_direct_bat_contact' => in_array('bat_contact', $contactTypes, true) ? ($data['exposure_direct_bat_contact'] ?? null) : null,
        ];

        $suggestion = app(WhoExposureClassificationService::class)->classify($assessment);
        $finalCategory = $this->normalizeWhoCategory($data['who_category']);
        $overrideReason = blank($data['who_category_override_reason'] ?? null)
            ? null
            : trim($data['who_category_override_reason']);

        if ($suggestion['category'] !== null && $suggestion['category'] !== $finalCategory && $overrideReason === null) {
            throw ValidationException::withMessages([
                'who_category_override_reason' => 'Explain the clinical finding that changed the system-suggested category.',
            ]);
        }

        if ($suggestion['category'] === null || $suggestion['category'] === $finalCategory) {
            $overrideReason = null;
        }

        $storedAssessment = $incident ? [
            'exposure_contact_types' => collect($incident->exposure_contact_types ?? [])->sort()->values()->all(),
            'exposure_skin_condition' => $incident->exposure_skin_condition,
            'exposure_bleeding_present' => $incident->exposure_bleeding_present,
            'exposure_transdermal' => $incident->exposure_transdermal,
            'exposure_saliva_contact_site' => $incident->exposure_saliva_contact_site,
            'exposure_direct_bat_contact' => $incident->exposure_direct_bat_contact,
        ] : null;
        $confirmationChanged = $incident === null
            || $storedAssessment !== $assessment
            || $incident->who_category !== $finalCategory
            || $incident->suggested_who_category !== $suggestion['category']
            || $incident->who_category_confirmed_at === null;

        if ($confirmationChanged && $request->boolean('who_category_confirmed') !== true) {
            throw ValidationException::withMessages([
                'who_category_confirmed' => 'A clinic professional must clinically confirm the final WHO category before saving.',
            ]);
        }

        return array_merge($assessment, [
            'who_category' => $finalCategory,
            'suggested_who_category' => $suggestion['category'],
            'who_category_suggestion_reason' => $suggestion['reason'],
            'who_category_override_reason' => $overrideReason,
            'who_category_confirmed_by' => $confirmationChanged ? $request->user()?->id : $incident?->who_category_confirmed_by,
            'who_category_confirmed_at' => $confirmationChanged ? now() : $incident?->who_category_confirmed_at,
        ]);
    }

    private function inventoryData(Request $request, bool $partial = false): array
    {
        $matchedCatalog = InventoryProductCatalog::match(
            is_string($request->input('item_name')) ? $request->input('item_name') : null,
            is_string($request->input('brand')) ? $request->input('brand') : null
        );

        if ($matchedCatalog && (! $partial || $request->filled('item_name'))) {
            $request->merge(['item_type' => $matchedCatalog['item_type']]);
        }

        $rules = [
            'item_name' => [$partial ? 'sometimes' : 'required', 'string', 'max:150'],
            'brand' => ['nullable', 'string', 'max:100'],
            'item_type' => [$partial ? 'sometimes' : 'required', 'string'],
            'current_stock' => [$partial ? 'sometimes' : 'required', 'integer', 'min:0'],
            'unit' => [$partial ? 'sometimes' : 'required', 'string', 'max:50'],
            'reorder_level' => [$partial ? 'sometimes' : 'required', 'integer', 'min:0'],
            'expiry_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];

        $data = $request->validate($rules);

        if (isset($data['item_name'])) {
            $data['item_name'] = trim($data['item_name']);
        }

        if (array_key_exists('brand', $request->all())) {
            $data['brand'] = blank($request->input('brand')) ? null : trim((string) $request->input('brand'));
        } elseif ($matchedCatalog) {
            $data['brand'] = $matchedCatalog['brand'];
        }

        if (array_key_exists('description', $data)) {
            $data['description'] = blank($data['description']) ? null : trim((string) $data['description']);
        }

        if (array_key_exists('brand', $data) && ! Schema::hasColumn('inventory', 'brand')) {
            unset($data['brand']);
        }

        if (array_key_exists('description', $data) && ! Schema::hasColumn('inventory', 'description')) {
            unset($data['description']);
        }

        if (isset($data['item_type'])) {
            $data['item_type'] = $this->normalizeInventoryType($data['item_type']);
        }

        return $data;
    }

    private function findDuplicateInventoryItem(string $itemName, ?int $ignoreId = null): ?Inventory
    {
        $candidateNames = InventoryProductCatalog::duplicateNamesFor($itemName);
        if ($candidateNames === []) {
            return null;
        }

        return Inventory::query()
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->get(['id', 'item_name'])
            ->first(fn (Inventory $existing) => in_array(
                InventoryProductCatalog::normalize($existing->item_name),
                $candidateNames,
                true
            ));
    }

    private function syncInventoryNearestExpiry(Inventory $inventory): void
    {
        $nearestExpiry = $inventory->batches()
            ->where('quantity_remaining', '>', 0)
            ->whereDate('expiry_date', '>=', today())
            ->orderBy('expiry_date')
            ->value('expiry_date');

        $inventory->update(['expiry_date' => $nearestExpiry]);
    }

    private function createPepScheduleForIncident(Incident $incident): void
    {
        $this->syncPepScheduleForIncident($incident);
    }

    private function syncPepScheduleForIncident(Incident $incident, bool $updateExisting = false): void
    {
        if (! $incident->pep_start_date) {
            return;
        }

        $startDate = Carbon::parse($incident->pep_start_date);

        foreach (self::PEP_DOSE_DAY_OFFSETS as $day) {
            $schedule = PepSchedule::firstOrNew([
                'incident_id' => $incident->id,
                'dose_day' => $day,
            ]);

            if (! $schedule->exists) {
                $schedule->status = $day === 0 ? 'Upcoming' : 'Pending';
            }

            if (! $schedule->exists || $updateExisting) {
                $schedule->scheduled_date = $startDate->copy()->addDays($day)->toDateString();
                $schedule->save();
            }
        }
    }

    private function storeNotificationLog(Request $request, string $channel): JsonResponse
    {
        $recipient = $channel === 'SMS' ? $request->input('phone') : $request->input('to');
        $message = $request->input('message', '');
        $patientId = $request->input('patientId') ?? $request->input('patient_id');
        $incidentId = $request->input('incidentId') ?? $request->input('incident_id');
        $pepScheduleId = $request->input('pepScheduleId') ?? $request->input('pep_schedule_id');
        $reminderType = $request->input('reminderType') ?? $request->input('reminder_type');
        $scheduledDate = $request->input('scheduledDate') ?? $request->input('scheduled_date');
        $retryNotificationId = $request->input('retryNotificationId') ?? $request->input('retry_notification_id');
        $status = 'Sent';
        $deliveryResponse = 'Logged locally. External gateway not configured yet.';

        $incident = $incidentId ? Incident::with('patient')->find($incidentId) : null;
        $patient = $incident?->patient ?? ($patientId ? Patient::find($patientId) : null);
        $schedule = $pepScheduleId ? PepSchedule::find($pepScheduleId) : null;

        if ($channel === 'SMS' && (! $patient || ! app(VaccinationReminderService::class)->hasExplicitSmsConsent($patient, $incident))) {
            return response()->json([
                'success' => false,
                'message' => 'Reminder skipped because explicit SMS consent is not available.',
                'data' => null,
            ], 422);
        }

        if ($channel === 'SMS' && (blank($recipient) || ! PhoneNumber::isValidPhilippineMobile((string) $recipient))) {
            return response()->json([
                'success' => false,
                'message' => 'Reminder skipped because a valid contact number is not available.',
                'data' => null,
            ], 422);
        }

        $resolvedIncidentId = $incident?->id ?? $schedule?->incident_id ?? $incidentId;
        $resolvedPatientId = $patient?->id ?? $patientId;
        $resolvedScheduledDate = $schedule?->scheduled_date?->toDateString() ?? ($scheduledDate ? Carbon::parse($scheduledDate)->toDateString() : null);
        $resolvedReminderType = trim((string) ($reminderType ?: 'Vaccination Reminder'));
        $reminderKey = $channel === 'SMS' && $resolvedPatientId && $resolvedIncidentId && $pepScheduleId && $resolvedScheduledDate
            ? app(VaccinationReminderService::class)->buildReminderKey(
                $resolvedPatientId,
                $resolvedIncidentId,
                $pepScheduleId,
                $resolvedReminderType,
                $resolvedScheduledDate
            )
            : null;

        if ($channel === 'SMS' && $retryNotificationId) {
            $notification = Notification::whereKey($retryNotificationId)->where('notification_type', 'SMS')->first();
            if (! $notification || $notification->status !== 'Failed') {
                return response()->json([
                    'success' => false,
                    'message' => 'Only failed SMS reminders can be retried.',
                    'data' => $notification,
                ], 422);
            }

            [$status, $deliveryResponse] = $this->sendSmsThroughGateway((string) $recipient, (string) $message);
            $notification->update([
                'recipient' => $recipient,
                'message' => $message,
                'status' => $status,
                'sent_at' => in_array($status, ['Sent', 'Delivered'], true) ? now() : null,
                'delivery_response' => $deliveryResponse,
            ]);

            $this->writeAudit($request, 'Retry '.$channel, 'Notifications', $notification->id, $channel.' reminder retry to '.PhoneNumber::mask((string) $recipient).' marked as '.$status.'.');

            return response()->json([
                'success' => $status !== 'Failed',
                'message' => $channel.' '.strtolower($status).'.',
                'data' => $notification->fresh(),
                'meta' => ['duplicate' => false, 'retried' => true],
            ], $status === 'Failed' ? 422 : 200);
        }

        $notification = null;
        if ($resolvedPatientId && $reminderKey) {
            if ($channel === 'SMS' && $pepScheduleId && $resolvedScheduledDate) {
                $existingScheduleReminder = Notification::query()
                    ->where('patient_id', $resolvedPatientId)
                    ->where('incident_id', $resolvedIncidentId)
                    ->where('pep_schedule_id', $pepScheduleId)
                    ->where('notification_type', 'SMS')
                    ->whereDate('scheduled_date', $resolvedScheduledDate)
                    ->whereIn('status', ['Pending', 'Sent', 'Delivered'])
                    ->first();

                if ($existingScheduleReminder) {
                    return response()->json([
                        'success' => true,
                        'message' => 'This reminder is already recorded as '.$existingScheduleReminder->status.'.',
                        'data' => $existingScheduleReminder,
                        'meta' => ['duplicate' => true, 'retried' => false],
                    ]);
                }
            }

            $legacyPending = Notification::query()
                ->whereNull('reminder_key')
                ->where('patient_id', $resolvedPatientId)
                ->where('incident_id', $resolvedIncidentId)
                ->where('notification_type', $channel)
                ->where('recipient', $recipient)
                ->where('message', $message)
                ->where('status', 'Pending')
                ->first();

            if ($legacyPending) {
                return response()->json([
                    'success' => true,
                    'message' => 'This reminder is already recorded as Pending.',
                    'data' => $legacyPending,
                    'meta' => ['duplicate' => true, 'retried' => false],
                ]);
            }

            $notification = Notification::firstOrCreate(
                ['reminder_key' => $reminderKey],
                [
                    'patient_id' => $resolvedPatientId,
                    'incident_id' => $resolvedIncidentId,
                    'pep_schedule_id' => $pepScheduleId,
                    'notification_type' => $channel,
                    'reminder_type' => $resolvedReminderType,
                    'scheduled_date' => $resolvedScheduledDate,
                    'recipient' => $recipient,
                    'message' => $message,
                    'status' => 'Pending',
                    'delivery_response' => 'Reminder reserved for processing.',
                ]
            );

            if (! $notification->wasRecentlyCreated) {
                return response()->json([
                    'success' => true,
                    'message' => 'This reminder is already recorded as '.$notification->status.'.',
                    'data' => $notification,
                    'meta' => ['duplicate' => true, 'retried' => false],
                ]);
            }
        }

        if ($channel === 'SMS') {
            [$status, $deliveryResponse] = $this->sendSmsThroughGateway((string) $recipient, (string) $message);
        }

        if ($notification) {
            $notification->update([
                'status' => $status,
                'sent_at' => in_array($status, ['Sent', 'Delivered'], true) ? now() : null,
                'delivery_response' => $deliveryResponse,
            ]);
        } elseif ($resolvedPatientId) {
            $notification = Notification::create([
                'patient_id' => $resolvedPatientId,
                'incident_id' => $resolvedIncidentId,
                'pep_schedule_id' => $pepScheduleId,
                'notification_type' => $channel,
                'reminder_type' => $resolvedReminderType,
                'scheduled_date' => $resolvedScheduledDate,
                'reminder_key' => $reminderKey,
                'recipient' => $recipient,
                'message' => $message,
                'status' => $status,
                'sent_at' => $status === 'Sent' || $status === 'Delivered' ? now() : null,
                'delivery_response' => $deliveryResponse,
            ]);
        }

        $maskedRecipient = $channel === 'SMS' ? PhoneNumber::mask((string) $recipient) : (string) $recipient;
        $this->writeAudit($request, 'Send '.$channel, 'Notifications', $notification?->id, $channel.' reminder to '.$maskedRecipient.' marked as '.$status.'.');

        return response()->json([
            'success' => $status !== 'Failed',
            'message' => $channel.' '.strtolower($status).'.',
            'data' => $notification?->fresh(),
            'meta' => ['duplicate' => false, 'retried' => false],
        ], $status === 'Failed' ? 422 : 200);
    }

    private function shouldLogSettingValuesInAudit(string $key): bool
    {
        if ($this->isSensitiveSettingKey($key)) {
            return false;
        }

        return in_array($key, self::AUDIT_VALUE_LOGGABLE_SETTING_KEYS, true);
    }

    private function isSensitiveSettingKey(string $key): bool
    {
        if (in_array($key, self::SENSITIVE_SETTING_KEYS, true)) {
            return true;
        }

        $lower = strtolower($key);

        return str_contains($lower, 'token')
            || str_contains($lower, 'secret')
            || str_contains($lower, 'credential')
            || str_contains($lower, 'account_sid')
            || str_contains($lower, 'api_key');
    }

    private function validateAndNormalizeSettingValue(string $key, mixed $rawValue): string
    {
        if (is_array($rawValue) || is_object($rawValue)) {
            throw ValidationException::withMessages([
                'value' => ['The setting value must be a scalar value.'],
            ]);
        }

        $booleanKeys = [
            'retry_failed_sms_enabled',
            'force_password_change_approved_users',
            'security_alerts_enabled',
            'sms_service_failure_alerts_enabled',
            'queue_failure_alerts_enabled',
            'system_failure_alerts_enabled',
            'clinic_public_listing_enabled',
            'sms_reminders_enabled',
            'low_stock_alert_enabled',
            'expiring_batch_alert_enabled',
        ];

        if ($key === 'strong_passwords_required') {
            if (! in_array($rawValue, [true, 1, 'true', '1'], true)) {
                throw ValidationException::withMessages([
                    'value' => ['Strong password enforcement cannot be disabled.'],
                ]);
            }

            return 'true';
        }

        if (in_array($key, $booleanKeys, true)) {
            if (! in_array($rawValue, [true, false, 1, 0, 'true', 'false', '1', '0'], true)) {
                throw ValidationException::withMessages([
                    'value' => ["The {$key} setting must be true or false."],
                ]);
            }

            return in_array($rawValue, [true, 1, 'true', '1'], true) ? 'true' : 'false';
        }

        $intRanges = [
            'session_timeout_minutes' => [5, 480, 'Session timeout must be a whole number between 5 and 480 minutes.'],
            'max_failed_login_attempts' => [1, 20, 'Maximum failed login attempts must be a whole number between 1 and 20.'],
            'account_lock_minutes' => [1, 1440, 'Account lock duration must be a whole number between 1 and 1440 minutes.'],
            'max_sms_retry_attempts' => [0, 10, 'Maximum SMS retry attempts must be a whole number between 0 and 10.'],
            'reminder_days_before' => [0, 30, 'Reminder lead time must be a whole number between 0 and 30 days.'],
        ];

        if (isset($intRanges[$key])) {
            [$min, $max, $errorMessage] = $intRanges[$key];
            $stringVal = trim((string) $rawValue);

            if (is_bool($rawValue) || $stringVal === '' || ! preg_match('/^-?\d+$/', $stringVal)) {
                throw ValidationException::withMessages([
                    'value' => [$errorMessage],
                ]);
            }

            $intVal = (int) $stringVal;
            if ($intVal < $min || $intVal > $max) {
                throw ValidationException::withMessages([
                    'value' => [$errorMessage],
                ]);
            }

            return (string) $intVal;
        }

        $stringVal = trim((string) ($rawValue ?? ''));

        return match ($key) {
            'sms_provider' => in_array($stringVal, ['PhilSMS', 'Semaphore', 'Twilio', 'Mock', 'Other'], true)
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['Invalid SMS provider selected.'],
                ]),
            'sms_sender_id' => mb_strlen($stringVal) <= 50
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['SMS sender ID must not exceed 50 characters.'],
                ]),
            'clinic_name' => ($stringVal !== '' && mb_strlen($stringVal) <= 255)
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['Clinic name is required and must not exceed 255 characters.'],
                ]),
            'contact_email' => ($stringVal === '' || (mb_strlen($stringVal) <= 255 && filter_var($stringVal, FILTER_VALIDATE_EMAIL) !== false))
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['Contact email must be a valid email address.'],
                ]),
            'contact_number' => ($stringVal === '' || (mb_strlen($stringVal) <= 30 && preg_match('/^(\+?63|0)?[0-9\s()-]{7,20}$/', $stringVal) === 1))
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['Contact number must be a valid telephone or mobile number.'],
                ]),
            'system_timezone' => in_array($stringVal, timezone_identifiers_list(), true)
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['Invalid system timezone.'],
                ]),
            'system_language' => in_array($stringVal, ['en', 'fil'], true)
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['Invalid system language.'],
                ]),
            'clinic_latitude' => ($stringVal === '' || (is_numeric($stringVal) && (float) $stringVal >= -90 && (float) $stringVal <= 90))
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['Clinic latitude must be a valid coordinate between -90 and 90.'],
                ]),
            'clinic_longitude' => ($stringVal === '' || (is_numeric($stringVal) && (float) $stringVal >= -180 && (float) $stringVal <= 180))
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['Clinic longitude must be a valid coordinate between -180 and 180.'],
                ]),
            default => mb_strlen($stringVal) <= 500
                ? $stringVal
                : throw ValidationException::withMessages([
                    'value' => ['Setting value must not exceed 500 characters.'],
                ]),
        };
    }

    private function allowedSettingKeysForRole(?string $role): array
    {
        return match ($this->canonicalUserRole($role)) {
            'system_admin' => [
                'sms_provider',
                'sms_sender_id',
                'retry_failed_sms_enabled',
                'max_sms_retry_attempts',
                'strong_passwords_required',
                'session_timeout_minutes',
                'max_failed_login_attempts',
                'account_lock_minutes',
                'force_password_change_approved_users',
                'security_alerts_enabled',
                'sms_service_failure_alerts_enabled',
                'queue_failure_alerts_enabled',
                'system_failure_alerts_enabled',
            ],
            'clinic_admin' => [
                'clinic_name',
                'contact_email',
                'contact_number',
                'clinic_address',
                'clinic_public_listing_enabled',
                'clinic_type',
                'clinic_barangay',
                'clinic_operating_hours',
                'clinic_services',
                'clinic_latitude',
                'clinic_longitude',
                'clinic_public_notes',
                'clinic_verified_at',
                'system_timezone',
                'system_language',
                'sms_reminders_enabled',
                'reminder_days_before',
                'low_stock_alert_enabled',
                'expiring_batch_alert_enabled',
            ],
            default => [],
        };
    }

    private function smsCredentialsConfigured(): bool
    {
        return app(SmsGateway::class)->isConfigured();
    }

    private function smsServiceEnabled(): bool
    {
        return app(SmsGateway::class)->isLiveSendingEnabled();
    }

    private function settingValue(string $key, mixed $fallback = null): mixed
    {
        $value = Setting::where('setting_key', $key)->value('setting_value');

        return blank($value) ? $fallback : $value;
    }

    private function notificationSummaryMeta(): array
    {
        $today = today()->toDateString();
        $scheduleCounts = PepSchedule::query()
            ->join('incidents', 'incidents.id', '=', 'pep_schedules.incident_id')
            ->whereDate('pep_schedules.scheduled_date', '<=', $today)
            ->whereNotIn('pep_schedules.status', ['Done', 'Completed', 'Cancelled', 'Skipped'])
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN DATE(pep_schedules.scheduled_date) < ? THEN incidents.patient_id END) as overdue_patients',
                [$today]
            )
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN DATE(pep_schedules.scheduled_date) = ? THEN incidents.patient_id END) as due_today_patients',
                [$today]
            )
            ->first();
        $smsCounts = Notification::query()
            ->where('notification_type', 'SMS')
            ->selectRaw("SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) as pending_sms")
            ->selectRaw("SUM(CASE WHEN status = 'Failed' THEN 1 ELSE 0 END) as failed_sms")
            ->first();

        $overduePatients = (int) ($scheduleCounts?->overdue_patients ?? 0);
        $dueTodayPatients = (int) ($scheduleCounts?->due_today_patients ?? 0);
        $pendingSms = (int) ($smsCounts?->pending_sms ?? 0);
        $failedSms = (int) ($smsCounts?->failed_sms ?? 0);
        [$priorityCategory, $priorityCount] = match (true) {
            $overduePatients > 0 => ['overdue_patients', $overduePatients],
            $failedSms > 0 => ['failed_sms', $failedSms],
            $dueTodayPatients > 0 => ['due_today_patients', $dueTodayPatients],
            $pendingSms > 0 => ['pending_sms', $pendingSms],
            default => [null, 0],
        };
        $smsServiceEnabled = $this->smsServiceEnabled();

        return [
            'sms_service' => [
                'enabled' => $smsServiceEnabled,
                'mode' => $smsServiceEnabled ? 'enabled' : 'simulation',
                'provider' => $smsServiceEnabled
                    ? $this->settingValue('sms_provider', app(SmsGateway::class)->providerDisplayName())
                    : null,
            ],
            'summary' => [
                'overdue_patients' => $overduePatients,
                'failed_sms' => $failedSms,
                'due_today_patients' => $dueTodayPatients,
                'pending_sms' => $pendingSms,
            ],
            'priority_alert' => [
                'category' => $priorityCategory,
                'count' => $priorityCount,
            ],
        ];
    }

    private function auditLogFilters(Request $request): array
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'user' => ['nullable', 'string', 'max:150'],
            'role' => ['nullable', 'string', 'max:80'],
            'module' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:100'],
            'format' => ['nullable', Rule::in(['PDF', 'Excel'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([10, 15, 25, 50])],
        ]);

        return [
            'search' => $data['search'] ?? null,
            'date_from' => Carbon::parse($data['date_from'] ?? now()->startOfMonth()->toDateString())->startOfDay(),
            'date_to' => Carbon::parse($data['date_to'] ?? now()->toDateString())->endOfDay(),
            'user' => $data['user'] ?? 'All',
            'role' => $data['role'] ?? 'All',
            'module' => $data['module'] ?? 'All',
            'action' => $data['action'] ?? 'All',
            'format' => $data['format'] ?? 'PDF',
            'page' => $data['page'] ?? 1,
            'per_page' => $data['per_page'] ?? 10,
        ];
    }

    private function auditLogQuery(array $filters)
    {
        $query = AuditLog::with('user')
            ->whereBetween('created_at', [$filters['date_from'], $filters['date_to']]);

        $hasActionType = Schema::hasColumn('audit_logs', 'action_type');
        $hasDescription = Schema::hasColumn('audit_logs', 'description');
        $hasUserName = Schema::hasColumn('audit_logs', 'user_name');
        $hasUserRole = Schema::hasColumn('audit_logs', 'user_role');

        if (! blank($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($inner) use ($search, $hasActionType, $hasDescription, $hasUserName, $hasUserRole) {
                $inner->where('action', 'like', '%'.$search.'%')
                    ->orWhere('module', 'like', '%'.$search.'%')
                    ->orWhere('details', 'like', '%'.$search.'%');

                if ($hasActionType) {
                    $inner->orWhere('action_type', 'like', '%'.$search.'%');
                }
                if ($hasDescription) {
                    $inner->orWhere('description', 'like', '%'.$search.'%');
                }
                if ($hasUserName) {
                    $inner->orWhere('user_name', 'like', '%'.$search.'%');
                }
                if ($hasUserRole) {
                    $inner->orWhere('user_role', 'like', '%'.$search.'%');
                }

                $inner->orWhereHas('user', function ($userQuery) use ($search) {
                    $userQuery->where('name', 'like', '%'.$search.'%')
                        ->orWhere('role', 'like', '%'.$search.'%');
                });
            });
        }

        if (($filters['user'] ?? 'All') !== 'All') {
            if ($hasUserName) {
                $query->where('user_name', $filters['user']);
            } else {
                $query->whereHas('user', fn ($userQuery) => $userQuery->where('name', $filters['user']));
            }
        }

        if (($filters['role'] ?? 'All') !== 'All') {
            $roleVariants = $this->auditRoleFilterVariants((string) $filters['role']);
            if ($hasUserRole) {
                $query->whereIn('user_role', $roleVariants);
            } else {
                $query->whereHas('user', fn ($userQuery) => $userQuery->whereIn('role', $roleVariants));
            }
        }

        if (($filters['module'] ?? 'All') !== 'All') {
            $query->where('module', $filters['module']);
        }

        if (($filters['action'] ?? 'All') !== 'All') {
            if ($hasActionType) {
                $query->where(function ($inner) use ($filters) {
                    $inner->where('action', $filters['action'])->orWhere('action_type', $filters['action']);
                });
            } else {
                $query->where('action', $filters['action']);
            }
        }

        return $query;
    }

    private function auditRoleFilterVariants(string $role): array
    {
        if (strcasecmp(trim($role), 'System') === 0) {
            return ['System'];
        }

        return match ($this->canonicalUserRole($role)) {
            'system_admin' => ['system_admin', 'System Administrator', 'System Admin', 'Admin', 'admin'],
            'clinic_admin' => ['clinic_admin', 'Clinic Admin', 'Clinic Administrator'],
            'doctor' => ['doctor', 'Doctor', 'Health Officer'],
            'nurse_vaccinator' => ['nurse_vaccinator', 'Nurse/Vaccinator', 'Nurse', 'Vaccinator', 'nurse', 'vaccinator'],
            default => [$role],
        };
    }

    private function auditLogPayload(AuditLog $log): array
    {
        $user = $log->user;

        return [
            'id' => $log->id,
            'timestamp' => optional($log->created_at)->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
            'user_id' => $log->user_id,
            'user_name' => $log->user_name ?: ($user?->name ?? 'System'),
            'user_role' => $log->user_role ?: ($user?->role ?? 'System'),
            'action' => $log->action_type ?: $log->action,
            'module' => $log->module,
            'record_id' => $log->record_id,
            'description' => $log->description ?: $log->details,
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'created_at' => $log->created_at,
        ];
    }

    private function auditLogReport($logs, array $filters): array
    {
        $rows = $logs->map(fn (AuditLog $log) => [
            optional($log->created_at)->format('Y-m-d H:i:s'),
            $log->user_name ?: ($log->user?->name ?? 'System'),
            $log->user_role ?: ($log->user?->role ?? 'System'),
            $log->action_type ?: $log->action,
            $log->module,
            (string) ($log->record_id ?? '-'),
            $log->description ?: $log->details,
            $log->ip_address ?? '-',
        ])->values()->all();

        return [
            'title' => 'Audit Log Report',
            'summary' => [
                ['label' => 'Total Logs', 'value' => $logs->count()],
                ['label' => 'Date From', 'value' => $filters['date_from']->toDateString()],
                ['label' => 'Date To', 'value' => $filters['date_to']->toDateString()],
                ['label' => 'Role Filter', 'value' => $filters['role']],
                ['label' => 'Module Filter', 'value' => $filters['module']],
            ],
            'headers' => ['Timestamp', 'User', 'Role', 'Action', 'Module', 'Record ID', 'Description', 'IP Address'],
            'rows' => $rows,
            'breakdowns' => [
                'Actions' => $this->collectionToPairs($logs->groupBy(fn (AuditLog $log) => $log->action_type ?: $log->action)->map(fn ($items) => $items->count())->sortDesc()),
                'Modules' => $this->collectionToPairs($logs->groupBy('module')->map(fn ($items) => $items->count())->sortDesc()),
            ],
        ];
    }

    private function writeAudit(Request $request, string $action, string $module, mixed $recordId = null, ?string $description = null, ?User $actor = null): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        $user = $actor ?? $request->user();
        $payload = [
            'user_id' => $user?->id,
            'action' => $action,
            'module' => $module,
            'details' => $description,
            'ip_address' => $request->ip(),
        ];

        if (Schema::hasColumn('audit_logs', 'user_name')) {
            $payload['user_name'] = $user?->name ?? 'System';
        }
        if (Schema::hasColumn('audit_logs', 'user_role')) {
            $payload['user_role'] = $user?->role ?? 'System';
        }
        if (Schema::hasColumn('audit_logs', 'action_type')) {
            $payload['action_type'] = $action;
        }
        if (Schema::hasColumn('audit_logs', 'record_id')) {
            $payload['record_id'] = $recordId === null ? null : (string) $recordId;
        }
        if (Schema::hasColumn('audit_logs', 'description')) {
            $payload['description'] = $description;
        }
        if (Schema::hasColumn('audit_logs', 'user_agent')) {
            $payload['user_agent'] = substr((string) $request->userAgent(), 0, 1000);
        }

        AuditLog::create($payload);
    }

    private function sendSmsThroughGateway(string $recipient, string $message): array
    {
        return app(SmsGateway::class)->send($recipient, $message)->toTuple();
    }

    private function patientPayload(Patient $patient): array
    {
        $patient->loadMissing('barangay');

        return [
            'id' => $patient->id,
            'first_name' => $patient->first_name,
            'middle_name' => $patient->middle_name,
            'last_name' => $patient->last_name,
            'suffix' => $patient->suffix,
            'full_name' => $patient->full_name,
            'display_name' => $patient->displayName(),
            'age' => $patient->age,
            'sex' => $patient->sex,
            'address' => $patient->address,
            'address_line' => $patient->address_line,
            'residence_barangay' => $patient->residence_barangay,
            'city_municipality' => $patient->city_municipality,
            'province' => $patient->province,
            'barangay_id' => $patient->barangay_id,
            'barangay' => $patient->barangay,
            'contact_number' => $patient->contact_number,
            'email' => $patient->email,
            'sms_consent' => (bool) $patient->sms_consent,
            'created_at' => $patient->created_at,
            'updated_at' => $patient->updated_at,
        ];
    }

    private function patientListPayload(Patient $patient): array
    {
        return [
            'id' => $patient->id,
            'first_name' => $patient->first_name,
            'middle_name' => $patient->middle_name,
            'last_name' => $patient->last_name,
            'suffix' => $patient->suffix,
            'full_name' => $patient->full_name,
            'display_name' => $patient->displayName(),
            'age' => $patient->age,
            'sex' => $patient->sex,
            'residence_barangay' => $patient->residence_barangay,
            'barangay_id' => $patient->barangay_id,
            'barangay' => $patient->barangay,
            'contact_number' => $patient->contact_number,
            'created_at' => $patient->created_at?->toISOString(),
        ];
    }

    private function incidentPayload(Incident $incident): array
    {
        $incident->loadMissing(['patient', 'barangay', 'pepSchedules', 'whoCategoryConfirmer']);

        return [
            'id' => $incident->id,
            'patient_id' => $incident->patient_id,
            'patient' => $incident->patient ? $this->patientPayload($incident->patient) : null,
            'contact_number' => $incident->patient?->contact_number,
            'barangay_id' => $incident->barangay_id,
            'barangay' => $incident->barangay,
            'location_scope' => $incident->location_scope,
            'incident_date' => optional($incident->incident_date)->toDateString(),
            'first_consult_date' => optional($incident->first_consult_date)->toDateString(),
            'pep_start_date' => optional($incident->pep_start_date)->toDateString(),
            'incident_time' => $incident->incident_time,
            'animal_type' => $incident->animal_type,
            'animal_description' => $incident->animal_description,
            'bite_site' => $incident->bite_site,
            'bite_location' => $incident->bite_site,
            'who_category' => $this->displayCategory($incident->who_category),
            'exposure_contact_types' => $incident->exposure_contact_types,
            'exposure_skin_condition' => $incident->exposure_skin_condition,
            'exposure_bleeding_present' => $incident->exposure_bleeding_present,
            'exposure_transdermal' => $incident->exposure_transdermal,
            'exposure_saliva_contact_site' => $incident->exposure_saliva_contact_site,
            'exposure_direct_bat_contact' => $incident->exposure_direct_bat_contact,
            'suggested_who_category' => $incident->suggested_who_category ? $this->displayCategory($incident->suggested_who_category) : null,
            'who_category_suggestion_reason' => $incident->who_category_suggestion_reason,
            'who_category_override_reason' => $incident->who_category_override_reason,
            'who_category_confirmed_by' => $incident->who_category_confirmed_by,
            'who_category_confirmer' => $incident->whoCategoryConfirmer ? [
                'id' => $incident->whoCategoryConfirmer->id,
                'name' => $incident->whoCategoryConfirmer->name,
            ] : null,
            'who_category_confirmed_at' => $incident->who_category_confirmed_at,
            'location_lat' => $incident->location_lat,
            'location_lng' => $incident->location_lng,
            'incident_city_municipality' => $incident->incident_city_municipality,
            'incident_province' => $incident->incident_province,
            'incident_specific_location' => $incident->incident_specific_location,
            'status' => $incident->status,
            'notes' => $incident->notes,
            'sms_consent' => $this->incidentAllowsSms($incident),
            'pep_schedules' => $incident->pepSchedules->map(fn (PepSchedule $schedule) => $this->pepSchedulePayload($schedule))->values(),
            'created_at' => $incident->created_at,
            'updated_at' => $incident->updated_at,
        ];
    }

    private function incidentListPayload(Incident $incident): array
    {
        $patient = $incident->patient;

        return [
            'id' => $incident->id,
            'patient_id' => $incident->patient_id,
            'patient' => $patient ? [
                'id' => $patient->id,
                'first_name' => $patient->first_name,
                'middle_name' => $patient->middle_name,
                'last_name' => $patient->last_name,
                'suffix' => $patient->suffix,
                'full_name' => $patient->full_name,
                'display_name' => $patient->displayName(),
                'contact_number' => $patient->contact_number,
            ] : null,
            'contact_number' => $patient?->contact_number,
            'barangay_id' => $incident->barangay_id,
            'barangay' => $incident->barangay,
            'incident_date' => optional($incident->incident_date)->toDateString(),
            'animal_type' => $incident->animal_type,
            'bite_site' => $incident->bite_site,
            'bite_location' => $incident->bite_site,
            'who_category' => $this->displayCategory($incident->who_category),
            'status' => $incident->status,
            'pep_schedules_count' => (int) $incident->pep_schedules_count,
            'completed_pep_schedules_count' => (int) $incident->completed_pep_schedules_count,
        ];
    }

    private function paginationPayload(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    private function pepSchedulePayload(PepSchedule $schedule): array
    {
        $schedule->loadMissing(['incident.patient', 'incident.barangay', 'administrator', 'inventoryBatch.inventory', 'inventoryTransaction.batch']);

        $isCompleted = $schedule->administered_date || in_array($schedule->status, ['Done', 'Completed'], true);
        $inventoryBatch = $schedule->inventoryBatch;
        $inventoryTransaction = $schedule->inventoryTransaction;

        return [
            'id' => $schedule->id,
            'incident_id' => $schedule->incident_id,
            'dose_day' => $schedule->dose_day,
            'scheduled_date' => optional($schedule->scheduled_date)->toDateString(),
            'administered_date' => optional($schedule->administered_date)->toDateString(),
            'administration_route' => $schedule->administration_route,
            'vaccine_type' => $schedule->vaccine_type,
            'vaccine_lot_number' => $schedule->vaccine_lot_number,
            'administered_by' => $schedule->administered_by,
            'administrator' => $schedule->administrator,
            'status' => $schedule->status,
            'notes' => $schedule->notes,
            'inventory_transaction_id' => $inventoryTransaction?->id,
            'inventory_batch_id' => $inventoryBatch?->id,
            'inventory_batch' => $inventoryBatch ? $this->inventoryBatchPayload($inventoryBatch) : null,
            'inventory_linkage_status' => $inventoryBatch
                ? 'Recorded'
                : ($inventoryTransaction
                    ? 'Legacy inventory transaction'
                    : ($isCompleted ? 'Unavailable / not recorded' : 'Not recorded')),
            'patient' => $schedule->incident?->patient,
            'incident' => $schedule->incident ? $this->incidentSummaryPayload($schedule->incident) : null,
            'created_at' => $schedule->created_at,
            'updated_at' => $schedule->updated_at,
        ];
    }

    private function pepScheduleListPayload(PepSchedule $schedule): array
    {
        $incident = $schedule->incident;
        $patient = $incident?->patient;
        $administrator = $schedule->administrator;
        $inventoryBatch = $schedule->inventoryBatch;
        $inventoryTransaction = $schedule->inventoryTransaction;
        $isCompleted = $schedule->administered_date || in_array($schedule->status, ['Done', 'Completed'], true);

        return [
            'id' => $schedule->id,
            'incident_id' => $schedule->incident_id,
            'dose_day' => $schedule->dose_day,
            'scheduled_date' => optional($schedule->scheduled_date)->toDateString(),
            'administered_date' => optional($schedule->administered_date)->toDateString(),
            'administration_route' => $schedule->administration_route,
            'vaccine_type' => $schedule->vaccine_type,
            'vaccine_lot_number' => $schedule->vaccine_lot_number,
            'administered_by' => $schedule->administered_by,
            'administrator' => $administrator ? [
                'id' => $administrator->id,
                'name' => $administrator->name,
            ] : null,
            'status' => $schedule->status,
            'notes' => $schedule->notes,
            'inventory_transaction_id' => $inventoryTransaction?->id,
            'inventory_batch_id' => $inventoryBatch?->id,
            'inventory_linkage_status' => $inventoryBatch
                ? 'Recorded'
                : ($inventoryTransaction
                    ? 'Legacy inventory transaction'
                    : ($isCompleted ? 'Unavailable / not recorded' : 'Not recorded')),
            'patient' => $patient ? [
                'id' => $patient->id,
                'first_name' => $patient->first_name,
                'middle_name' => $patient->middle_name,
                'last_name' => $patient->last_name,
                'suffix' => $patient->suffix,
                'full_name' => $patient->full_name,
                'contact_number' => $patient->contact_number,
            ] : null,
            'incident' => $incident ? [
                'id' => $incident->id,
                'pep_start_date' => optional($incident->pep_start_date)->toDateString(),
                'who_category' => $this->displayCategory($incident->who_category),
                'barangay' => $incident->barangay ? [
                    'id' => $incident->barangay->id,
                    'name' => $incident->barangay->name,
                ] : null,
                'sms_consent' => $patient?->sms_consent === true,
            ] : null,
        ];
    }

    private function incidentSummaryPayload(Incident $incident): array
    {
        return [
            'id' => $incident->id,
            'incident_date' => optional($incident->incident_date)->toDateString(),
            'pep_start_date' => optional($incident->pep_start_date)->toDateString(),
            'who_category' => $this->displayCategory($incident->who_category),
            'status' => $incident->status,
            'barangay' => $incident->barangay,
            'sms_consent' => $this->incidentAllowsSms($incident),
        ];
    }

    private function incidentAllowsSms(Incident $incident): bool
    {
        $incident->loadMissing('patient');

        return $incident->patient?->sms_consent === true;
    }

    private function inventoryPayload(Inventory $item): array
    {
        $item->loadMissing('batches');
        $batches = $item->batches
            ->sortBy('expiry_date')
            ->map(fn (InventoryBatch $batch) => $this->inventoryBatchPayload($batch))
            ->values();
        $activeBatch = $batches->first(fn (array $batch) => $batch['quantity_remaining'] > 0 && $batch['status'] !== 'Expired');
        $catalogMatch = InventoryProductCatalog::match($item->item_name, $item->brand);

        return [
            'id' => $item->id,
            'item_name' => $item->item_name,
            'brand' => $item->brand,
            'purpose' => $catalogMatch['purpose'] ?? null,
            'catalog_key' => $catalogMatch['key'] ?? null,
            'item_type' => $catalogMatch['item_type'] ?? $item->item_type,
            'current_stock' => $item->current_stock,
            'unit' => $item->unit,
            'reorder_level' => $item->reorder_level,
            'description' => $item->description,
            'expiry_date' => optional($item->expiry_date)->toDateString(),
            'nearest_expiry_date' => optional($item->expiry_date)->toDateString(),
            'batch_number' => $activeBatch['batch_number'] ?? null,
            'lot_number' => $activeBatch['batch_number'] ?? null,
            'quantity_remaining' => $activeBatch['quantity_remaining'] ?? null,
            'batches' => $batches,
            'last_updated' => optional($item->updated_at)->toDateTimeString(),
            'created_at' => $item->created_at,
            'updated_at' => $item->updated_at,
        ];
    }

    private function inventoryBatchPayload(InventoryBatch $batch): array
    {
        $expiryDate = optional($batch->expiry_date)->toDateString();

        return [
            'id' => $batch->id,
            'inventory_id' => $batch->inventory_id,
            'batch_number' => $batch->batch_number,
            'lot_number' => $batch->batch_number,
            'quantity_received' => $batch->quantity_received,
            'quantity_remaining' => $batch->quantity_remaining,
            'expiry_date' => $expiryDate,
            'received_date' => optional($batch->received_date)->toDateString(),
            'supplier' => $batch->supplier,
            'notes' => $batch->notes,
            'status' => $this->inventoryBatchStatus($batch),
            'created_at' => $batch->created_at,
            'updated_at' => $batch->updated_at,
        ];
    }

    private function inventoryBatchStatus(InventoryBatch $batch): string
    {
        if ((int) $batch->quantity_remaining <= 0) {
            return 'Depleted';
        }

        if ($batch->expiry_date && $batch->expiry_date->isPast()) {
            return 'Expired';
        }

        if ($batch->expiry_date && $batch->expiry_date->diffInDays(today(), false) >= -60) {
            return 'Expiring Soon';
        }

        return 'Active';
    }

    private function userPayload(User $user): array
    {
        $approvalStatus = Schema::hasColumn('users', 'approval_status')
            ? ($user->approval_status ?? 'approved')
            : ($user->is_active ? 'approved' : 'pending');

        $displayName = $user->displayName();

        return [
            'id' => $user->id,
            'name' => $displayName,
            'full_name' => $displayName,
            'display_name' => $displayName,
            'first_name' => $user->first_name,
            'middle_name' => $user->middle_name,
            'last_name' => $user->last_name,
            'suffix' => $user->suffix,
            'email' => $user->email,
            'role' => $this->canonicalUserRole($user->role),
            'phone' => $user->phone,
            'is_active' => (bool) $user->is_active,
            'approval_status' => $approvalStatus,
            'approvalStatus' => $approvalStatus,
            'status' => $user->is_active ? 'Active' : 'Inactive',
            'lastLogin' => $user->last_login_at ? $user->last_login_at->format('Y-m-d H:i') : 'Never',
            'last_login_at' => $user->last_login_at,
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
        ];
    }

    private function isClinicAdmin(?User $user): bool
    {
        return $this->canonicalUserRole($user?->role) === 'clinic_admin';
    }

    private function isNurseVaccinator(?User $user): bool
    {
        return $this->canonicalUserRole($user?->role) === 'nurse_vaccinator';
    }

    private function isSystemAdminUser(User $user): bool
    {
        return $this->canonicalUserRole($user->role) === 'system_admin';
    }

    private function systemAdminUserForbiddenResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'Clinic administrators cannot manage system administrator accounts.',
        ], 403);
    }

    private function canonicalUserRole(?string $role): string
    {
        $key = str($role ?? '')
            ->trim()
            ->squish()
            ->lower()
            ->replace([' ', '-', '/'], '_')
            ->toString();

        return match ($key) {
            'admin', 'system_admin', 'system_administrator' => 'system_admin',
            'clinic_admin', 'clinic_administrator' => 'clinic_admin',
            'doctor', 'health_officer' => 'doctor',
            'nurse', 'vaccinator', 'nurse_vaccinator' => 'nurse_vaccinator',
            default => $role ?? '',
        };
    }

    private function storableUserRole(?string $role): string
    {
        $canonical = $this->canonicalUserRole($role);
        $enumFallbacks = [
            'clinic_admin' => 'Clinic Admin',
            'doctor' => 'Doctor',
            'nurse_vaccinator' => 'Nurse/Vaccinator',
        ];

        if (! array_key_exists($canonical, $enumFallbacks)) {
            return $canonical;
        }

        try {
            $column = DB::selectOne("SHOW COLUMNS FROM users WHERE Field = 'role'");
            if ($column && str_contains((string) $column->Type, "'{$canonical}'")) {
                return $canonical;
            }
        } catch (\Throwable) {
            return $canonical;
        }

        return $enumFallbacks[$canonical];
    }

    /**
     * @return array{lat: float, lng: float, source: string}|null
     */
    private function barangayMapLocation(?Barangay $barangay): ?array
    {
        if (! $barangay) {
            return null;
        }

        $fallback = DigosBarangayCoordinates::forName($barangay->name);
        if (! $fallback) {
            return null;
        }

        $latitude = $barangay->getRawOriginal('latitude');
        $longitude = $barangay->getRawOriginal('longitude');
        $databaseMatchesValidatedPoint = $this->isInsideDigosBounds($latitude, $longitude)
            && abs((float) $latitude - $fallback['lat']) < 0.00000001
            && abs((float) $longitude - $fallback['lng']) < 0.00000001;

        return $databaseMatchesValidatedPoint
            ? ['lat' => (float) $latitude, 'lng' => (float) $longitude, 'source' => 'database']
            : [...$fallback, 'source' => 'validated_fallback'];
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    private function exactIncidentMapLocation(Incident $incident): ?array
    {
        if ($incident->location_scope === 'outside_digos') {
            return null;
        }

        $incidentLatitude = $incident->getRawOriginal('location_lat');
        $incidentLongitude = $incident->getRawOriginal('location_lng');
        if ($this->isInsideDigosBounds($incidentLatitude, $incidentLongitude)) {
            return [
                'lat' => (float) $incidentLatitude,
                'lng' => (float) $incidentLongitude,
            ];
        }

        return null;
    }

    private function incidentLocationFromRequestData(array $data, mixed $barangayId): array
    {
        if ($this->isInsideDigosBounds($data['location_lat'] ?? null, $data['location_lng'] ?? null)) {
            return [
                'lat' => (float) $data['location_lat'],
                'lng' => (float) $data['location_lng'],
            ];
        }

        if ($barangayId) {
            $barangay = Barangay::find($barangayId);

            if ($barangay) {
                $location = $this->barangayMapLocation($barangay);
                if ($location) {
                    return ['lat' => $location['lat'], 'lng' => $location['lng']];
                }
            }
        }

        return ['lat' => null, 'lng' => null];
    }

    private function isInsideDigosBounds(mixed $latitude, mixed $longitude): bool
    {
        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return false;
        }

        $lat = (float) $latitude;
        $lng = (float) $longitude;

        if (! is_finite($lat) || ! is_finite($lng) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return false;
        }

        return $lat >= DigosBarangayCoordinates::BOUNDS['south']
            && $lat <= DigosBarangayCoordinates::BOUNDS['north']
            && $lng >= DigosBarangayCoordinates::BOUNDS['west']
            && $lng <= DigosBarangayCoordinates::BOUNDS['east'];
    }

    private function riskLevelForIncidentCount(int $incidentCount): string
    {
        if ($incidentCount <= 10) {
            return 'LOW RISK';
        }

        if ($incidentCount <= 20) {
            return 'MODERATE RISK';
        }

        return 'HIGH RISK';
    }

    private function heatIntensityForIncidentCount(int $incidentCount): float
    {
        if ($incidentCount <= 0) {
            return 0;
        }

        if ($incidentCount <= 10) {
            return round(max(0.25, $incidentCount / 10 * 0.45), 2);
        }

        if ($incidentCount <= 20) {
            return round(0.55 + (($incidentCount - 11) / 9 * 0.25), 2);
        }

        return 1.0;
    }

    private function normalizeWhoCategory(?string $category): string
    {
        $category = strtoupper((string) $category);

        if (str_contains($category, 'III')) {
            return 'III';
        }

        if (str_contains($category, 'II')) {
            return 'II';
        }

        return 'I';
    }

    private function displayCategory(?string $category): string
    {
        return 'Category '.$this->normalizeWhoCategory($category);
    }

    private function normalizeAnimalType(?string $type): string
    {
        return in_array($type, ['Dog', 'Cat', 'Other'], true) ? $type : 'Other';
    }

    private function normalizeIncidentStatus(?string $status): string
    {
        return in_array($status, ['Active', 'Completed', 'Missed', 'Lost to Follow-up'], true) ? $status : 'Active';
    }

    private function normalizeInventoryType(?string $type): string
    {
        return match ($type) {
            'Medication' => 'Medicine',
            'Medical Supply', 'Equipment' => 'Supply',
            'Vaccine', 'Immunoglobulin', 'Supply', 'Medicine' => $type,
            default => 'Supply',
        };
    }

    private function isEligiblePepVaccineInventory(Inventory $inventory): bool
    {
        $catalogMatch = InventoryProductCatalog::match($inventory->item_name, $inventory->brand ?? null);
        if ($catalogMatch !== null) {
            return (bool) ($catalogMatch['is_pep_vaccine'] ?? false);
        }

        return InventoryProductCatalog::isEligiblePepAntiRabiesVaccine($inventory->item_name, $inventory->brand ?? null);
    }

    private function isSelectablePepVaccineInventory(Inventory $inventory): bool
    {
        if (! $this->isEligiblePepVaccineInventory($inventory)) {
            return false;
        }

        return (int) $inventory->current_stock > 0
            || InventoryProductCatalog::match($inventory->item_name, $inventory->brand ?? null) !== null;
    }

    public function globalSearch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:100'],
        ]);

        $query = trim((string) ($validated['query'] ?? ''));
        $user = $request->user();
        $role = $this->canonicalUserRole($user?->role);

        if ($query === '') {
            return response()->json([
                'success' => true,
                'data' => [
                    'patients' => [],
                    'incidents' => [],
                    'pep_schedules' => [],
                    'inventory' => [],
                    'users' => [],
                    'navigation' => [],
                ],
            ]);
        }

        $like = '%' . $query . '%';
        $canAccessClinicalRecords = in_array($role, ['clinic_admin', 'doctor', 'nurse_vaccinator'], true);

        $patientResults = [];
        $incidentResults = [];
        $scheduleResults = [];
        $inventoryResults = [];

        if ($canAccessClinicalRecords) {
            // 1. Patients search
            $patients = Patient::query()
                ->with('barangay:id,name')
                ->where(function ($q) use ($like, $query) {
                    $q->where('full_name', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('contact_number', 'like', $like)
                        ->orWhere('residence_barangay', 'like', $like);

                    if (is_numeric($query)) {
                        $q->orWhere('id', (int) $query);
                    }
                })
                ->latest('id')
                ->limit(5)
                ->get();

            $patientResults = $patients->map(function (Patient $patient) {
                $name = $patient->full_name ?: trim($patient->first_name . ' ' . $patient->last_name);
                $barangay = $patient->residence_barangay ?: ($patient->barangay?->name ?? 'Barangay N/A');
                $details = [];
                if ($patient->age !== null) {
                    $details[] = $patient->age . ' yrs old';
                }
                if ($patient->sex) {
                    $details[] = $patient->sex;
                }
                if ($barangay) {
                    $details[] = $barangay;
                }

                return [
                    'id' => $patient->id,
                    'title' => $name ?: 'Unnamed Patient',
                    'subtitle' => implode(' • ', $details),
                    'contact' => $patient->contact_number,
                    'url' => '/patients/' . $patient->id,
                ];
            })->values();

            // 2. Bite Incidents search
            $incidents = Incident::query()
                ->with(['patient:id,full_name,first_name,last_name', 'barangay:id,name'])
                ->where(function ($q) use ($like, $query) {
                    $q->where('animal_type', 'like', $like)
                        ->orWhere('who_category', 'like', $like)
                        ->orWhere('bite_site', 'like', $like)
                        ->orWhere('incident_specific_location', 'like', $like)
                        ->orWhereHas('patient', function ($pq) use ($like) {
                            $pq->where('full_name', 'like', $like)
                                ->orWhere('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like);
                        });

                    if (is_numeric($query)) {
                        $q->orWhere('id', (int) $query);
                    }

                    if (preg_match('/(?:inc-?)?(\d+)/i', $query, $matches)) {
                        $q->orWhere('id', (int) $matches[1]);
                    }
                })
                ->latest('id')
                ->limit(5)
                ->get();

            $incidentResults = $incidents->map(function (Incident $incident) {
                $patientName = $incident->patient?->full_name
                    ?: trim(($incident->patient?->first_name ?? '') . ' ' . ($incident->patient?->last_name ?? ''));
                $caseCode = 'INC-' . str_pad((string) $incident->id, 5, '0', STR_PAD_LEFT);
                $details = [];
                if ($patientName) {
                    $details[] = 'Patient: ' . $patientName;
                }
                if ($incident->animal_type) {
                    $details[] = $incident->animal_type;
                }
                if ($incident->who_category) {
                    $details[] = $incident->who_category;
                }
                if ($incident->incident_date) {
                    $details[] = $incident->incident_date;
                }

                return [
                    'id' => $incident->id,
                    'title' => $caseCode . ($patientName ? ' (' . $patientName . ')' : ''),
                    'subtitle' => implode(' • ', $details),
                    'url' => '/incidents/' . $incident->id,
                ];
            })->values();

            // 3. PEP Schedules search
            $schedules = PepSchedule::query()
                ->with(['incident.patient:id,full_name,first_name,last_name'])
                ->where(function ($q) use ($like) {
                    $q->where('dose_day', 'like', $like)
                        ->orWhere('status', 'like', $like)
                        ->orWhere('vaccine_type', 'like', $like)
                        ->orWhereHas('incident.patient', function ($pq) use ($like) {
                            $pq->where('full_name', 'like', $like)
                                ->orWhere('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like);
                        });
                })
                ->orderBy('scheduled_date', 'asc')
                ->limit(5)
                ->get();

            $scheduleResults = $schedules->map(function (PepSchedule $sched) {
                $patient = $sched->incident?->patient;
                $patientName = $patient?->full_name
                    ?: trim(($patient?->first_name ?? '') . ' ' . ($patient?->last_name ?? ''));

                return [
                    'id' => $sched->id,
                    'title' => ($patientName ?: 'Patient') . ' — Day ' . $sched->dose_day . ' Dose',
                    'subtitle' => 'Scheduled: ' . ($sched->scheduled_date ?? 'N/A') . ' • Status: ' . ($sched->status ?? 'Pending'),
                    'url' => '/pep-schedule',
                ];
            })->values();

            // 4. Inventory search
            $inventory = Inventory::query()
                ->where(function ($q) use ($like) {
                    $q->where('item_name', 'like', $like)
                        ->orWhere('brand', 'like', $like)
                        ->orWhere('item_type', 'like', $like);
                })
                ->limit(5)
                ->get();

            $inventoryResults = $inventory->map(function (Inventory $item) {
                $stockText = $item->current_stock . ' ' . ($item->unit ?? 'units') . ' in stock';
                return [
                    'id' => $item->id,
                    'title' => $item->item_name . ($item->brand ? ' (' . $item->brand . ')' : ''),
                    'subtitle' => ($item->item_type ?? 'Supply') . ' • ' . $stockText,
                    'url' => '/inventory',
                ];
            })->values();
        }

        // 5. Users search (only if system_admin or clinic_admin; clinic_admin cannot see system_admin accounts)
        $userResults = [];
        $isUserAdmin = in_array($role, ['system_admin', 'clinic_admin'], true);
        if ($isUserAdmin) {
            $users = User::query()
                ->where(function ($q) use ($like) {
                    $q->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('role', 'like', $like);
                })
                ->get();

            if ($role === 'clinic_admin') {
                $users = $users->reject(fn (User $u) => $this->isSystemAdminUser($u));
            }

            $userResults = $users->take(5)->map(function (User $u) {
                return [
                    'id' => $u->id,
                    'title' => $u->name,
                    'subtitle' => ($u->email ?? '') . ' • Role: ' . ucwords(str_replace('_', ' ', (string) $u->role)),
                    'url' => '/users',
                ];
            })->values();
        }

        // 6. Navigation items (filtered by role permissions)
        $navigationMap = [
            ['title' => 'Dashboard', 'subtitle' => 'Operations overview, key metrics and charts', 'url' => '/dashboard', 'keywords' => 'dashboard home overview stats bite cases', 'roles' => ['system_admin', 'clinic_admin', 'doctor', 'nurse_vaccinator']],
            ['title' => 'Patient Registry', 'subtitle' => 'Search, view, and add patient profiles', 'url' => '/patients', 'keywords' => 'patient registry list records persons profiles', 'roles' => ['clinic_admin', 'doctor', 'nurse_vaccinator']],
            ['title' => 'New Patient Record', 'subtitle' => 'Register a new patient into the system', 'url' => '/patients/new', 'keywords' => 'new patient add create register', 'roles' => ['clinic_admin', 'nurse_vaccinator']],
            ['title' => 'Incident Management', 'subtitle' => 'Review logged animal bites and exposures', 'url' => '/incidents', 'keywords' => 'incidents cases animal bite management list', 'roles' => ['clinic_admin', 'doctor', 'nurse_vaccinator']],
            ['title' => 'New Incident Report', 'subtitle' => 'Log an animal bite or rabies exposure case', 'url' => '/incidents/new', 'keywords' => 'new incident report add log encode', 'roles' => ['clinic_admin', 'nurse_vaccinator']],
            ['title' => 'PEP Vaccination Schedule', 'subtitle' => 'Track Day 0, 3, 7, 14, 28 doses and completion', 'url' => '/pep-schedule', 'keywords' => 'pep schedule vaccines doses appointments vaccination immunization', 'roles' => ['clinic_admin', 'doctor', 'nurse_vaccinator']],
            ['title' => 'Inventory & Stocks', 'subtitle' => 'Track anti-rabies vials, serums, lots, and expiry', 'url' => '/inventory', 'keywords' => 'inventory stock vaccines vials medicine supplies tetanus serum', 'roles' => ['clinic_admin', 'doctor', 'nurse_vaccinator']],
            ['title' => 'GIS Heatmap & Map', 'subtitle' => 'High-risk barangays and spatial bite density', 'url' => '/gis-map', 'keywords' => 'gis map heatmap spatial geographic barangay locations', 'roles' => ['clinic_admin', 'doctor']],
            ['title' => 'Reports Generation', 'subtitle' => 'Generate and export DOH clinic summaries and CSVs', 'url' => '/reports', 'keywords' => 'reports export csv pdf summary compliance print download', 'roles' => ['clinic_admin', 'doctor']],
            ['title' => 'Notifications', 'subtitle' => 'View follow-up reminders and SMS dispatch logs', 'url' => '/notifications', 'keywords' => 'notifications alerts reminders sms messages queue', 'roles' => ['system_admin', 'clinic_admin', 'doctor', 'nurse_vaccinator']],
            ['title' => 'User Management', 'subtitle' => 'Manage clinic staff accounts, roles, and approvals', 'url' => '/users', 'keywords' => 'users accounts staff roles permissions approvals', 'roles' => ['system_admin', 'clinic_admin']],
            ['title' => 'System Settings', 'subtitle' => 'Configure clinic profile, SMS gateway, and security rules', 'url' => '/settings', 'keywords' => 'settings configuration security sms clinic', 'roles' => ['system_admin', 'clinic_admin']],
            ['title' => 'Audit Logs', 'subtitle' => 'Review system activity and security event logs', 'url' => '/audit-logs', 'keywords' => 'audit logs history security events activity', 'roles' => ['system_admin', 'clinic_admin']],
        ];

        $lowerQuery = strtolower($query);
        $navigationResults = array_values(array_map(
            fn (array $nav) => [
                'title' => $nav['title'],
                'subtitle' => $nav['subtitle'],
                'url' => $nav['url'],
                'keywords' => $nav['keywords'],
            ],
            array_filter($navigationMap, function ($nav) use ($lowerQuery, $role) {
                if (! in_array($role, $nav['roles'], true)) {
                    return false;
                }

                return str_contains(strtolower($nav['title']), $lowerQuery)
                    || str_contains(strtolower($nav['subtitle']), $lowerQuery)
                    || str_contains(strtolower($nav['keywords']), $lowerQuery);
            })
        ));

        return response()->json([
            'success' => true,
            'data' => [
                'patients' => $patientResults,
                'incidents' => $incidentResults,
                'pep_schedules' => $scheduleResults,
                'inventory' => $inventoryResults,
                'users' => $userResults,
                'navigation' => $navigationResults,
            ],
        ]);
    }

    private function normalizeTransactionType(?string $type): string
    {
        return match ($type) {
            'Used', 'Dispensed' => 'Used',
            'Restock', 'Restocked', 'Received' => 'Restocked',
            'Expired' => 'Expired',
            default => 'Adjusted',
        };
    }

    private function loginThrottleKey(string $normalizedEmail, Request $request): string
    {
        return 'auth:signin:'.sha1($normalizedEmail.'|'.($request->ip() ?? 'unknown'));
    }

    private function loginIpThrottleKey(Request $request): string
    {
        return 'auth:signin:ip:'.sha1((string) ($request->ip() ?? 'unknown'));
    }
}
