<?php

namespace App\Http\Controllers;

use App\Models\Reply;
use App\Models\Topic;
use App\Services\ForumImageService;
use App\Services\ForumService;
use App\Services\HtmlSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ForumController extends Controller
{
    public function __construct(private ForumService $forumService) {}

    // ── Public: forum listing ────────────────────────────────────
    public function index(Request $request)
    {
        // Anything the page never sends (a list where one word is expected) is ignored.
        $text    = fn (string $key) => is_string($request->query($key)) ? $request->query($key) : '';
        $filters = array_values(array_filter((array) $request->query('filters', []), 'is_string'));
        $category = $this->forumService->categoryId($text('category'));

        return Inertia::render('Forum/Index', [
            'topics'           => $this->forumService->getTopics($text('search'), $category, $filters, $text('tag')),
            'categories'       => $this->forumService->getCategories(),
            'topContributors'  => $this->forumService->getTopContributors(),
            'trendingTags'     => $this->forumService->getTrendingTags(),
            'filters'          => [
                'search'   => $text('search'),
                'category' => $category ?: $text('category'),
                'filters'  => $filters,
                'tag'      => $text('tag'),
            ],
        ]);
    }

    // ── Public: topic detail ─────────────────────────────────────
    public function show(Request $request, string $slug)
    {
        $topic   = $this->forumService->getTopic($slug, (bool) $request->user()?->hasAnyRole(['super_admin', 'sub_admin']));
        $replies = $this->forumService->getReplies($topic->id, $request->user()?->id);

        // The last answer of a page was deleted, or the page never existed.
        if ($replies->isEmpty() && $replies->currentPage() > 1) {
            return redirect()->route('forum.show', $slug);
        }

        Topic::whereKey($topic->id)->increment('views_count');

        return Inertia::render('Forum/Topic', [
            'topic'     => $topic,
            'replies'   => $replies,
            'canDelete' => $topic->user_id === $request->user()?->id && $this->forumService->canDeleteTopic($topic),
        ]);
    }

    // ── Candidate: show create form ──────────────────────────────
    public function create()
    {
        return Inertia::render('Forum/Create', $this->formLists());
    }

    // ── Candidate: change own question (same form) ───────────────
    public function edit(Request $request, Topic $topic)
    {
        $this->ownVisibleTopic($request, $topic);

        return Inertia::render('Forum/Create', $this->formLists() + [
            'topic' => $topic->only(['id', 'slug', 'title', 'body', 'category_id']) + ['tags' => $topic->tags()->pluck('tags.id')],
        ]);
    }

    public function update(Request $request, Topic $topic)
    {
        $this->ownVisibleTopic($request, $topic);
        $this->forumService->updateTopic($topic, $this->validTopic($request, $topic));

        return redirect()->route('forum.show', $topic->slug)->with('success', 'Question updated.');
    }

    // ── Candidate: store new topic ───────────────────────────────
    public function store(Request $request)
    {
        // Route middleware handles company block (role:candidate)
        $topic = $this->forumService->createTopic($request->user(), $this->validTopic($request));

        return redirect()->route('forum.show', $topic->slug)
            ->with('success', 'Topic created successfully!');
    }

    private function formLists(): array
    {
        return [
            'categories' => $this->forumService->getCategories(),
            'tags'       => $this->forumService->getApprovedTags(),
        ];
    }

    private function ownVisibleTopic(Request $request, Topic $topic): void
    {
        abort_unless($topic->user_id === $request->user()->id, 403);
        abort_if($topic->status === 'moderated', 404);
    }

    /** Only categories and tags on offer, plus those the question already has. */
    private function validTopic(Request $request, ?Topic $topic = null): array
    {
        $kept = $topic?->tags()->pluck('tags.id')->all() ?? [];

        return $request->validate([
            'title'       => ['required', 'string', 'min:10', 'max:255'],
            'body'        => ['bail', 'required', 'string', $this->richText(30)],
            'category_id' => ['bail', 'required', 'integer', Rule::exists('categories', 'id')->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('is_active', true)->whereNull('deleted_at'))->orWhere('id', $topic?->category_id))],
            'tags'        => ['nullable', 'array', 'max:10'],
            'tags.*'      => ['bail', 'integer', Rule::exists('tags', 'id')->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', 'approved')->whereNull('deleted_at'))->orWhereIn('id', $kept))],
        ]);
    }

    // ── Candidate: soft-delete own topic ────────────────────────
    public function destroyTopic(Request $request, Topic $topic)
    {
        abort_unless($topic->user_id === $request->user()->id, 403);

        if (! $this->forumService->deleteTopic($topic)) {
            return back()->with('error', 'Other people have answered this question, so it can no longer be deleted.');
        }

        return redirect()->route('forum.index')
            ->with('success', 'Topic deleted.');
    }

    // ── Signed in: tell the admins about a question or an answer ─
    public function reportTopic(Request $request, Topic $topic)
    {
        abort_if($topic->status === 'moderated', 404);

        return $this->report($request, $topic);
    }

    public function reportReply(Request $request, Reply $reply)
    {
        $this->abortIfHidden($reply);

        return $this->report($request, $reply);
    }

    private function report(Request $request, Topic|Reply $item)
    {
        abort_if($item->user_id === $request->user()->id, 403);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $this->forumService->report($request->user(), $item, $reason);

        return back()->with('success', 'Thank you. An admin will look at it.');
    }

    /** A hidden answer, or one under a hidden or deleted question, is not there for visitors. */
    private function abortIfHidden(Reply $reply): void
    {
        abort_unless($reply->status === 'visible' && $reply->topic && $reply->topic->status !== 'moderated', 404);
    }

    // ── Candidate: post a reply ──────────────────────────────────
    public function storeReply(Request $request, Topic $topic)
    {
        $validated = $request->validate([
            'body' => ['bail', 'required', 'string', $this->richText(10, pictureIsEnough: true)],
        ]);

        abort_if($topic->status === 'moderated', 404);
        $reply = $this->forumService->createReply($request->user(), $topic->id, $validated);
        if (! $reply) {
            return back()->with('error', 'This question is closed. It takes no new answers.');
        }

        // A new answer has no likes yet, so it is the last one.
        $page = max(1, (int) ceil($topic->fresh()->replies_count / ForumService::ANSWERS_PER_PAGE));

        return redirect("/forum/{$topic->slug}" . ($page > 1 ? "?page={$page}" : '') . "#answer-{$reply->id}")
            ->with('success', 'Answer posted!');
    }

    // ── Candidate: edit own reply ────────────────────────────────
    public function updateReply(Request $request, Reply $reply)
    {
        abort_unless($reply->user_id === $request->user()->id, 403);

        $this->abortIfHidden($reply);

        $validated = $request->validate([
            'body' => ['bail', 'required', 'string', $this->richText(10, pictureIsEnough: true)],
        ]);

        $this->forumService->updateReply($reply, $validated['body']);

        return back()->with('success', 'Answer updated.');
    }

    // ── Candidate: soft-delete own reply ────────────────────────
    public function destroyReply(Request $request, Reply $reply)
    {
        abort_unless($reply->user_id === $request->user()->id, 403);

        $this->forumService->deleteReply($reply);

        return back()->with('success', 'Answer deleted.');
    }

    // ── Candidate (topic owner): mark accepted answer ────────────
    public function acceptReply(Request $request, Topic $topic, Reply $reply)
    {
        abort_unless($topic->user_id === $request->user()->id, 403);
        abort_unless($reply->topic_id === $topic->id, 422);
        $this->abortIfHidden($reply);

        // An own answer accepted before this rule can still be un-accepted.
        if ($reply->user_id === $topic->user_id && ! $reply->is_accepted) {
            return back()->with('error', 'You cannot accept your own answer.');
        }

        $accepted = $this->forumService->acceptReply($topic, $reply);

        return back()->with('success', $accepted ? 'Answer marked as accepted.' : 'This answer is no longer marked as accepted.');
    }

    // ── Candidate: toggle like on a reply ────────────────────────
    public function toggleLike(Request $request, Reply $reply)
    {
        $this->abortIfHidden($reply);
        $this->forumService->toggleLike($request->user(), $reply);

        return back();
    }

    // ── Candidate: upload an inline image for the rich-text editor ─
    public function uploadImage(Request $request, ForumImageService $images)
    {
        $day = 'forum-images:' . $request->user()->id;
        if (RateLimiter::tooManyAttempts($day, 20)) {
            throw ValidationException::withMessages(['image' => 'You can add 20 pictures a day. Please try again tomorrow.']);
        }

        $request->validate([
            'image' => [
                'required', 'image',
                'mimes:' . implode(',', config('devrank.upload.allowed_images', ['jpg', 'jpeg', 'png', 'gif', 'webp'])),
                'max:' . config('devrank.upload.max_size', 5120),
            ],
        ]);

        $path = $images->store($request->file('image'));
        if (! $path) {
            throw ValidationException::withMessages(['image' => 'This picture could not be used, or it is too large (40 megapixels for JPG, 25 for others). Please try another one.']);
        }
        RateLimiter::hit($day, 86400);

        return response()->json(['url' => '/storage/' . $path]);
    }

    /**
     * Validation rule: what is LEFT of the text after cleaning must have at least
     * $min characters a reader can see, and fit the column. An answer may also be a picture.
     */
    private function richText(int $min, bool $pictureIsEnough = false): callable
    {
        return function (string $attribute, string $value, callable $fail) use ($min, $pictureIsEnough) {
            $sanitizer = app(HtmlSanitizer::class);
            $clean     = strlen($value) > 500_000 ? null : $sanitizer->clean($value);

            if ($clean === null || strlen($clean) > 65_535) {
                $fail('This text is too long. Please shorten it.');
            } elseif (! ($pictureIsEnough && str_contains($clean, '<img')) && $sanitizer->textLength($clean) < $min) {
                $fail("Please write at least {$min} characters.");
            }
        };
    }
}
