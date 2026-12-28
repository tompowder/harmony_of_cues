<?php

namespace App\Services\encounter;

use App\Services\MenuService;
use App\Services\MapService;
use App\Services\EventService;
use Dom\Entity;
use Exception;
use Illuminate\Support\Facades\DB;

class DisplayEncounterService
{
    private MenuService $MService;
    private string $dialogue;

    function __construct() 
    {
        $this->MService = new MenuService();
    }

    public function displayEncounter(array $monsters, array $heroes, string $dialogue, array $selected = ['x' => 0, 'y' => 0])
    {
        // output exsampel
        // ------------ ----------
        // | goblin   | | slime  |
        // | HP 24/24 | | HP 6/6 |
        // ------------ ----------
        // ---------------- ----------
        // | jonathan     | | rosa   |
        // | HP 8/8       | | HP 6/6 |
        // | MP 1/1       | | MP 7/7 |
        // |*Attack Magic | ----------
        // | Run    Skip  |
        // ----------------

        $menuService = $this->MService;
        $targetMarkers = $this->getTargetMarkers($heroes, $selected);

        $monsterBoxes = array_map(fn(array $monster) => $menuService->createBox(
        [
            (in_array($monster['instance_id'], $targetMarkers['enemies']) ? '*' : ' ') . "{$monster['entity_name']} ",
            " HP {$monster['current_stats']['hp']}/{$monster['total_stats']['hp']} ",
        ]), $monsters);
        
        $heroBoxes = [];

        foreach ($heroes as $hero) 
        {
            $mark = in_array($hero['instance_id'], $targetMarkers['allies']) ? '*' : ' ';

            $box =
            [
                $mark . "{$hero['entity_name']} ",
                " HP {$hero['current_stats']['hp']}/{$hero['total_stats']['hp']} ",
                " MP {$hero['current_stats']['mp']}/{$hero['total_stats']['mp']} "
            ];

            if($hero['selected_hero'] && !$hero['selected_move'])
            {
                $options = $this->formatHeroOptions($hero, $selected);

                $box = array_merge($box, $options);
            }

            $heroBoxes[] = $menuService->createBox($box);
        }

        $lines = $menuService->createBox([$dialogue]);
        $dialogueBox = array_map(fn(string $line) => str_replace(' ', '&nbsp', $line), $lines);
        
        $alleBoxes = array_merge($menuService->combineBoxes($monsterBoxes), $menuService->combineBoxes($heroBoxes), $dialogueBox);

        return ["display" => $alleBoxes, "coordinates" => $selected];
    }

    public function getHeroOptions(array $hero)
    {
        $selectedOption = $hero['selected_action'] ?? null;
        $selectedMove = $hero['selected_move'] ?? null;

        if (in_array($selectedOption, ['Attack', 'Magic'], true) && $selectedMove === null) 
        {
            $moveType = strtolower($hero['selected_action']);
            $moves = array_filter($hero['moves'], fn($move) => $move['type'] === $moveType);

            return array_column($moves, 'move_name', 'move_id');;
        } 

        return [1 => 'Attack', 2 => 'Magic', 3 => 'Run', 4 => 'Skip'];
    }

    private function formatHeroOptions(array $hero, array $selected)
    {
        $options = $this->getHeroOptions($hero);

        if (!in_array('Attack', $options, true) && !in_array('Magic', $options, true)) 
        {
            $moveType = strtolower($hero['selected_action']);

            $moves = array_filter($hero['moves'], fn($move) => $move['type'] === $moveType);
            $options = array_map(fn($move) => $move['move_name']. " " . $move['cost'] . ($move['type'] == 'magic' ? 'mp': 'hp'), $moves);
        }
        else
        {
            $options = array_values($options);
        }

        // the menu uses two columns and two rows
        $options = array_map(fn (string $option) => ' ' . $option, $options);
        $options = array_slice($options, 0, 4);
        $options = array_pad($options, 4, '');
        $options = array_chunk($options, 2);

        $options[$selected['y']][$selected['x']][0] = '*';  

        $box = 
        [
            "{$options[0][0]}{$options[0][1]} ",
            "{$options[1][0]}{$options[1][1]} "
        ];  
        
        return $box;
    }

    private function getTargetMarkers(array $heroes, array $selected)
    {
        $hero = array_filter($heroes, fn($hero) => $hero['selected_hero'] == true);
        $targets = array_first($hero)['targets'];
        $selectable = $targets['selectable'];

        if ($targets['target_mode'] === null)
        {return ['enemies' => [], 'allies' => []];}

        if ($targets['target_mode'] === 'all')
        {return $selectable;}
        
        if($targets['target_mode'] === 'single')
        {$selectableTargets['enemies'] = [$selectable['enemies'][$selected['x']]];}

        $targetGroup = $selected['y'] === 0 ? 'enemies' : 'allies'; 
        $targetId = $selectable[$targetGroup][$selected['x']];

        if($targetGroup == 'enemies')
        {
            return ['enemies' => [$targetId], 'allies' => []];
        }
        elseif($targetGroup == 'allies')
        {
            return ['enemies' => [], 'allies' => [$targetId]];
        }
    }
}