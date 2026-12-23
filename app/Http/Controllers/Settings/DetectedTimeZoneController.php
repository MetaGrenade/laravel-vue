<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Impersonation\Impersonation;
use App\Support\Localization\TimeZones;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * The browser's zone, for a member who has none (docs/i18n.md, "Time zones").
 *
 * The first page a member opens signed in sends it when the site has no zone of theirs (`detectTimeZone`). It is stored once: a zone that
 * was stored before, from this browser or another, or that the member picked in Settings, is left as it is, so the answer is the same
 * either way. The write is one statement that only changes a member with no zone, so two pages that send it at once store it once.
 */
class DetectedTimeZoneController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $zone = TimeZones::canonical($request->input('timezone'));

        if ($zone === null) {
            throw ValidationException::withMessages(['timezone' => __('validation.timezone', ['attribute' => 'time zone'])]);
        }

        // Viewing as a customer, the browser is the staff member's: its clock says nothing about the customer.
        if (! Impersonation::isActive($request)) {
            User::query()
                ->whereKey($request->user()->getKey())
                ->whereNull('timezone_source')
                ->update(['timezone' => $zone, 'timezone_source' => User::TIMEZONE_FROM_BROWSER]);
        }

        return response()->noContent();
    }
}
