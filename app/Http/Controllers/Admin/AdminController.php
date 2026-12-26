<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\JobListing;
use App\Models\Reply;
use App\Models\Tag;
use App\Models\User;
use App\Models\Topic;
use App\Services\AdminService;
use App\Services\ForumService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AdminController extends Controller
{
    public function __construct(private AdminService $adminService, private ForumService $forumService) {}

    /** Search and status are single words; a list in the address (?search[]=a) is ignored. */
    private function plain(Request $request): Request
    {
        foreach (['search', 'status'] as $key) {
            if (! is_string($request->query($key))) {
                $request->query->remove($key);
            }
        }

        return $request;
    }

    // ── Dashboard ────────────────────────────────────────────────
    public function dashboard()
    {
        return Inertia::render('Admin/Dashboard', [
            'stats' => $this->adminService->getDashboardStats(),
        ]);
    }

    // ── Users ────────────────────────────────────────────────────
    public function users(Request $request)
    {
        return Inertia::render('Admin/Users', [
            'users'   => $this->adminService->getUsers($this->plain($request)),
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function toggleUser(User $user)
    {
        // A sub_admin must not be able to deactivate a super_admin (or any admin) —
        // otherwise a sub_admin could lock the platform owner out via the active-gate.
        abort_if(
            $user->hasRole(['super_admin', 'sub_admin']) && ! auth()->user()->isSuperAdmin(),
            403,
            'You are not allowed to change an administrator account.'
        );

        $active = $this->adminService->toggleUserStatus($user);
        return back()->with('success', $active ? 'User activated.' : 'User deactivated.');
    }

    // ── Companies ────────────────────────────────────────────────
    public function companies(Request $request)
    {
        return Inertia::render('Admin/Companies', [
            'companies' => $this->adminService->getCompanies($this->plain($request)),
            'filters'   => $request->only(['search', 'status']),
        ]);
    }

    public function toggleCompany(User $company)
    {
        abort_unless($company->hasRole('company'), 404);

        $active = $this->adminService->toggleUserStatus($company);
        return back()->with('success', $active ? 'Company activated.' : 'Company deactivated.');
    }

    // ── Jobs ─────────────────────────────────────────────────────
    public function jobs(Request $request)
    {
        return Inertia::render('Admin/Jobs', [
            'jobs'    => $this->adminService->getJobs($this->plain($request)),
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function toggleJobFeatured(JobListing $job)
    {
        $featured = $this->adminService->toggleJobFeatured($job);
        return back()->with('success', $featured ? 'Job featured.' : 'Job unfeatured.');
    }

    public function updateJobStatus(Request $request, JobListing $job)
    {
        $request->validate(['status' => ['required', 'in:active,paused,closed,expired']]);
        if ($request->status === 'active' && $job->mustAnswerFirst()) {
            return back()->with('error', 'Applicants are still waiting. The company has to answer them before this job can open again.');
        }
        if ($request->status === 'active' && ! ($job->salary_min && $job->salary_max)) {
            return back()->with('error', 'This job has no salary. The company has to add one before it can open again.');
        }
        $this->adminService->updateJobStatus($job, $request->status);
        return back()->with('success', 'Job status updated.');
    }

    // ── Forum: topics ─────────────────────────────────────────────
    public function topics(Request $request)
    {
        return Inertia::render('Admin/Topics', [
            'topics'  => $this->adminService->getTopics($this->plain($request)),
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function moderateTopic(Request $request, Topic $topic)
    {
        $data = $request->validate(['action' => ['bail', 'required', 'string', 'in:keep,pin,unpin,close,open,hide,restore,delete']]);
        abort_if($data['action'] === 'delete' && ! $request->user()->can('topics.delete'), 403);
        $this->forumService->moderateTopic($topic, $data['action']);

        return back()->with('success', 'Question updated.');
    }

    // ── Forum: moderation queue ───────────────────────────────────
    public function moderation(Request $request)
    {
        return Inertia::render('Admin/Moderation', [
            'replies' => $this->adminService->getFlaggedReplies($this->plain($request)),
            'reportedTopics' => Topic::listed()->has('reports')->count(),
            'filters' => $request->only(['search']),
        ]);
    }

    public function moderateReply(Request $request, Reply $reply)
    {
        $data = $request->validate(['action' => ['bail', 'required', 'string', 'in:keep,hide,restore,delete']]);
        abort_if($data['action'] === 'delete' && ! $request->user()->can('replies.delete'), 403);
        $this->forumService->moderateReply($reply, $data['action']);
        return back()->with('success', 'Answer updated.');
    }

    // ── Tags ─────────────────────────────────────────────────────
    public function tags(Request $request)
    {
        return Inertia::render('Admin/Tags', [
            'tags'    => $this->adminService->getTags($this->plain($request)),
            'stats'   => ['pending_tags' => Tag::where('status', 'pending')->count()],
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function approveTag(Tag $tag)
    {
        $this->adminService->approveTag($tag);
        return back()->with('success', 'Tag approved.');
    }

    public function rejectTag(Tag $tag)
    {
        $this->adminService->rejectTag($tag);
        return back()->with('success', 'Tag rejected.');
    }

    // ── Forum: categories ─────────────────────────────────────────
    public function categories()
    {
        return Inertia::render('Admin/Categories', [
            'categories' => $this->adminService->getCategories(),
        ]);
    }

    private function validCategory(Request $request, ?Category $category = null): array
    {
        return $request->validate([
            'name'        => ['bail', 'required', 'string', 'max:100', Rule::unique('categories')->whereNull('deleted_at')->ignore($category)],
            'description' => ['nullable', 'string', 'max:500'],
            'icon'        => ['nullable', 'string', 'max:8'],
            'color'       => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sort_order'  => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);
    }

    public function storeCategory(Request $request)
    {
        $data = $this->validCategory($request);

        $this->adminService->createCategory($data);

        return back()->with('success', 'Category created.');
    }

    public function updateCategory(Request $request, Category $category)
    {
        $data = $this->validCategory($request, $category);

        $this->adminService->updateCategory($category, $data);

        return back()->with('success', 'Category updated.');
    }

    public function destroyCategory(Category $category)
    {
        if (!$this->adminService->deleteCategory($category)) {
            return back()->withErrors([
                'category' => 'This category still has topics. Move or remove them before deleting it.',
            ]);
        }

        return back()->with('success', 'Category deleted.');
    }

    public function toggleCategory(Category $category)
    {
        $active = $this->adminService->toggleCategory($category);
        return back()->with('success', $active ? 'Category activated.' : 'Category deactivated.');
    }

    // ── Profile access logs ───────────────────────────────────────
    public function profileLogs(Request $request)
    {
        return Inertia::render('Admin/ProfileLogs', [
            'logs'    => $this->adminService->getProfileLogs($this->plain($request)),
            'filters' => $request->only(['search']),
        ]);
    }

    public function analytics()
    {
        return Inertia::render('Admin/Analytics', [
            'data' => $this->adminService->getAnalyticsData(),
        ]);
    }
}