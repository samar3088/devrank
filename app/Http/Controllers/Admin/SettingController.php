<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class SettingController extends Controller
{
    /** Editable limits and the values each one accepts. */
    private const LIMITS = [
        'daily_rewarded_replies' => 'between:0,100',
        'daily_reviews'          => 'between:1,20',
        'review_cooldown_days'   => 'between:0,730',
        'silent_job_days'        => 'between:15,90',
    ];

    public function edit()
    {
        $names = array_keys(self::LIMITS);
        $saved = Setting::whereIn('key', $names)->pluck('value', 'key');

        return Inertia::render('Admin/Settings', [
            'limits' => collect($names)->mapWithKeys(fn ($name) => [$name => $saved[$name] ?? config("devrank.limits.{$name}")]),
        ]);
    }

    public function update(Request $request)
    {
        $values = $request->validate(
            array_map(fn ($range) => ['required', 'integer', $range], self::LIMITS),
            attributes: [
                'daily_rewarded_replies' => 'answers per day',
                'daily_reviews'          => 'reviews per day',
                'review_cooldown_days'   => 'waiting days',
                'silent_job_days'        => 'days before a job closes',
            ],
        );

        DB::transaction(function () use ($values, $request) {
            foreach ($values as $key => $value) {
                Setting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $request->user()->id]);
            }
        });

        return back()->with('success', 'Limits saved. They apply from now on.');
    }
}
