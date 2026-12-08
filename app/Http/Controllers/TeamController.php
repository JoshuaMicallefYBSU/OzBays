<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OzSystems\Members;

class TeamController extends Controller
{
    public function index(Members $directory)
    {
        $members = $directory->active();

        $leadership = $members->filter(fn (User $user) => $user->hasAnyRole(['Lead Developer', 'Developer']))
            ->sortByDesc(fn (User $user) => $user->hasRole('Lead Developer'))
            ->values();

        $community = $members->filter(fn (User $user) => $user->hasAnyRole(['Maintainer', 'Contributor']))
            ->sortByDesc(fn (User $user) => $user->hasRole('Maintainer'))
            ->values();

        return view('team.index', compact('leadership', 'community'));
    }
}
