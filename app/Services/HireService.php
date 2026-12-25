<?php

namespace App\Services;

use App\Models\HireOutcome;
use App\Models\JobApplication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Verified hire outcomes + salary transparency (#11).
 *
 * A hire is two-sided: the company records it (from the applicant pipeline),
 * then the candidate confirms it happened. Only verified hires count towards a
 * company's public hire record, and real offer figures only reach the public
 * salary-transparency aggregates when the candidate has explicitly opted in.
 */
class HireService
{
    public function __construct(private NotificationService $notifications) {}

    /**
     * Company records a hire for one of their applicants. Idempotent-ish: if an
     * outcome already exists for the application it is returned unchanged.
     *
     * Sets the application to the terminal `hired` stage, stamps the SLA clock
     * (a hire is a response), and notifies the candidate to confirm.
     */
    public function recordHire(JobApplication $application, array $data): HireOutcome
    {
        $application->loadMissing('jobListing');
        $job = $application->jobListing;

        return DB::transaction(function () use ($application, $job, $data) {
            $existing = HireOutcome::where('job_application_id', $application->id)->first();

            // A pending/verified outcome already exists — nothing to do.
            if ($existing && in_array($existing->status, ['pending', 'verified'], true)) {
                return $existing;
            }

            // A previously DECLINED outcome — the company is re-recording the
            // hire. Reset it to pending (with the fresh offer) rather than
            // leaving the applicant un-hireable.
            if ($existing) {
                $existing->update([
                    'role_title'           => $job->title,
                    'experience_level'     => $job->experience_level,
                    'offered_salary'       => $data['offered_salary'] ?? null,
                    'salary_currency'      => $data['salary_currency'] ?? ($job->salary_currency ?: 'INR'),
                    'salary_period'        => $data['salary_period'] ?? 'yearly',
                    'starts_on'            => $data['starts_on'] ?? null,
                    'status'               => 'pending',
                    'salary_shared'        => false,
                    'company_confirmed_at' => now(),
                    'candidate_confirmed_at' => null,
                ]);

                $updates = ['status' => 'hired'];
                if ($application->responded_at === null) {
                    $updates['responded_at'] = now();
                }
                $application->update($updates);

                $company = $job->company;
                $this->notifications->notify(
                    user:  $application->user_id,
                    type:  'hire_recorded',
                    title: 'Confirm your new role 🎉',
                    body:  Str::limit(($company->company_name ?: $company->name ?? 'A company') . ' marked you as hired for ' . $job->title . '. Confirm to verify it.', 140),
                    url:   '/hires',
                    icon:  '🎉',
                    actorId: $job->user_id,
                );

                return $existing->refresh();
            }

            $outcome = HireOutcome::create([
                'job_application_id'   => $application->id,
                'company_id'           => $job->user_id,
                'candidate_id'         => $application->user_id,
                'role_title'           => $job->title,
                'experience_level'     => $job->experience_level,
                'offered_salary'       => $data['offered_salary'] ?? null,
                'salary_currency'      => $data['salary_currency'] ?? ($job->salary_currency ?: 'INR'),
                'salary_period'        => $data['salary_period'] ?? 'yearly',
                'starts_on'            => $data['starts_on'] ?? null,
                'status'               => 'pending',
                'salary_shared'        => false,
                'company_confirmed_at' => now(),
            ]);

            // Move the application to the terminal stage and stop the SLA clock.
            $updates = ['status' => 'hired'];
            if ($application->responded_at === null) {
                $updates['responded_at'] = now();
            }
            $application->update($updates);

            $company = $job->company;
            $this->notifications->notify(
                user:  $application->user_id,
                type:  'hire_recorded',
                title: 'Confirm your new role 🎉',
                body:  Str::limit(($company->company_name ?: $company->name ?? 'A company') . ' marked you as hired for ' . $job->title . '. Confirm to verify it.', 140),
                url:   '/hires',
                icon:  '🎉',
                actorId: $job->user_id,
            );

            return $outcome;
        });
    }

    /**
     * Candidate confirms the hire happened. Optionally opts into contributing
     * their (anonymised, aggregate-only) compensation to salary transparency.
     */
    public function confirm(HireOutcome $outcome, bool $shareSalary): bool
    {
        if (! $this->answer($outcome, ['status' => 'verified', 'candidate_confirmed_at' => now(), 'salary_shared' => $shareSalary])) {
            return false;
        }

        $candidate = $outcome->candidate;
        $this->notifications->notify(
            user:  $outcome->company_id,
            type:  'hire_verified',
            title: 'Hire verified ✓',
            body:  Str::limit(($candidate->name ?? 'A candidate') . ' confirmed their hire for ' . $outcome->role_title . '.', 140),
            url:   '/company/jobs/' . $outcome->application->jobs_listing_id . '/applicants',
            icon:  '✓',
            actorId: $outcome->candidate_id,
        );

        return true;
    }

    /** The candidate answers once: only a hire that still waits changes, also when two answers arrive together. */
    private function answer(HireOutcome $outcome, array $changes): bool
    {
        $changed = HireOutcome::whereKey($outcome->id)->where('status', 'pending')->update($changes) === 1;
        $outcome->refresh();

        return $changed;
    }

    /**
     * Candidate declines: the hire did not happen. The application is returned
     * to the `offered` stage so the pipeline stays honest, and the company is
     * notified.
     */
    public function decline(HireOutcome $outcome): bool
    {
        return DB::transaction(function () use ($outcome) {
            if (! $this->answer($outcome, ['status' => 'declined', 'salary_shared' => false])) {
                return false;
            }

            // Roll the pipeline back off the terminal stage.
            $application = $outcome->application;
            if ($application && $application->status === 'hired') {
                $application->update(['status' => 'offered']);
            }

            $candidate = $outcome->candidate;
            $this->notifications->notify(
                user:  $outcome->company_id,
                type:  'hire_declined',
                title: 'Hire not confirmed',
                body:  Str::limit(($candidate->name ?? 'A candidate') . ' indicated the hire for ' . $outcome->role_title . ' did not happen.', 140),
                url:   '/company/jobs/' . $application?->jobs_listing_id . '/applicants',
                icon:  '↩️',
                actorId: $outcome->candidate_id,
            );

            return true;
        });
    }

    /**
     * Hire outcomes awaiting this candidate's confirmation, newest first.
     */
    public function pendingForCandidate(int $candidateId)
    {
        return HireOutcome::with('company:id,name,company_name,company_logo')
            ->where('candidate_id', $candidateId)
            ->where('status', 'pending')
            ->latest()
            ->get()
            ->map(fn (HireOutcome $o) => $this->presentForCandidate($o));
    }

    /**
     * Every hire outcome for a candidate (all states) for the /hires page.
     */
    public function forCandidate(int $candidateId)
    {
        return HireOutcome::with('company:id,name,company_name,company_logo')
            ->where('candidate_id', $candidateId)
            ->latest()
            ->get()
            ->map(fn (HireOutcome $o) => $this->presentForCandidate($o));
    }

    private function presentForCandidate(HireOutcome $o): array
    {
        return [
            'id'            => $o->id,
            'company'       => $o->company->company_name ?: $o->company->name ?? 'A company',
            'company_id'    => $o->company_id,
            'role_title'    => $o->role_title,
            'status'        => $o->status,
            'offered_salary'=> $o->offered_salary,
            'salary_currency' => $o->salary_currency,
            'salary_period' => $o->salary_period,
            'salary_shared' => $o->salary_shared,
            'starts_on'     => optional($o->starts_on)->toDateString(),
            'recorded_at'   => optional($o->company_confirmed_at)->diffForHumans(),
        ];
    }

    /**
     * Count of a company's verified hires — a positive, provable trust signal
     * shown on the company profile/dashboard (does not alter the penalty-based
     * trust_score formula).
     */
    public function verifiedHireCount(int $companyId): int
    {
        return HireOutcome::where('company_id', $companyId)->verified()->count();
    }

    /**
     * Public salary figures from verified hires whose candidate shares the salary.
     * Nobody's own figure may be worked out from them: one offer per person, a group
     * shows only from `hires.min_sample` people, its 25th to 75th range only from
     * `hires.range_sample`, and every figure is rounded.
     *
     * Salaries are annualised (monthly × 12). Only the currency most people were
     * paid in is shown, so currencies are never mixed.
     */
    public function salaryTransparency(): array
    {
        $min = (int) config('devrank.hires.min_sample');

        $byCurrency = HireOutcome::verified()
            ->where('salary_shared', true)
            ->whereNotNull('offered_salary')
            ->latest('id')
            ->get(['candidate_id', 'offered_salary', 'salary_currency', 'salary_period', 'experience_level', 'role_title'])
            ->unique('candidate_id')
            ->groupBy('salary_currency')
            ->sortByDesc(fn ($offers) => $offers->count());

        $currency = $byCurrency->keys()->first();
        $offers   = $byCurrency->first() ?? collect();
        $figures  = [
            'available'      => $offers->count() >= $min,
            'min_sample'     => $min,
            'range_sample'   => (int) config('devrank.hires.range_sample'),
            'shared_count'   => $offers->count(),
            'verified_count' => HireOutcome::verified()->count(),
            'currency'       => $currency,
        ];
        if (! $figures['available']) {
            return $figures;
        }

        $groups = fn (callable $key, callable $label) => $offers->groupBy($key)
            ->filter(fn ($group) => $group->count() >= $min)
            ->map(fn ($group) => $this->summary($group, $currency) + ['label' => $label($group->first())])
            ->sortByDesc('count')
            ->take(8)
            ->values();

        return $figures + [
            'overall'  => $this->summary($offers, $currency),
            'by_level' => $groups(fn ($o) => $o->experience_level ?: 'unspecified', fn ($o) => ucfirst($o->experience_level ?: 'unspecified')),
            'by_role'  => $groups(fn ($o) => Str::of($o->role_title)->lower()->trim()->toString(), fn ($o) => $o->role_title),
        ];
    }

    /** Never the lowest or highest: those are one person's salary. */
    private function summary($offers, string $currency): array
    {
        $sorted = $offers->map(fn ($o) => $o->offered_salary * ($o->salary_period === 'monthly' ? 12 : 1))->sort()->values();
        $step   = $currency === 'INR' ? 50000 : 1000;
        $figure = fn (float $q) => (int) round($this->percentile($sorted, $q) / $step) * $step;
        $range  = $sorted->count() >= (int) config('devrank.hires.range_sample');

        return [
            'count'  => $sorted->count(),
            'median' => $figure(0.50),
            'p25'    => $range ? $figure(0.25) : null,
            'p75'    => $range ? $figure(0.75) : null,
        ];
    }

    /** Linear-interpolated percentile over an already-sorted collection. */
    private function percentile($sorted, float $q): int
    {
        $pos   = $q * ($sorted->count() - 1);
        $lower = (int) floor($pos);
        $upper = (int) ceil($pos);
        $frac  = $pos - $lower;

        return (int) round($sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * $frac);
    }
}
