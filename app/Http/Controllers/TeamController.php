<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OzSystems\Members;

class TeamController extends Controller
{
    public function index(Members $directory)
    {
        $members = $directory->active();

        // Whoever can do the most first
        $team = $members->filter(fn (User $user) => $user->isOnTeam())
            ->sortByDesc(fn (User $user) => count($user->ability_list));

        [$leadership, $community] = $team->partition(fn (User $user) => $user->isDeveloper())->map->values()->all();

        return view('team.index', compact('leadership', 'community'));
    }
}
