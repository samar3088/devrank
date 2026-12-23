<?php

namespace App\Http\Controllers;

use App\Models\SavedSearch;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;

class SavedSearchController extends Controller
{
    public function index(Request $request)
    {
        $searches = $request->user()->savedSearches()->latest('id')->get();
        $tags     = Tag::whereIn('id', $searches->pluck('filters.tag_id')->filter())->pluck('name', 'id');

        return Inertia::render('Candidate/SavedSearches', [
            'searches' => $searches->map(function (SavedSearch $search) use ($tags) {
                $filters = $search->filters ?? [];
                $tagId   = Arr::pull($filters, 'tag_id');
                $query   = Arr::query($filters + array_filter(['tag' => $tagId]));

                return [
                    'id'      => $search->id,
                    'name'    => $search->name,
                    'summary' => implode(', ', [...Arr::flatten($filters), ...($tagId ? [$tags[$tagId] ?? 'Removed skill'] : [])]) ?: 'All jobs',
                    'url'     => '/jobs'.($query ? "?$query" : ''),
                    'alerts'  => $search->alerts,
                ];
            }),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'              => ['required', 'string', 'max:80'],
            'alerts'            => ['boolean'],
            'filters'           => ['array'],
            'filters.search'    => ['nullable', 'string', 'max:120'],
            // The job board lets people tick several values per filter.
            'filters.job_type'     => ['nullable', 'array', 'max:10'],
            'filters.job_type.*'   => ['string', 'max:40'],
            'filters.work_mode'    => ['nullable', 'array', 'max:10'],
            'filters.work_mode.*'  => ['string', 'max:40'],
            'filters.experience'   => ['nullable', 'array', 'max:10'],
            'filters.experience.*' => ['string', 'max:40'],
            'filters.tag_id'    => ['nullable', 'integer'],
        ]);

        // Cap saved searches per user.
        if ($request->user()->savedSearches()->count() >= 10) {
            return back()->withErrors(['name' => 'You can keep up to 10 saved searches.']);
        }

        $request->user()->savedSearches()->create([
            'name'    => $validated['name'],
            'filters' => array_filter($validated['filters'] ?? []),
            'alerts'  => $validated['alerts'] ?? true,
        ]);

        return back()->with('success', 'Search saved. We’ll alert you when matching jobs are posted.');
    }

    public function destroy(Request $request, SavedSearch $savedSearch)
    {
        abort_unless($savedSearch->user_id === $request->user()->id, 403);
        $savedSearch->delete();

        return back()->with('success', 'Saved search removed.');
    }
}
