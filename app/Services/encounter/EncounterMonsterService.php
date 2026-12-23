<?php

namespace App\Services\encounter;

use App\Services\MenuService;
use App\Services\MapService;
use App\Services\EventService;
use App\Services\encounter\EncounterService;
use Dom\Entity;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EncounterMonsterService
{
    private EncounterService $EService;

    function __construct() 
    {
        $this->EService = new EncounterService();
    }

    public function AiReader(array $monster, array $encounter)
    {
        // check if the monster is a boss.
        // if it is, determine which phase the boss is currently in
        // The boss's current phase determines which moves it can use,
        // and its move_selection type

        Log::info("reading monster {$monster['instance_id']} ai {$monster['monster_name']}");

        $AI = $monster['ai'];

        if($monster['boss'])
        {
            Log::info('start read boss ai');

            $phases = $AI['phases'];

            foreach ($phases as $phase)
            {
                $conditionLogic = $phase['condition_logic'] ?? 'AND';
                $data = ['entity' => $monster, 'entity_type' => 'monsters', 'phase' => null];

                $condition = $this->EService->conditionsReader($phase['conditions'], $encounter, $data, $conditionLogic);

                if($condition)
                {
                    $selectPhase = $phase;
                    break;
                }
            }

            if(!isset($selectPhase))
            {throw new Exception('phase not found');}

            Log::info("slected phase {$selectPhase['name']}");

            $monster['phase'] = $selectPhase['name'];
            $moves = array_filter($monster['moves'], fn($move) => in_array($move['move_id'], $selectPhase['moves']));
            $moveSelection = $selectPhase['move_selection'];
        }
        else
        {
            $moves = $monster['moves'];
            $moveSelection = $AI['move_selection'];
        }

        // get all of the monsters moves 
        // filter wat moves the monster can use hp/mp requerment
        // if the monster has no moves it can use then it will skip its turn

        $usableAttackMoves = array_filter($moves, fn($move) => $move['type'] == 'attack' && $move['cost'] < $monster['current_stats']['hp']);
        $usableMagicMoves = array_filter($moves, fn($move) => $move['type'] == 'magic' && 0 < $monster['current_stats']['mp']);

        $usableMoves = array_merge($usableAttackMoves, $usableMagicMoves);

        if(count($usableMoves) == 0)
        {
            $monster['selected_action'] = 'skip';
            $monster['selected_move'] = null;

            Log::info("no selectable move found");

            return $monster;
        }

        Log::info("selectable move found");

        // first check if ai strategy conditions 
        // a ai strategy can be a wat to target or a move it use
        // if multiple triger take the one with the highest priorty of eath type (move/target)
        // if the 2 are incompatible use the move and pick a target based on the moves type
        // ai strategy has more priorty then ai move_selection

        if(isset($AI['strategies']))
        {
            Log::info("start read strategies");

            $strategies = $AI['strategies'];

            foreach ($strategies as $strategy)
            {
                $condition = true;
                
                if(isset($strategy['conditions']))
                {
                    $conditionLogic = $strategy['condition_logic'] ?? 'AND';
                    $data = ['entity' => $monster, 'entity_type' => 'monsters', 'phase' => $monster['phase'] ?? ''];
                    $condition = $this->EService->conditionsReader($strategy['conditions'], $encounter, $data, $conditionLogic);
                }
                if($condition)
                {$checkedStrategies[] = $strategy;}
            }

            if(isset($checkedStrategies))
            {
                $priority = collect($checkedStrategies)->sortBy('priority', SORT_DESC, true)->toArray();

                foreach ($priority as $strategy)
                {
                    $actions = $strategy['actions'];

                    if(!isset($targetAction))
                    {
                        Log::info("target strategy slected");
                        $targetAction = collect($actions)->where('strategy_type', '=', 'target')->first();
                    }
                    
                    if(!isset($movesAction))
                    {
                        Log::info("move strategy slected");
                        $movesAction = collect($actions)->where('strategy_type', '=', 'move')->first();
                    }
                }

                foreach ([$targetAction, $movesAction] as $action)
                {
                    if(isset($action))
                    {
                        $data = ['entity_type' => 'monsters', 'synergy' => null, 'entity' => $monster];
                        $monster = $this->EService->actionsReader($action, $data, $encounter);
                    }
                    else
                    {
                        Log::info("no strategy slected");
                    }
                }
            }
            
        }

        // if there is no move ai strategy 
        // pick a move based on the monster's move_selection, move_preference and move category
        // supportive, careful, reckless and random are the move_selection types
        // move type support, defensive, offense and balanced  

        if($monster['selected_move'] == null)
        {$monster['selected_move'] = $this->processMoveSelection($usableMoves, $moveSelection, $monster['move_preference'] ?? '');}

        // get the possible targets for the move  
        // if a target strategy (targets.selected) has selected a valid target, that target is used.
        // otherwise, the AI selects a target based on the move's category.

        $selectedMove = array_first(array_filter($moves, fn($move) => $move['move_id'] == $monster['selected_move'])); 
        $monster['selected_action'] = $selectedMove['type'];

        Log::info("monster slected move {$selectedMove['move_name']} of {$selectedMove['type']}");

        $moveTarget = $this->EService->processTargeting($monster, $encounter, 'monsters');
        
        Log::info("slect target(s)");
        if($moveTarget['target_mode'] == 'all')
        {
            $monster['targets']['selected']['enemies'] = $moveTarget['selectable']['enemies'];
            $monster['targets']['selected']['allies'] = $moveTarget['selectable']['allies'];
            $monster['targets']['target_mode'] = $moveTarget['target_mode'];
        }
        else if ($moveTarget['target_mode'] == 'single')
        {
            if($monster['targets']['selectable']['enemies'] == [] && $monster['targets']['selectable']['allies'] == [])
            {
                $count = 
                [
                    'enemies' => count($moveTarget['selectable']['enemies']), 
                    'allies' => count($moveTarget['selectable']['allies'])
                ];

                if($selectedMove['category'] == 'offense' || $selectedMove['category'] == 'balanced')
                {$singleTarget = 'enemies';}
                else if($selectedMove['category'] == 'support' || $selectedMove['category'] == 'defensive')
                {$singleTarget = 'allies';}
                else
                {throw new Exception('move category not found: ' . $selectedMove['category']);}

                if($count[$singleTarget] == 0)
                {
                    $monster['selected_action'] = 'skip';
                    $monster['selected_move'] = null;
                }
                else
                {
                    $monster['targets']['selected'][$singleTarget][] = $moveTarget['selectable'][$singleTarget][random_int(0, $count[$singleTarget] - 1)];
                }
            }
            else if($monster['targets']['selectable']['enemies'] != [])
            {$monster['targets']['selected']['enemies'] = $monster['targets']['selectable']['enemies'];}
            else if($monster['targets']['selectable']['allies'] != [])
            {$monster['targets']['selected']['allies'] = $monster['targets']['selectable']['allies'];}

            $monster['targets']['target_mode'] = 'single';
        }

        return $monster;
    }


    private function processMoveSelection(array $usableMoves, string $moveSelection, string $movePreference)
    {
        if($moveSelection == 'random')
        {return $usableMoves[random_int(0, count($usableMoves) - 1)]['move_id'];}
        else if($moveSelection == 'reckless')
        {$categories = ['offense'];}
        else if($moveSelection == 'careful')
        {$categories = ['defensive', 'support'];}
        else if($moveSelection == 'supportive')
        {$categories = ['support'];}
        else
        {throw new Exception('Invalid move selection: ' . $moveSelection);}
        
        $pMoves = array_filter($usableMoves, fn($move) => $move['type'] == $movePreference);
        $sMoves = array_filter($usableMoves, fn($move) => in_array($move['category'], $categories) || $move['category'] == 'balanced');

        foreach ($usableMoves as &$usableMove) 
        {
            $weight = 1;
            if(in_array($usableMove, $pMoves))
            {$weight += 1;}
            if(in_array($usableMove, $sMoves))
            {$weight += 1;}

            $usableMove['weight'] = $weight;
        }

        $totalWeight = array_sum(array_map(fn($move) => $move['weight'], $usableMoves));
        $randomWeight = random_int(1, $totalWeight);

        foreach ($usableMoves as $move) 
        {
            $randomWeight -= $move['weight'];
            if ($randomWeight <= 0) 
            {return $move['move_id'];}
        }
    }
}