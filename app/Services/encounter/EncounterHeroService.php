<?php

namespace App\Services\encounter;

use App\Services\MenuService;
use App\Services\MapService;
use App\Services\EventService;
use Dom\Entity;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EncounterHeroService
{
    private MenuService $MenuService;

    function __construct(MenuService $MService) 
    {
        $this->MenuService = $MService;
    }

    public function processEncounterInput(array $encounter, array $coordinates, array $offset)
    {
        Log::info('user input');

        // make so backspace has offset of -1, -1 and make it so moveslect menu goes to the actions menu
        // and the if on the actions menu try to ge back to the prefes hero
        if($offset['x'] == -1 && $offset['y'] == -1)
        {
            Log::info('backspace');
            $encounter = $this->processHeroBack($encounter, $coordinates);
        }

        // 0 x, 0 y means a enter and slect wat the player is hovering over
        elseif($offset['x'] == 0 && $offset['y'] == 0) 
        {
            Log::info('enter');
            $encounter = $this->processHeroEnter($encounter, $coordinates);
            
            $hero = array_first(array_filter($encounter['heroes'], fn($hero) => $hero['selected_hero'] == true));
            $heroKey = $hero['instance_id'];

            if(in_array($hero['selected_action'], ['Run', 'Skip'], true) ||  // if the hero has select slected a action/target
            (count($hero['targets']['selected']['enemies']) > 0 || count($hero['targets']['selected']['allies']) > 0)) 
            {
                $encounter = $this->selectNextHero($encounter, $heroKey);
                $coordinates = ['x' => 0, 'y' => 0];
            }
            elseif($hero['selected_move'] !== null) 
            {
                $encounter['heroes'][$heroKey]['targets'] = new EncounterService()->processTargeting($hero, $encounter, 'heroes');
                $coordinates = ["x" => 0, "y" => 0];
            }

        }

        else
        {Log::info('arow key');}

        return [$encounter, $coordinates];
    }

    private function processHeroBack(array $encounter, array &$coordinates)
    {
        $hero = array_first(array_filter($encounter['heroes'], fn($hero) => $hero['selected_hero'] == true));
        $heroKey = $hero['instance_id'];
        $targets = $hero['targets'];
        $coordinates = ['x' => 0, 'y' => 0];

        if(in_array($targets['target_mode'], ['single', 'all'], true))
        {
            Log::info('to move menu');

            $encounter['heroes'][$heroKey]['targets']['selectable']['enemies'] = [];
            $encounter['heroes'][$heroKey]['targets']['selectable']['allies'] = [];
            $encounter['heroes'][$heroKey]['targets']['target_mode'] = null;
            $encounter['heroes'][$heroKey]['selected_move'] = null;

            $this->MenuService->dialogue = $this->MenuService->processDialogue(['type' => 'encounter' ,'id' => 'select_move'], ['type' => $hero['selected_action']]);
            return $encounter;
        }
        elseif (in_array($hero['selected_action'], ['Attack', 'Magic'], true))
        {
            Log::info('to action menu');

            $encounter['heroes'][$heroKey]['selected_action'] = null;

            $this->MenuService->dialogue = $this->MenuService->processDialogue(['type' => 'encounter' ,'id' => 'select_action']);
            return $encounter;
        }

        if($heroKey == 0)
        {return $encounter;}

        for ($lastHeroKey = ($heroKey - 1); $lastHeroKey <= 0; $lastHeroKey--) 
        {
            $lastHero = $encounter['heroes'][$lastHeroKey];

            if ($lastHero['current_stats']['hp'] <= 0) 
            {continue;}

            $encounter['heroes'][$lastHeroKey]['selected_hero'] = true;
            $encounter['heroes'][$lastHeroKey]['selected_move'] = null;
            $encounter['heroes'][$lastHeroKey]['selected_action'] = null; 
            $encounter['heroes'][$lastHeroKey]['targets']['selected']['enemies'] = [];
            $encounter['heroes'][$lastHeroKey]['targets']['selected']['allies'] = [];
            
            return $encounter;
        }

    } 

    public function selectNextHero(array $encounter, int $currentHeroKey)
    {
        if($currentHeroKey >= 0)
        {$encounter['heroes'][$currentHeroKey]['selected_hero'] = false;}
        
        for ($heroKey = ($currentHeroKey + 1); $heroKey < count($encounter['heroes']); $heroKey++ ) 
        {
            $hero = $encounter['heroes'][$heroKey];

            // dead heroes automatically skip their turn.
            if ($hero['current_stats']['hp'] <= 0) 
            {
                $encounter['heroes'][$heroKey]['selected_action'] = 'Skip';
                $encounter['heroes'][$heroKey]['selected_move'] = null;
                $encounter['heroes'][$heroKey]['selected_hero'] = false;

                continue;
            }
    
            $encounter['heroes'][$heroKey]['selected_hero'] = true;
            
            return $encounter;
        }
    
        $encounter['phase'] = 'monster_turn';
    
        return $encounter;
    }

    private function processHeroEnter(array $encounter, array &$coordinates) 
    {
        $hero = array_first(array_filter($encounter['heroes'], fn($hero) => $hero['selected_hero'] == true));
        $heroKey = $hero['instance_id'];
        $targets = $hero['targets'];
        
        // target menu
        if(in_array($targets['target_mode'], ['single', 'all'], true)) // if a move is slected
        {
            Log::info('confirm target(s)');

            if($targets['target_mode'] === 'single') // if the move only targets one
            {
                $selectedTarget = [$targets['selectable']['enemies'], $targets['selectable']['allies']];
                $targetId = $selectedTarget[$coordinates['y']][$coordinates['x']]; // choose one entity

                if($coordinates['y'] == 0) // monsters
                {
                    if($encounter['monsters'][$targetId]['current_stats']['hp'] != 0)
                    {$encounter['heroes'][$heroKey]['targets']['selected']['enemies'] = [$targetId];}
                }
                if($coordinates['y'] == 1) // heroes
                {
                    if($encounter['heroes'][$targetId]['current_stats']['hp'] != 0)
                    {$encounter['heroes'][$heroKey]['targets']['selected']['allies'] = [$targetId];}
                }

            }
            else // if move is multi target confirm the entitie group
            {
                $encounter['heroes'][$heroKey]['targets']['selected']['enemies'] = $targets['selectable']['enemies'];
                $encounter['heroes'][$heroKey]['targets']['selected']['allies'] = $targets['selectable']['allies'];
            }

            return $encounter;
        }

        $options = new DisplayEncounterService()->getHeroOptions($hero);
        $index = $coordinates['y'] * 2 + $coordinates['x'];
        $hoverKey = array_keys($options)[$index] ?? null;
        $hoverValue = array_values($options)[$index] ?? null;
        // Attack, Magic, Run, Skip are actions 
        // options are wat the hero can slect now and they can be actions/moves

        if($hoverKey === null || $hoverValue === null) 
        {
            $coordinates = ['x' => 0, 'y' => 0];
            return $encounter;
        }

        // move menu
        if (in_array($hero['selected_action'], ['Attack', 'Magic'], true)) // if attack or magic action is alredy selected
        {
            $move = array_filter($hero['moves'], fn($move) => $move['move_id'] == $hoverKey);
            $move = array_first($move);
            $cost = $move['cost'];
            $usable = false;

            // check if the hero can use the move
            if($hero['selected_action'] == 'Attack')
            {
                if($cost < $hero['current_stats']['hp'])
                {$usable = true;}
                else 
                {
                    $this->MenuService->dialogue = $this->MenuService->processDialogue(['type' => 'encounter' ,'id' => 'insufficient'], ['type' => 'HP' ,'move' => $move['move_name']]);
                }
            }
            else if($hero['selected_action'] == 'Magic')
            {
                if($hero['current_stats']['mp'] > 0)
                {$usable = true;}
                else
                {
                    $this->MenuService->dialogue = $this->MenuService->processDialogue(['type' => 'encounter' ,'id' => 'insufficient'],  ['type' => 'MP' ,'move' => $move['move_name']]);
                }
            }

            if($usable)
            {
                $encounter['heroes'][$heroKey]['selected_move'] = $hoverKey; // select the move that is hovered
                $this->MenuService->dialogue = $this->MenuService->processDialogue(['type' => 'encounter' ,'id' => 'select_target'], ['move' => $move['move_name']]);
            }

            Log::info("confirm move {$hoverValue} from {$hero['selected_action']}");

            return $encounter;
        } 
        // action menu
        elseif(in_array($hoverValue, ['Attack', 'Magic', 'Run', 'Skip'], true)) // if no action is slected selected
        {
            Log::info('confirm action ' . $hoverValue);

            $encounter['heroes'][$heroKey]['selected_action'] = $hoverValue; // select the action that is hovered
            $encounter['heroes'][$heroKey]['selected_move'] = null;
            $coordinates = ['x' => 0, 'y' => 0];

            if($hoverValue == 'Run')
            {
                $encounter['heroes'] = array_map(fn (array $hero) => [...$hero, 'selected_action' => 'Run'], $encounter['heroes']);
            }

            if(in_array($hoverValue, ['Attack', 'Magic'], true))
            {
                $this->MenuService->dialogue = $this->MenuService->processDialogue(['type' => 'encounter' ,'id' => 'select_move'], ['type' => $hoverValue]);
            }

            return $encounter;
        }

        throw new Exception('not a valid state');
    }
   
}