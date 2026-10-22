<?php

namespace App\Http\Controllers\Api;

use App\Domain\Calendar\HolidayProvider;
use App\Http\Controllers\Controller;
use App\Models\HolidayCalendar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HolidayController extends Controller
{
    public function index(Request $request, HolidayProvider $provider): JsonResponse
    {
        $year = (int) $request->validate(['year' => ['required', 'integer', 'between:2000,2100']])['year'];

        $calendars = HolidayCalendar::query()->where('year', $year)->with('holidays')->orderBy('scope')->get();

        return response()->json(['data' => [
            'year' => $year,
            'coverage' => $provider->coverage($year)->value,
            'calendars' => $calendars->map(fn (HolidayCalendar $c) => [
                'scope' => $c->scope,
                'label' => $c->label,
                'status' => $c->status,
                'source' => [
                    'title' => $c->source_title,
                    'url' => $c->source_url,
                    'published_on' => $c->published_on?->toDateString(),
                    'cross_check' => $c->cross_check,
                ],
                'days' => $c->holidays->map(fn ($h) => ['date' => $h->date->toDateString(), 'name' => $h->name])->values(),
            ])->values(),
        ]]);
    }
}
