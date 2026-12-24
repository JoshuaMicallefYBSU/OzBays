<?php

namespace App\Http\Controllers;

use App\Services\OzSystems\Members;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/** Settings only OzBays uses. They are kept in OzSystems with the rest of the account, so are saved there. */
class SettingsController extends Controller
{
    public function index(Request $request): View
    {
        return view('dashboard.settings', ['hoppie' => $request->user()->setting('hoppie_usage', 1) === 1]);
    }

    public function update(Request $request, Members $members): RedirectResponse
    {
        $data = $request->validate(['hoppie_usage' => 'required|boolean']);

        try {
            $members->saveSettings($request->user()->id, ['hoppie_usage' => (int) $data['hoppie_usage']]);
        } catch (RuntimeException $e) {
            report($e->getPrevious() ?? $e);

            return back()->withInput()->with('error', 'Your settings were not saved, as OzSystems could not be reached. Please try again shortly.');
        }

        return redirect()->route('dashboard.settings.index')->with('success', 'Your OzBays settings have been saved.');
    }
}
