<?php

namespace Tests\Feature\Candidate;

use App\Models\CandidateDocument;
use App\Models\JobApplication;
use App\Models\JobListing;
use App\Models\User;
use App\Services\AccountService;
use App\Services\CandidateDocumentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class CandidateDocumentsTest extends TestCase
{
    use MakesUsers { setUp as setUpUsers; }

    protected function setUp(): void
    {
        $this->setUpUsers();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function pdf(string $text = 'QA Test'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('My CV.pdf', "%PDF-1.4\n$text\n%%EOF");
    }

    private function add(string $type, string $name, array $extra = [])
    {
        return $this->post('/candidate/documents', ['type' => $type, 'name' => $name, ...$extra]);
    }

    private function resume(User $user, string $name = 'QA résumé', string $text = 'QA Test'): CandidateDocument
    {
        $this->actingAs($user);
        $this->add('resume', $name, ['file' => $this->pdf($text)])->assertSessionHasNoErrors();

        return $user->documents()->latest('id')->firstOrFail();
    }

    private function job(?User $company = null): JobListing
    {
        return JobListing::create([
            'user_id' => ($company ?? $this->user('company', ['company_name' => 'QA Test Ltd']))->id,
            'title' => 'QA Test job', 'slug' => 'qa-test-'.uniqid(), 'description' => 'QA Test description',
            'job_type' => 'full-time', 'work_mode' => 'remote', 'status' => 'active',
            'published_at' => now(), 'expires_at' => now()->addMonth(),
        ]);
    }

    public function test_up_to_three_of_each_are_kept_privately(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        foreach (range(1, 3) as $n) {
            $this->add('resume', "Résumé $n", ['file' => $this->pdf()])->assertSessionHasNoErrors();
            $this->add('cover_letter', "Letter $n", ['body' => "Dear team $n"])->assertSessionHasNoErrors();
        }
        $this->add('resume', 'Fourth', ['file' => $this->pdf()])->assertSessionHasErrors('name');
        $this->add('cover_letter', 'Fourth', ['body' => 'x'])->assertSessionHasErrors('name');

        $this->assertSame(6, $user->documents()->count());
        $this->assertCount(3, Storage::disk('local')->allFiles());   // the refused upload left nothing behind
        $this->assertCount(0, Storage::disk('public')->allFiles());

        $this->get('/candidate/profile')->assertInertia(fn (Assert $p) => $p
            ->has('documents.resumes', 3)->has('documents.letters', 3)
            ->where('documents.letters.0.body', 'Dear team 1')->missing('documents.resumes.0.path'));
    }

    public function test_bad_uploads_and_other_roles_are_refused(): void
    {
        $this->actingAs($this->user());
        $this->add('resume', 'x')->assertSessionHasErrors('file');
        $this->add('resume', '', ['file' => $this->pdf()])->assertSessionHasErrors('name');
        // A script renamed to .pdf: the content decides, not the name.
        $this->add('resume', 'x', ['file' => new UploadedFile(__FILE__, 'cv.pdf', 'application/pdf', test: true)])->assertSessionHasErrors('file');
        $this->add('resume', 'x', ['file' => UploadedFile::fake()->create('cv.pdf', 5121, 'application/pdf')])->assertSessionHasErrors('file');
        $this->add('cover_letter', 'x')->assertSessionHasErrors('body');
        $this->add('cover_letter', 'x', ['body' => str_repeat('a', 2001)])->assertSessionHasErrors('body');
        $this->add('invoice', 'x', ['body' => 'x'])->assertSessionHasErrors('type');
        $this->assertSame(0, CandidateDocument::count());

        $this->actingAs($this->user('company'));
        $this->add('cover_letter', 'x', ['body' => 'x'])->assertForbidden();
    }

    public function test_only_the_owner_can_open_change_or_delete_a_document(): void
    {
        $owner  = $this->user();
        $resume = $this->resume($owner, 'Laravel CV');
        $this->add('cover_letter', 'Letter', ['body' => 'Before']);
        $letter = $owner->documents()->where('type', 'cover_letter')->first();

        $this->get("/candidate/documents/{$resume->id}")->assertOk()->assertDownload('laravel-cv.pdf');
        $this->put("/candidate/documents/{$letter->id}", ['name' => 'Renamed', 'body' => 'After'])->assertSessionHasNoErrors();
        $this->assertSame(['Renamed', 'After'], [$letter->fresh()->name, $letter->fresh()->body]);

        $this->actingAs($this->user());
        $this->get("/candidate/documents/{$resume->id}")->assertNotFound();
        $this->put("/candidate/documents/{$letter->id}", ['name' => 'Hacked', 'body' => 'x'])->assertNotFound();
        $this->delete("/candidate/documents/{$resume->id}")->assertNotFound();
        $this->post('/jobs/'.$this->job()->id.'/apply', ['resume_id' => $resume->id])->assertSessionHasErrors('resume_id');
        $this->assertSame(0, JobApplication::count());

        $this->actingAs($owner)->delete("/candidate/documents/{$resume->id}")->assertRedirect();
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $this->assertSame(1, $owner->documents()->count());
    }

    public function test_the_employer_keeps_the_resume_that_was_sent(): void
    {
        $user    = $this->user();
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $job     = $this->job($company);
        $resume  = $this->resume($user, 'Tailored', 'the tailored one');

        $this->get("/jobs/{$job->slug}")->assertInertia(fn (Assert $p) => $p
            ->where('documents.resumes', [['id' => $resume->id, 'name' => 'Tailored']])->has('documents.letters', 0));
        $this->post("/jobs/{$job->id}/apply", ['resume_id' => $resume->id, 'cover_letter' => 'Hello'])->assertSessionHasNoErrors();
        $this->delete("/candidate/documents/{$resume->id}"); // tidying the profile must not empty the application

        $application = JobApplication::firstOrFail();
        $this->actingAs($company)->get("/company/jobs/{$job->id}/applicants")
            ->assertInertia(fn (Assert $p) => $p->where('applicants.data.0.has_resume', true)->missing('applicants.data.0.resume_path'));
        $sent = $this->get("/company/applications/{$application->id}/resume")->assertOk()->assertDownload();
        $this->assertStringContainsString('the tailored one', $sent->streamedContent());

        $this->actingAs($this->user('company'))->get("/company/applications/{$application->id}/resume")->assertForbidden();
        $this->actingAs($this->user())->get("/company/applications/{$application->id}/resume")->assertForbidden();
    }

    public function test_an_application_without_a_resume_and_a_refused_one_leave_no_file(): void
    {
        $user    = $this->user();
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $job     = $this->job($company);

        $this->actingAs($user)->post("/jobs/{$job->id}/apply", [])->assertSessionHasNoErrors();
        $this->post("/jobs/{$job->id}/apply", ['resume' => $this->pdf()])->assertSessionHas('error') // applied already
            ->assertSessionHasErrors('apply'); // so the form keeps what was typed
        $this->assertCount(0, Storage::disk('local')->allFiles());

        $this->post('/jobs/'.$this->job($company)->id.'/apply', ['resume' => $this->pdf()])->assertSessionHasNoErrors();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertCount(0, Storage::disk('public')->allFiles());

        $this->actingAs($company)->get('/company/applications/'.JobApplication::oldest('id')->value('id').'/resume')->assertNotFound();
    }

    public function test_documents_reach_the_export_and_are_erased_with_their_files(): void
    {
        $user   = $this->user();
        $other  = $this->resume($this->user());
        $resume = $this->resume($user, 'My CV');
        $this->add('cover_letter', 'My letter', ['body' => 'Private words']);
        $this->post('/jobs/'.$this->job()->id.'/apply', ['resume_id' => $resume->id]);
        $this->assertCount(3, Storage::disk('local')->allFiles());

        $export = app(AccountService::class)->exportData($user->fresh());
        $this->assertSame(['My CV', 'My letter'], array_column($export['documents'], 'name'));
        $this->assertSame('Private words', $export['documents'][1]['body']);

        app(AccountService::class)->eraseAccount($user->fresh());
        $this->assertSame([$other->id], CandidateDocument::pluck('id')->all());
        $this->assertSame([$other->path], Storage::disk('local')->allFiles());
    }

    public function test_a_letter_that_fits_the_form_is_accepted_with_browser_line_breaks(): void
    {
        $letter = str_repeat("a\n", 1000); // 2,000 characters; a file form sends each break as two
        $this->actingAs($this->user())->post('/jobs/'.$this->job()->id.'/apply', ['cover_letter' => str_replace("\n", "\r\n", $letter)])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, JobApplication::count());
    }

    public function test_a_resume_that_could_not_be_stored_is_not_called_saved(): void
    {
        $user = $this->user();
        $file = \Mockery::mock(UploadedFile::class)->shouldReceive('store')->andReturn(false)->getMock();

        try {
            app(CandidateDocumentService::class)->add($user, 'resume', 'QA', null, $file);
            $this->fail('No error was raised.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('file', $e->errors());
        }
        $this->assertSame(0, $user->documents()->count());
    }

    public function test_a_file_that_cannot_be_deleted_is_logged(): void
    {
        $user = $this->user();
        Storage::disk('local')->put('resumes/stuck.pdf/x', 'a folder cannot be deleted as a file');
        $user->documents()->create(['type' => 'resume', 'name' => 'QA', 'path' => 'resumes/stuck.pdf']);
        Log::spy();

        app(AccountService::class)->eraseAccount($user);

        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => $context['paths'] === ['resumes/stuck.pdf']);
    }

    public function test_the_move_stops_when_a_file_cannot_be_written(): void
    {
        Storage::disk('public')->put('resumes/old.pdf', 'old');
        Storage::disk('local')->put('resumes/old.pdf/x', 'in the way');

        $this->assertThrows(fn () => (require database_path('migrations/2026_12_23_000007_move_resumes_to_private_storage.php'))->up(), \RuntimeException::class);
        $this->assertSame('old', Storage::disk('public')->get('resumes/old.pdf'));
    }

    public function test_resumes_uploaded_before_this_change_move_out_of_the_public_folder(): void
    {
        Storage::disk('public')->put('resumes/old.pdf', 'old');
        Storage::disk('public')->put('forum-images/pic.png', 'pic');

        $move = require database_path('migrations/2026_12_23_000007_move_resumes_to_private_storage.php');
        $move->up();
        $move->up(); // safe to run twice

        $this->assertSame('old', Storage::disk('local')->get('resumes/old.pdf'));
        $this->assertSame(['forum-images/pic.png'], Storage::disk('public')->allFiles());
    }
}
