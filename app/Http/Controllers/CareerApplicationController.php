<?php

namespace App\Http\Controllers;

use App\Models\ApplicationTrackingEvent;
use App\Models\CareerOpening;
use App\Models\InternshipRegistration;
use App\Models\StaffRegistration;
use App\Models\ActivityLog;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CareerApplicationController extends Controller
{
    private const MAX_CV_UPLOAD_KILOBYTES = 5 * 1024;
    private const MAX_SUPPORTING_UPLOAD_KILOBYTES = 10 * 1024;
    private const MAX_TOTAL_UPLOAD_BYTES = 35 * 1024 * 1024;
    private const DISPLAY_TIMEZONE = 'Asia/Jakarta';
    private const ATTENDANCE_REASONS = [
        'Memohon Penjadwalan Ulang Wawancara',
        'Tidak Melanjutkan ke Tahap Seleksi Berikutnya',
    ];

    private const JOBS = [
        'professional-0' => ['OB', 'PT Equityworld Futures'],
        'professional-1' => ['Resepsionis', 'PT Equityworld Futures'],
        'professional-2' => ['Asisten WPB', 'PT Equityworld Futures'],
        'professional-3' => ['Driver', 'PT Equityworld Futures'],
        'professional-4' => ['Staf', 'PT Equityworld Futures'],
        'internship-0' => ['Magang Administrasi', 'PT Equityworld Futures'],
        'internship-1' => ['Magang Marketing', 'PT Equityworld Futures'],
        'internship-2' => ['Magang IT (Teknologi Informasi)', 'PT Equityworld Futures'],
        'internship-3' => ['Magang Desain Grafis & Kreatif', 'PT Equityworld Futures'],
        'internship-4' => ['Magang Operasional', 'PT Equityworld Futures'],
    ];

    public static function internshipPrograms(): array
    {
        return [
            'Sistem Informasi' => [
                ['label' => 'Business Analyst', 'job_id' => 'internship-2'],
                ['label' => 'System Analyst', 'job_id' => 'internship-2'],
                ['label' => 'Fullstack Developer', 'job_id' => 'internship-2'],
                ['label' => 'UI/UX Designer', 'job_id' => 'internship-3'],
            ],
            'Administrasi Bisnis' => [
                ['label' => 'Admin & Operasional', 'job_id' => 'internship-0'],
                ['label' => 'HR Support', 'job_id' => 'internship-4'],
                ['label' => 'Business Development', 'job_id' => 'internship-1'],
            ],
            'Manajemen' => [
                ['label' => 'Manajemen Proyek', 'job_id' => 'internship-4'],
                ['label' => 'HRD', 'job_id' => 'internship-4'],
                ['label' => 'Operasional', 'job_id' => 'internship-4'],
            ],
            'Hubungan Internasional' => [
                ['label' => 'Hubungan Masyarakat', 'job_id' => 'internship-1'],
                ['label' => 'Riset Kebijakan', 'job_id' => 'internship-0'],
                ['label' => 'Kerja Sama Lembaga', 'job_id' => 'internship-1'],
            ],
            'Ilmu Komunikasi' => [
                ['label' => 'Public Relations', 'job_id' => 'internship-1'],
                ['label' => 'Social Media', 'job_id' => 'internship-3'],
                ['label' => 'Content Creator', 'job_id' => 'internship-3'],
            ],
            'Bisnis Digital' => [
                ['label' => 'Digital Marketing', 'job_id' => 'internship-1'],
                ['label' => 'E-Commerce', 'job_id' => 'internship-1'],
                ['label' => 'Growth Analyst', 'job_id' => 'internship-2'],
            ],
            'Informatika' => [
                ['label' => 'Backend Developer', 'job_id' => 'internship-2'],
                ['label' => 'Frontend Developer', 'job_id' => 'internship-2'],
                ['label' => 'Data Analyst', 'job_id' => 'internship-2'],
            ],
            'Akuntansi' => [
                ['label' => 'Staff Akuntansi', 'job_id' => 'internship-0'],
                ['label' => 'Pajak', 'job_id' => 'internship-0'],
                ['label' => 'Audit Internal', 'job_id' => 'internship-0'],
            ],
            'Pemasaran' => [
                ['label' => 'Marketing Communication', 'job_id' => 'internship-1'],
                ['label' => 'Sales & Partnership', 'job_id' => 'internship-1'],
                ['label' => 'Brand Strategy', 'job_id' => 'internship-3'],
            ],
        ];
    }

    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $applications = $user ? $this->applicationsForEmail($user->email) : collect();

        if ($user && $this->completedInternshipApplications($user->email)->isNotEmpty()) {
            return redirect()->route('karir.documents');
        }

        $downloadableDocuments = $this->downloadableDocumentsFor($applications);

        $careerOpenings = CareerOpening::query()->orderBy('title')->get();
        $applicantCounts = $this->applicationCountsByJob();
        $professionalOpenings = $careerOpenings
            ->where('type', 'professional')
            ->map(fn (CareerOpening $opening): array => $this->publicOpeningData($opening, $applicantCounts))
            ->values()
            ->all();
        $internshipOpenings = $careerOpenings
            ->where('type', 'internship')
            ->map(fn (CareerOpening $opening): array => $this->publicOpeningData($opening, $applicantCounts))
            ->values()
            ->all();
        $internshipPrograms = collect($internshipOpenings)
            ->groupBy('major')
            ->map(fn (Collection $fields): array => $fields->map(fn (array $field): array => [
                'label' => $field['title'],
                'job_id' => $field['job_id'],
                'status' => $field['status'],
            ])->values()->all())
            ->all();
        $professionalCategories = collect($professionalOpenings)
            ->unique('category')
            ->map(fn (array $opening): array => ['value' => $opening['category'], 'label' => $opening['title']])
            ->values()
            ->all();
        $internshipFields = collect($internshipOpenings)
            ->unique('category')
            ->map(fn (array $opening): array => ['value' => $opening['category'], 'label' => $opening['title']])
            ->values()
            ->all();
        $allCareerCategories = collect($professionalCategories)->merge($internshipFields)
            ->unique('value')->values()->all();
        $professionalCount = count($professionalOpenings);
        $internshipCount = count($internshipOpenings);
        $trackingEvents = $this->trackingEventsFor($applications);

        return view('user.karir', compact(
            'applications',
            'downloadableDocuments',
            'internshipPrograms',
            'professionalOpenings',
            'internshipOpenings',
            'professionalCategories',
            'internshipFields',
            'allCareerCategories',
            'professionalCount',
            'internshipCount',
            'applicantCounts',
            'trackingEvents'
        ));
    }

    private function publicOpeningData(CareerOpening $opening, array $applicantCounts): array
    {
        return [
            'job_id' => $opening->opening_key,
            'type' => $opening->type,
            'title' => $opening->title,
            'category' => $opening->category ?: Str::slug($opening->title),
            'major' => $opening->major,
            'company' => 'PT Equityworld Futures',
            'location' => $opening->location,
            'work_system' => $opening->work_system,
            'education' => $opening->education,
            'qualifications' => $opening->qualifications,
            'description' => $opening->description,
            'benefits' => $opening->benefits,
            'duration' => $opening->duration,
            'status' => $opening->status,
            'applicants' => (int) ($applicantCounts[$opening->opening_key] ?? 0),
        ];
    }

    public function documents(Request $request): View|RedirectResponse
    {
        $applications = $this->completedInternshipApplications($request->user()->email);
        if ($applications->isEmpty()) {
            return redirect()->route('karir');
        }

        $downloadableDocuments = $this->downloadableDocumentsFor($applications);

        $careerOpenings = CareerOpening::query()->orderBy('title')->get();
        $applicantCounts = $this->applicationCountsByJob();
        $professionalOpenings = $careerOpenings
            ->where('type', 'professional')
            ->map(fn (CareerOpening $opening): array => $this->publicOpeningData($opening, $applicantCounts))
            ->values()
            ->all();
        $internshipOpenings = $careerOpenings
            ->where('type', 'internship')
            ->map(fn (CareerOpening $opening): array => $this->publicOpeningData($opening, $applicantCounts))
            ->values()
            ->all();
        $internshipPrograms = collect($internshipOpenings)
            ->groupBy('major')
            ->map(fn (Collection $fields): array => $fields->map(fn (array $field): array => [
                'label' => $field['title'],
                'job_id' => $field['job_id'],
                'status' => $field['status'],
            ])->values()->all())
            ->all();
        $professionalCategories = collect($professionalOpenings)
            ->unique('category')
            ->map(fn (array $opening): array => ['value' => $opening['category'], 'label' => $opening['title']])
            ->values()
            ->all();
        $internshipFields = collect($internshipOpenings)
            ->unique('category')
            ->map(fn (array $opening): array => ['value' => $opening['category'], 'label' => $opening['title']])
            ->values()
            ->all();
        $allCareerCategories = collect($professionalCategories)->merge($internshipFields)
            ->unique('value')->values()->all();
        $professionalCount = count($professionalOpenings);
        $internshipCount = count($internshipOpenings);
        $trackingEvents = $this->trackingEventsFor($applications);

        return view('user.karir', compact(
            'applications',
            'downloadableDocuments',
            'internshipPrograms',
            'professionalOpenings',
            'internshipOpenings',
            'professionalCategories',
            'internshipFields',
            'allCareerCategories',
            'professionalCount',
            'internshipCount',
            'applicantCounts',
            'trackingEvents'
        ));
    }

    public function applicantCounts(): JsonResponse
    {
        return response()
            ->json(['counts' => $this->applicationCountsByJob()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function trackingUpdates(Request $request): JsonResponse
    {
        $applications = $this->applicationsForEmail($request->user()->email);

        return response()
            ->json([
                'csrf_token' => csrf_token(),
                'applications' => $applications
                    ->map(fn ($application): array => $this->trackingPayload($application, $this->applicationType($application)))
                    ->values(),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function confirmInterviewAttendance(Request $request, string $type, int $application): JsonResponse
    {
        abort_unless(in_array($type, ['staff', 'internship'], true), 404);
        $validated = $request->validate([
            'attendance' => ['required', 'in:hadir,tidak_hadir'],
            'attendance_reason' => [
                'required_if:attendance,tidak_hadir',
                'nullable',
                Rule::in(self::ATTENDANCE_REASONS),
            ],
        ]);
        $model = ($type === 'internship' ? InternshipRegistration::query() : StaffRegistration::query())
            ->where('email', $request->user()->email)
            ->findOrFail($application);

        abort_unless($model->interview_at !== null, 409, 'Jadwal wawancara belum tersedia.');

        $attendanceReason = $validated['attendance'] === 'tidak_hadir'
            ? $validated['attendance_reason']
            : null;

        DB::transaction(function () use ($model, $validated, $attendanceReason, $request, $type): void {
            $model->interview_attendance = $validated['attendance'];
            $model->interview_attendance_reason = $attendanceReason;
            $model->interview_confirmed_at = now();
            $model->save();

            ApplicationTrackingEvent::query()->create([
                'application_type' => $type,
                'application_id' => $model->getKey(),
                'event_type' => 'attendance_confirmed',
                'attendance' => $validated['attendance'],
                'attendance_reason' => $attendanceReason,
                'actor_id' => $request->user()->getKey(),
            ]);
        });

        $model->refresh();

        return response()
            ->json($this->trackingPayload($model, $type))
            ->header('Cache-Control', 'no-store, private');
    }

    private function applicationCountsByJob(): array
    {
        $jobIds = array_unique(array_merge(
            array_keys(self::JOBS),
            CareerOpening::query()->pluck('opening_key')->all()
        ));
        $counts = array_fill_keys($jobIds, 0);
        $professionalJobIds = array_filter($jobIds, fn (string $jobId): bool => ! str_starts_with($jobId, 'internship-'));
        $internshipJobIds = array_filter($jobIds, fn (string $jobId): bool => str_starts_with($jobId, 'internship-'));

        foreach ([
            ['staff_registrations', $professionalJobIds],
            ['internship_registrations', $internshipJobIds],
        ] as [$table, $jobIds]) {
            $totals = DB::table($table)
                ->whereIn('job_id', $jobIds)
                ->where(function ($query): void {
                    $query->whereNull('status')
                        ->orWhereRaw('LOWER(status) NOT IN (?, ?)', ['accepted', 'completed']);
                })
                ->select('job_id')
                ->selectRaw('COUNT(DISTINCT LOWER(email)) AS applicant_count')
                ->groupBy('job_id')
                ->get();

            foreach ($totals as $total) {
                $counts[$total->job_id] = (int) $total->applicant_count;
            }
        }

        return $counts;
    }

    private function trackingEventsFor(Collection $applications): array
    {
        $events = [];
        foreach ($applications as $application) {
            $type = $this->applicationType($application);
            $events[$type.':'.$application->getKey()] = ApplicationTrackingEvent::query()
                ->where('application_type', $type)
                ->where('application_id', $application->getKey())
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();
        }

        return $events;
    }

    private function applicationType(StaffRegistration|InternshipRegistration $application): string
    {
        return $application instanceof InternshipRegistration ? 'internship' : 'staff';
    }

    private function trackingPayload(StaffRegistration|InternshipRegistration $application, string $type): array
    {
        $events = ApplicationTrackingEvent::query()
            ->where('application_type', $type)
            ->where('application_id', $application->getKey())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return [
            'id' => (int) $application->getKey(),
            'type' => $type,
            'status' => (string) ($application->status ?: 'pending'),
            'created_at' => $application->created_at?->toIso8601String(),
            'updated_at' => $application->updated_at?->toIso8601String(),
            'interview_at' => $application->interview_at?->toIso8601String(),
            'interview_at_local' => $application->interview_at?->timezone(self::DISPLAY_TIMEZONE)->format('Y-m-d\TH:i'),
            'interview_information' => $application->interview_information,
            'interview_attendance' => $application->interview_attendance,
            'interview_attendance_reason' => $application->interview_attendance_reason,
            'interview_confirmed_at' => $application->interview_confirmed_at?->toIso8601String(),
            'events' => $events->map(fn (ApplicationTrackingEvent $event): array => [
                'event_type' => $event->event_type,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'interview_at' => $event->interview_at?->toIso8601String(),
                'interview_information' => $event->interview_information,
                'attendance' => $event->attendance,
                'attendance_reason' => $event->attendance_reason,
                'created_at' => $event->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function refreshApplicationSession(Request $request): Response
    {
        $request->session()->put('_career_application_activity', now()->timestamp);

        return response()
            ->json(['csrf_token' => csrf_token()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function downloadInternshipDocument(Request $request, int $applicationId, string $document): StreamedResponse|View
    {
        abort_unless(in_array($document, ['certificate', 'loa'], true), 404);

        $application = InternshipRegistration::query()
            ->whereKey($applicationId)
            ->where('email', $request->user()->email)
            ->firstOrFail();

        $isCertificate = $document === 'certificate';
        abort_unless(
            $isCertificate
                ? $application->isProgramCompleted()
                : in_array($application->status, ['accepted', 'completed'], true),
            404
        );
        if (
            $isCertificate
            && is_array($application->certificate_details)
            && $application->certificate_details !== []
        ) {
            return view('documents.certificate', [
                'details' => $application->certificate_details,
                'backUrl' => route('karir.documents'),
            ]);
        }
        $path = $isCertificate ? $application->certificate_path : $application->loa_path;
        abort_unless($this->issuedPdfExists($path, $application->reference), 404);

        $filename = $isCertificate ? 'Sertifikat-Magang.pdf' : 'Letter-of-Acceptance-LOA.pdf';

        return Storage::disk('private')->download($path, $filename, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function showInternshipLoa(Request $request, int $applicationId): View
    {
        $application = InternshipRegistration::query()
            ->whereKey($applicationId)
            ->where('email', $request->user()->email)
            ->firstOrFail();

        abort_unless(
            in_array($application->status, ['accepted', 'completed'], true)
                && is_array($application->loa_details)
                && $application->loa_details !== [],
            404
        );

        return view('documents.loa', [
            'details' => $application->loa_details,
            'backUrl' => route('karir'),
        ]);
    }

    public static function announcementOpenings(): array
    {
        $openings = CareerOpening::query()
            ->where('status', 'open')
            ->orderBy('id')
            ->get();

        return [
            'professional' => $openings->where('type', 'professional')->pluck('title')->values()->all(),
            'internship' => $openings->where('type', 'internship')->pluck('major')->filter()->unique()->values()->all(),
        ];
    }

    public function store(Request $request, ?string $selectedJobId = null): RedirectResponse
    {
        $user = $request->user();
        if ($this->hasApplicationForEmail($user->email)) {
            return redirect()
                ->route('karir')
                ->with('application_already_submitted', true);
        }

        $jobId = $request->input('job_id');
        if ((! is_string($jobId) || ! array_key_exists($jobId, self::JOBS))
            && ! CareerOpening::query()->where('opening_key', $jobId)->exists()) {
            $fallbackJobId = $selectedJobId ?? $request->query('selected_job_id');
            if (is_string($fallbackJobId) && (
                array_key_exists($fallbackJobId, self::JOBS)
                || CareerOpening::query()->where('opening_key', $fallbackJobId)->exists()
            )) {
                $request->merge(['job_id' => $fallbackJobId]);
                $jobId = $fallbackJobId;
            }
        }
        $opening = is_string($jobId)
            ? CareerOpening::query()->where('opening_key', $jobId)->first()
            : null;
        $isInternship = $opening
            ? $opening->type === 'internship'
            : (is_string($jobId) && str_starts_with($jobId, 'internship-'));
        $validator = Validator::make($request->all(), [
            'job_id' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, \Closure $fail) use ($opening): void {
                if ($opening && $opening->status !== 'open') {
                    $fail('Lowongan ini sudah ditutup dan tidak menerima pendaftaran.');
                } elseif (! $opening && (! is_string($value) || ! array_key_exists($value, self::JOBS))) {
                    $fail('Pilih lowongan yang tersedia.');
                }
            }],
            'full_name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'phone' => ['required', 'string', 'max:40'],
            'location' => ['required', 'string', 'max:150'],
            'date_of_birth' => ['required', 'date', 'before:today'],
            'gender' => ['nullable', 'in:perempuan,laki-laki'],
            'headline' => ['nullable', 'string', 'max:180'],
            'expected_salary' => ['nullable', 'string', 'max:40'],
            'availability' => ['nullable', 'string', 'max:100'],
            'portfolio_url' => ['nullable', 'url', 'max:255'],
            'summary' => ['nullable', 'string', 'max:3000'],
            'experiences' => ['nullable', 'array', 'max:5'],
            'experiences.*.type' => ['nullable', 'in:Pengalaman magang/PKL,Organisasi,Kepanitiaan,Freelance,Projek akademik,Lainnya'],
            'experiences.*.company' => ['nullable', 'string', 'max:150'],
            'experiences.*.position' => ['nullable', 'string', 'max:150'],
            'experiences.*.period' => ['nullable', 'string', 'max:100'],
            'experiences.*.start_period' => ['nullable', 'date_format:Y-m'],
            'experiences.*.end_period' => ['nullable', 'date_format:Y-m'],
            'experiences.*.currently_working' => ['nullable', 'boolean'],
            'experiences.*.description' => ['nullable', 'string', 'max:1000'],
            'education' => $isInternship ? ['required', 'array', 'min:1', 'max:5'] : ['nullable', 'array', 'max:5'],
            'education.*.level' => $isInternship
                ? ['required', 'in:SMA,SMK,D1,D2,D3,D4,S1,S2,Lainnya']
                : ['nullable', 'in:SMA,SMK,D1,D2,D3,D4,S1,S2,Lainnya'],
            'education.*.institution' => $isInternship ? ['required', 'string', 'max:180'] : ['nullable', 'string', 'max:180'],
            'education.*.major' => $isInternship ? ['required', 'string', 'max:150'] : ['nullable', 'string', 'max:150'],
            'education.*.status' => $isInternship ? ['required', 'in:Sedang berlangsung,Sudah lulus'] : ['nullable', 'in:Sedang berlangsung,Sudah lulus'],
            'education.*.start_year' => $isInternship ? ['required', 'integer', 'min:1950', 'max:'.(now()->year + 1)] : ['nullable', 'integer', 'min:1950', 'max:'.(now()->year + 1)],
            'education.*.completion_year' => $isInternship ? ['required', 'integer', 'min:1950', 'max:'.(now()->year + 10)] : ['nullable', 'integer', 'min:1950', 'max:'.(now()->year + 10)],
            'education.*.year' => ['nullable', 'string', 'max:20'],
            'education.*.gpa' => ['nullable', 'numeric', 'min:0', 'max:4'],
            'registration_type' => $isInternship
                ? ['required', 'in:Magang / Internship,Praktik Kerja Lapangan (PKL)']
                : ['nullable', 'in:Magang / Internship,Praktik Kerja Lapangan (PKL)'],
            'internship_major' => $isInternship ? ['required', 'string', 'max:150'] : ['nullable', 'string', 'max:150'],
            'target_position' => $isInternship ? ['required', 'string', 'max:180'] : ['nullable', 'string', 'max:180'],
            'internship_start_period' => $isInternship ? ['required', 'date_format:Y-m-d'] : ['nullable', 'date_format:Y-m-d'],
            'internship_end_period' => $isInternship ? ['required', 'date_format:Y-m-d'] : ['nullable', 'date_format:Y-m-d'],
            'skills' => ['nullable', 'string', 'max:1000'],
            'cv' => $isInternship
                ? ['required', 'file', 'mimes:pdf', 'max:'.self::MAX_CV_UPLOAD_KILOBYTES]
                : ['required', 'file', 'mimes:pdf,doc,docx', 'max:'.self::MAX_CV_UPLOAD_KILOBYTES],
            'documents' => ['nullable', 'array', 'max:5'],
            'documents.transcript' => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:'.self::MAX_SUPPORTING_UPLOAD_KILOBYTES],
            'documents.cover_letter' => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:'.self::MAX_SUPPORTING_UPLOAD_KILOBYTES],
            'documents.portfolio' => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:'.self::MAX_SUPPORTING_UPLOAD_KILOBYTES],
            'documents.diploma' => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:'.self::MAX_SUPPORTING_UPLOAD_KILOBYTES],
            'documents.ktp' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.self::MAX_SUPPORTING_UPLOAD_KILOBYTES],
            'documents.*' => ['file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:'.self::MAX_SUPPORTING_UPLOAD_KILOBYTES],
            'privacy_consent' => ['accepted'],
        ], [
            'cv.max' => 'Ukuran berkas CV melebihi batas maksimum 5 MB.',
            'documents.*.max' => 'Ukuran berkas pendukung melebihi batas maksimum 10 MB.',
        ]);
        $validator->after(function ($validator) use ($request, $isInternship, $jobId, $opening): void {
            $start = $request->input('internship_start_period');
            $end = $request->input('internship_end_period');

            $uploads = array_merge(
                [$request->file('cv')],
                array_values((array) $request->file('documents', []))
            );
            $totalUploadBytes = collect($uploads)
                ->filter(fn ($file): bool => $file instanceof UploadedFile && $file->isValid())
                ->sum(fn (UploadedFile $file): int => (int) $file->getSize());
            if ($totalUploadBytes > self::MAX_TOTAL_UPLOAD_BYTES) {
                $validator->errors()->add(
                    'documents',
                    'Ukuran gabungan CV dan dokumen pendukung tidak boleh melebihi 35 MB.'
                );
            }

            if ($isInternship && is_string($start) && is_string($end) && $end < $start) {
                $validator->errors()->add('internship_end_period', 'Periode selesai harus sama atau setelah periode awal.');
            }

            if ($isInternship) {
                $selectedMajor = $request->input('internship_major');
                $selectedField = $request->input('target_position');
                $validField = $opening
                    ? (
                        $opening->type === 'internship'
                        && $opening->major === $selectedMajor
                        && $opening->title === $selectedField
                        ? $opening
                        : null
                    )
                    : collect(is_string($selectedMajor) ? (self::internshipPrograms()[$selectedMajor] ?? []) : [])
                        ->first(fn (array $field): bool => is_string($selectedField)
                            && $field['label'] === $selectedField
                            && $field['job_id'] === $jobId);

                if ($validField === null) {
                    $validator->errors()->add('target_position', 'Pilih jurusan dan bidang magang yang tersedia.');
                }
            }
        });
        if ($validator->fails()) {
            $candidateJobId = $request->input('job_id');
            $jobId = is_string($candidateJobId) && (
                array_key_exists($candidateJobId, self::JOBS)
                || CareerOpening::query()->where('opening_key', $candidateJobId)->exists()
            ) ? $candidateJobId : 'professional-0';
            $applicationFragment = '#apply/'.$jobId;
            if ($isInternship && filled($request->input('internship_major')) && filled($request->input('target_position'))) {
                $applicationFragment .= '?'.http_build_query([
                    'major' => $request->input('internship_major'),
                    'field' => $request->input('target_position'),
                ]);
            }

            return redirect()
                ->to(route('karir').$applicationFragment)
                ->withErrors($validator)
                ->withInput();
        }
        $validated = $validator->validated();

        $validated['email'] = $user->email;
        $jobTitle = $opening?->title ?? self::JOBS[$validated['job_id']][0];
        $company = 'PT Equityworld Futures';
        if ($isInternship) {
            $jobTitle = $validated['target_position'];
        }
        $reference = 'EWF-APP-'.Str::upper(Str::random(10));
        $storedPaths = [];

        try {
            $application = $this->withEmailLock($validated['email'], function () use (
                $request,
                $validated,
                $user,
                $jobTitle,
                $company,
                $reference,
                $isInternship,
                &$storedPaths
            ): StaffRegistration|InternshipRegistration|null {
                if ($this->hasApplicationForEmail($validated['email'])) {
                    return null;
                }

                return DB::transaction(function () use (
                    $request,
                    $validated,
                    $user,
                    $jobTitle,
                    $company,
                    $reference,
                    $isInternship,
                    &$storedPaths
                ): StaffRegistration|InternshipRegistration {
                    $education = $this->filledRows($validated['education'] ?? [], 'institution', 'major');
                    $experiences = $this->filledRows($validated['experiences'] ?? [], 'company', 'position', 'institution');
                    $firstEducation = $education[0] ?? [];
                    $databaseUserId = $user->exists
                        && DB::table('users')->where('id', $user->getKey())->exists()
                        ? $user->getKey()
                        : null;
                    $attributes = [
                        'applicant_id' => $databaseUserId,
                        'reviewed_by' => null,
                        'full_name' => $validated['full_name'],
                        'email' => $validated['email'],
                        'birth_date' => $validated['date_of_birth'],
                        'date_of_birth' => $validated['date_of_birth'],
                        'gender' => $validated['gender'] ?? null,
                        'address' => $validated['location'],
                        'location' => $validated['location'],
                        'phone' => $validated['phone'],
                        'education' => $firstEducation['institution'] ?? null,
                        'position' => $isInternship ? $validated['target_position'] : $jobTitle,
                        'document_path' => 'pending',
                        'status' => 'pending',
                        'reference' => $reference,
                        'job_id' => $validated['job_id'],
                        'job_title' => $jobTitle,
                        'company' => $company,
                        'headline' => $validated['headline'] ?? ($isInternship ? 'Pelamar magang' : ''),
                        'expected_salary' => $validated['expected_salary'] ?? null,
                        'availability' => $validated['availability'] ?? null,
                        'portfolio_url' => $validated['portfolio_url'] ?? null,
                        'summary' => $validated['summary'] ?? ($isInternship
                            ? sprintf('%s untuk jurusan %s pada bidang %s, periode %s sampai %s.',
                                $validated['registration_type'],
                                $validated['internship_major'],
                                $validated['target_position'],
                                $validated['internship_start_period'],
                                $validated['internship_end_period'])
                            : ''),
                        'privacy_consent_at' => now(),
                        'experiences' => $experiences,
                        'education_details' => $education,
                        'skills' => array_values(array_filter(array_map('trim', explode(',', $validated['skills'] ?? '')))),
                        'cv_path' => 'pending',
                        'documents' => [],
                    ];

                    if ($isInternship) {
                        $attributes['university'] = $firstEducation['institution'];
                        $attributes['major'] = $firstEducation['major'];
                        $attributes['semester'] = null;
                        $attributes['start_date'] = $validated['internship_start_period'];
                        $attributes['end_date'] = $validated['internship_end_period'];
                        $attributes['registration_type'] = $validated['registration_type'];
                        $attributes['internship_major'] = $validated['internship_major'];
                        $attributes['target_position'] = $validated['target_position'];
                        $application = InternshipRegistration::create($attributes);
                    } else {
                        $application = StaffRegistration::create($attributes);
                    }

                    $cvPath = $request->file('cv')->store('career-applications/'.$reference.'/cv', 'private');
                    if (! $cvPath) {
                        throw new RuntimeException('CV could not be stored.');
                    }
                    $storedPaths[] = $cvPath;

                    $documentPaths = [];
                    foreach ($request->file('documents', []) as $documentType => $document) {
                        if ($document === null) {
                            continue;
                        }
                        $path = $document->store('career-applications/'.$reference.'/documents', 'private');
                        if (! $path) {
                            throw new RuntimeException('An application document could not be stored.');
                        }
                        $storedPaths[] = $path;
                        $documentPaths[$documentType] = $path;
                    }

                    $application->update([
                        'cv_path' => $cvPath,
                        'document_path' => $cvPath,
                        'documents' => $documentPaths,
                    ]);

                    $submittedEvent = new ApplicationTrackingEvent([
                        'application_type' => $isInternship ? 'internship' : 'staff',
                        'application_id' => $application->getKey(),
                        'event_type' => 'application_submitted',
                        'to_status' => 'pending',
                        'actor_id' => $databaseUserId,
                    ]);
                    $submittedEvent->created_at = $application->created_at;
                    $submittedEvent->updated_at = $application->created_at;
                    $submittedEvent->save();

                    return $application;
                });
            });

            if ($application === null) {
                return redirect()
                    ->route('karir')
                    ->with('application_already_submitted', true);
            }
        } catch (QueryException $exception) {
            if ($storedPaths !== []) {
                Storage::disk('private')->delete($storedPaths);
            }

            if (($exception->errorInfo[1] ?? null) === 1062) {
                return redirect()
                    ->route('karir')
                    ->with('application_already_submitted', true);
            }

            throw $exception;
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::disk('private')->delete($storedPaths);
            }

            throw $exception;
        }

        ActivityLog::create([
            'user_id' => $request->user()->getKey(),
            'activity' => 'Mengirim lamaran untuk posisi '.$application->job_title.'.',
            'ip_address' => $request->ip(),
        ]);

        return redirect()
            ->route('karir')
            ->with('application_submitted', true)
            ->with('application_reference', $application->reference);
    }

    private function filledRows(array $rows, string ...$requiredFields): array
    {
        return array_values(array_filter($rows, function ($row) use ($requiredFields): bool {
            if (! is_array($row)) {
                return false;
            }

            foreach ($requiredFields as $field) {
                if (filled($row[$field] ?? null)) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function applicationsForEmail(string $email): Collection
    {
        return StaffRegistration::query()
            ->where('email', $email)
            ->get()
            ->concat(InternshipRegistration::query()->where('email', $email)->get())
            ->sortByDesc('created_at')
            ->values();
    }

    private function completedInternshipApplications(string $email): Collection
    {
        return $this->applicationsForEmail($email)
            ->filter(fn ($application) => $application instanceof InternshipRegistration && $application->isProgramCompleted())
            ->values();
    }

    private function downloadableDocumentsFor(Collection $applications): array
    {
        $downloadableDocuments = [];

        foreach ($applications as $application) {
            if ($application instanceof InternshipRegistration) {
                $downloadableDocuments[$application->getKey()] = [
                    'certificate' => $application->isProgramCompleted()
                        && ((is_array($application->certificate_details) && $application->certificate_details !== [])
                            || $this->issuedPdfExists($application->certificate_path, $application->reference)),
                    'loa' => in_array($application->status, ['accepted', 'completed'], true)
                        && ((is_array($application->loa_details) && $application->loa_details !== [])
                            || $this->issuedPdfExists($application->loa_path, $application->reference)),
                ];
            }
        }

        return $downloadableDocuments;
    }

    private function issuedPdfExists(?string $path, string $reference): bool
    {
        $issuedDirectory = 'career-applications/'.$reference.'/issued/';

        return is_string($path)
            && dirname($path) === rtrim($issuedDirectory, '/')
            && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf'
            && Storage::disk('private')->exists($path);
    }

    private function hasApplicationForEmail(string $email): bool
    {
        return StaffRegistration::query()->where('email', $email)->exists()
            || InternshipRegistration::query()->where('email', $email)->exists();
    }

    private function withEmailLock(string $email, callable $callback): mixed
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            return $callback();
        }

        $lockName = 'ewf-career-'.substr(hash('sha256', mb_strtolower($email)), 0, 48);
        $lock = $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lockName]);
        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException('Could not lock this applicant email for submission.');
        }

        try {
            return $callback();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }
    }
}
