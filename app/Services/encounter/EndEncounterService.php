<?php

namespace App\Services\encounter;

use Exception;
use App\Services\MapService;
use Illuminate\Support\Facades\DB;
use App\Services\encounter\EncounterService;

class EndEncounterService
{
    public function endEncounter(array $encounter)
    {
        session(
        [
            'menu_x' => 0,
            'menu_y' => 0,
            'dialogue' => null,
            'encounter' => null,
            'heroes' => $encounter['heroes']
        ]);

        return new MapService()->loadMap();
    }
}

