<?php

namespace Tests\Feature\Quiz;

use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\Tag;
use App\Models\User;
use App\Services\QuizService;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class QuizScoringTest extends TestCase
{
    use MakesUsers { setUp as setUpUsers; }

    protected function setUp(): void
    {
        $this->setUpUsers();
        $this->freezeSecond();
    }

    /** A published quiz with two one-mark questions; option 1 is always correct. */
    private function quiz(array $attrs = []): Quiz
    {
        $tag  = Tag::create(['name' => 'QA Test '.uniqid(), 'slug' => 'qa-'.uniqid(), 'status' => 'approved']);
        $quiz = Quiz::create([
            'tag_id' => $tag->id, 'created_by' => $this->user('super_admin')->id, 'title' => 'QA Test quiz',
            'slug' => 'qa-test-'.uniqid(), 'difficulty' => 'easy', 'time_limit_minutes' => 10,
            'passing_score' => 50, 'total_marks' => 2, 'max_attempts' => 0, 'status' => 'published', ...$attrs,
        ]);
        foreach ([1, 2] as $n) {
            $question = $quiz->questions()->create(['type' => 'mcq', 'body' => "Question $n", 'marks' => 1, 'order_column' => $n]);
            $question->options()->create(['option_text' => 'Right', 'is_correct' => true, 'order_column' => 1]);
            $question->options()->create(['option_text' => 'Wrong', 'is_correct' => false, 'order_column' => 2]);
        }

        return $quiz->load('questions.options');
    }

    private function start(User $user, Quiz $quiz): QuizAttempt
    {
        $response = $this->actingAs($user)->post("/quiz/{$quiz->id}/start");
        $attempt  = QuizAttempt::where('user_id', $user->id)->where('quiz_id', $quiz->id)->latest('id')->first();
        $response->assertRedirect("/quiz/attempt/{$attempt->id}");

        return $attempt;
    }

    private function answerCorrectly(User $user, QuizAttempt $attempt, Quiz $quiz, int $howMany)
    {
        foreach ($quiz->questions->take($howMany) as $question) {
            $response = $this->actingAs($user)->postJson("/quiz/attempt/{$attempt->id}/answer", [
                'question_id' => $question->id,
                'selected_option_id' => $question->options->firstWhere('is_correct', true)->id,
            ]);
        }

        return $response;
    }

    private function finish(User $user, QuizAttempt $attempt)
    {
        return $this->actingAs($user)->post("/quiz/attempt/{$attempt->id}/complete", ['time_taken_seconds' => 5]); // the browser's claim is ignored
    }

    public function test_retakes_never_add_more_than_the_best_attempt_is_worth(): void
    {
        $user = $this->user();
        $quiz = $this->quiz();

        foreach ([1, 2, 2, 2] as $correct) {
            $attempt = $this->start($user, $quiz);
            $this->answerCorrectly($user, $attempt, $quiz, $correct);
            $this->finish($user, $attempt)->assertRedirect("/quiz/result/{$attempt->id}");
        }

        // Best attempt: two correct answers at 10 points each.
        $this->assertSame(20, $user->fresh()->total_rank_score);
    }

    public function test_changing_an_answer_before_submitting_counts_the_last_choice(): void
    {
        $user     = $this->user();
        $quiz     = $this->quiz();
        $attempt  = $this->start($user, $quiz);
        $question = $quiz->questions->first();

        foreach ([false, true] as $correct) {
            $this->postJson("/quiz/attempt/{$attempt->id}/answer", [
                'question_id' => $question->id,
                'selected_option_id' => $question->options->firstWhere('is_correct', $correct)->id,
            ])->assertOk();
        }
        $this->finish($user, $attempt);

        $this->assertSame(10, $user->fresh()->total_rank_score);
        $this->assertSame(1, $attempt->answers()->count());
    }

    public function test_two_submissions_of_one_attempt_count_once(): void
    {
        $user    = $this->user();
        $quiz    = $this->quiz();
        $attempt = $this->start($user, $quiz);
        $this->answerCorrectly($user, $attempt, $quiz, 2);

        // Two requests that both loaded the attempt while it was still open.
        $first  = QuizAttempt::find($attempt->id);
        $second = QuizAttempt::find($attempt->id);
        app(QuizService::class)->completeAttempt($first);
        app(QuizService::class)->completeAttempt($second);

        $this->assertSame(20, $user->fresh()->total_rank_score);
        $this->assertSame(1, $user->fresh()->hasMany(\App\Models\UserNotification::class)->count());
    }

    public function test_an_answer_after_the_time_limit_is_refused(): void
    {
        $user    = $this->user();
        $quiz    = $this->quiz();
        $attempt = $this->start($user, $quiz);

        $this->travel(11)->minutes();

        $this->answerCorrectly($user, $attempt, $quiz, 1)
            ->assertStatus(422)->assertJson(['message' => 'Time is up for this quiz.']);
        $this->assertSame(0, $attempt->answers()->count());
    }

    public function test_answers_saved_in_time_still_count_when_submitted_late(): void
    {
        $user    = $this->user();
        $quiz    = $this->quiz();
        $attempt = $this->start($user, $quiz);
        $this->answerCorrectly($user, $attempt, $quiz, 2);

        $this->travel(3)->hours();
        $this->finish($user, $attempt);

        $this->assertSame(20, $user->fresh()->total_rank_score);
        $this->assertSame(600, $attempt->fresh()->time_taken_seconds);
    }

    public function test_time_taken_comes_from_the_server_clock(): void
    {
        $user    = $this->user();
        $quiz    = $this->quiz();
        $attempt = $this->start($user, $quiz);

        $this->travel(4)->minutes();
        $this->finish($user, $attempt);

        $this->assertSame(240, $attempt->fresh()->time_taken_seconds);
    }

    public function test_reopening_the_quiz_does_not_restart_the_clock(): void
    {
        $user    = $this->user();
        $quiz    = $this->quiz();
        $attempt = $this->start($user, $quiz);

        $this->travel(4)->minutes();

        $this->actingAs($user)->followingRedirects()->post("/quiz/{$quiz->id}/start")
            ->assertInertia(fn (Assert $page) => $page->where('attemptId', $attempt->id)->where('secondsLeft', 360));
    }

    public function test_an_expired_attempt_is_closed_and_uses_up_the_attempt(): void
    {
        $user    = $this->user();
        $quiz    = $this->quiz(['max_attempts' => 1]);
        $attempt = $this->start($user, $quiz);
        $this->answerCorrectly($user, $attempt, $quiz, 1);

        $this->travel(1)->hours();

        $this->actingAs($user)->post("/quiz/{$quiz->id}/start")
            ->assertRedirect("/quiz/{$quiz->slug}")->assertSessionHas('error');
        $this->assertSame('completed', $attempt->fresh()->status);
        $this->assertSame(10, $user->fresh()->total_rank_score);
    }

    public function test_a_challenge_cannot_be_started_outside_its_dates(): void
    {
        $user = $this->user();
        $ended  = $this->quiz(['is_challenge' => true, 'challenge_starts_at' => now()->subWeek(), 'challenge_ends_at' => now()->subDay()]);
        $future = $this->quiz(['is_challenge' => true, 'challenge_starts_at' => now()->addDay(), 'challenge_ends_at' => now()->addWeek()]);
        $live   = $this->quiz(['is_challenge' => true, 'challenge_starts_at' => now()->subDay(), 'challenge_ends_at' => now()->addDay()]);

        $this->actingAs($user)->post("/quiz/{$ended->id}/start")->assertSessionHas('error', 'This challenge has ended.');
        $this->actingAs($user)->post("/quiz/{$future->id}/start")->assertSessionHas('error', 'This challenge has not opened yet.');
        $this->actingAs($user)->post("/quiz/{$live->id}/start")->assertSessionMissing('error');
        $this->assertSame(1, QuizAttempt::count());

        $this->actingAs($user)->get("/quiz/{$ended->slug}")
            ->assertInertia(fn (Assert $page) => $page->where('summary.can_attempt', false)->where('summary.closed_reason', 'This challenge has ended.'));
    }

    /** Before this release no browser could submit a quiz, so old open attempts must not cost anyone their only try. */
    public function test_old_open_attempts_without_answers_are_released(): void
    {
        $user    = $this->user();
        $quiz    = $this->quiz(['max_attempts' => 1]);
        $attempt = $this->start($user, $quiz);
        $this->travel(2)->days();

        (require database_path('migrations/2026_12_23_000001_release_stale_quiz_attempts.php'))->up();

        $this->assertSame('abandoned', $attempt->fresh()->status);
        $this->assertNotSame($attempt->id, $this->start($user, $quiz)->id);
    }

    public function test_refreshing_during_a_quiz_keeps_the_answers_and_the_clock(): void
    {
        $quiz    = $this->quiz();
        $user    = $this->user();
        $attempt = $this->start($user, $quiz);
        $this->answerCorrectly($user, $attempt, $quiz, 1);
        $question = $quiz->questions->first();

        $this->travel(60)->seconds();
        $response = $this->get("/quiz/attempt/{$attempt->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Quiz/Attempt')
                ->where('secondsLeft', 540)
                ->where("savedAnswers.{$question->id}.selectedOptionId", $question->options->firstWhere('is_correct', true)->id)
                ->missing("savedAnswers.{$quiz->questions->last()->id}"));

        // The page must never say which answer is right.
        $this->assertStringNotContainsString('is_correct', $response->getContent());
        $this->assertStringNotContainsString('marks_awarded', $response->getContent());
    }

    public function test_an_attempt_page_is_private_and_leads_to_the_result_once_submitted(): void
    {
        $quiz    = $this->quiz();
        $user    = $this->user();
        $attempt = $this->start($user, $quiz);

        $this->actingAs($this->user())->get("/quiz/attempt/{$attempt->id}")->assertForbidden();

        $this->finish($user, $attempt);
        $this->actingAs($user)->get("/quiz/attempt/{$attempt->id}")->assertRedirect("/quiz/result/{$attempt->id}");
    }

    public function test_refreshing_a_quiz_that_was_withdrawn_gives_a_plain_message(): void
    {
        $user = $this->user();
        foreach ([fn ($quiz) => $quiz->update(['status' => 'draft']), fn ($quiz) => $quiz->delete()] as $withdraw) {
            $quiz    = $this->quiz();
            $attempt = $this->start($user, $quiz);
            $withdraw($quiz);

            $this->get("/quiz/attempt/{$attempt->id}")->assertRedirect('/quiz')
                ->assertSessionHas('error', 'This quiz is no longer available.');
        }
    }

    /** Coding questions are hidden while nothing can grade them, so no page may count them. */
    public function test_hidden_coding_questions_are_not_counted_on_any_page(): void
    {
        config()->set(['devrank.ai.enabled' => false, 'devrank.judge0.enabled' => false]);
        $user = $this->user();
        $quiz = $this->quiz(['total_marks' => 27]);
        $quiz->questions()->create(['type' => 'coding', 'body' => 'Hidden', 'marks' => 25, 'language' => 'php', 'order_column' => 3]);

        $this->actingAs($user)->get("/quiz/{$quiz->slug}")
            ->assertInertia(fn (Assert $p) => $p->where('quiz.questions_count', 2)->where('quiz.total_marks', 2)->missing('quiz.questions'));
        $this->get('/quiz')
            ->assertInertia(fn (Assert $p) => $p->where('quizzes.data.0.questions_count', 2)->where('quizzes.data.0.total_marks', 2));

        $attempt = $this->start($user, $quiz);
        $this->answerCorrectly($user, $attempt, $quiz, 2);
        $this->finish($user, $attempt);
        $this->get("/quiz/result/{$attempt->id}")
            ->assertInertia(fn (Assert $p) => $p->where('attempt.score', 2)->where('attempt.quiz.total_marks', 2));

        // Once coding can be graded, it counts again.
        config()->set('devrank.ai.enabled', true);
        $this->get("/quiz/{$quiz->slug}")
            ->assertInertia(fn (Assert $p) => $p->where('quiz.questions_count', 3)->where('quiz.total_marks', 27));
        // A finished attempt keeps the total it was graded against.
        $this->get("/quiz/result/{$attempt->id}")
            ->assertInertia(fn (Assert $p) => $p->where('attempt.percentage', 100)->where('attempt.quiz.total_marks', 2));
    }
}
