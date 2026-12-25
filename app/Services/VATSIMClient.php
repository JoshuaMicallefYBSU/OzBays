<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use RuntimeException;

class VATSIMClient
{
    public function __construct(private VatsimFeed $feed)
    {
        //
    }

    /** The whole feed, or null if it can't be had right now. */
    public function getVATSIMData(): ?object
    {
        try {
            return $this->feed->get();
        } catch (RuntimeException $e) {
            Log::warning($e->getMessage());

            return null;
        }
    }

    public function searchCallsign($callsign, $precise)
    {
        $data = $this->getVATSIMData();

        $controllers = [];
        
        foreach ($data->controllers ?? [] as $controller) {
            if ($precise) {
                if ($controller->callsign == $callsign) {
                    return $controller;
                }
            } else {
                $controllerCallsignParts = explode('_', $controller->callsign);
                $callsignParts = explode('_', $callsign);
                if (($controllerCallsignParts[0] === $callsignParts[0]) && (end($controllerCallsignParts) === end($callsignParts))) {
                    array_push($controllers, $controller);
                }
            }
        }

        if ($precise) {
            return null;
        }

        return $controllers;
    }

    public function getPilots()
    {
    $data = $this->getVATSIMData();

    return $data->pilots ?? []; // Ensures it always returns an array
    }
}