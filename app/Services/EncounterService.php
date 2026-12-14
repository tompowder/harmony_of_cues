<?php

namespace App\Services;

use App\Services\MapService;
use Dom\Entity;
use Exception;
use Illuminate\Support\Facades\DB;

class EncounterService
{
   private MenuService $MService;
   private EventService $EService;
   private string $dialogue;

   function __construct() 
   {
      $this->MService = new MenuService();
      $this->EService = new EventService();
   }

   public function loadEncounter()
   {
      $player = session()->get('player');

      $encounters = DB::table('encounters')->where('map_id', '=', $player['map_id'])->get();
      $roll = random_int(1, 100);
      $chance = 0;
      $encounter = null;

      foreach ($encounters as $candidate) 
      {
         $chance += (int) $candidate->encounter_chance;

         if ($roll <= $chance) 
         {
            $encounter = $candidate;
            break;
         }
      }

      $totalMonsterData = array();

      $monsters = DB::table('encounter_monsters')->select(DB::raw("level_schemas.id as level_id, level_schemas.max_hp, level_schemas.max_mp, level_schemas.max_attack, level_schemas.max_magic, level_schemas.max_defense,
      affinities.id as affinity_id, affinities.name as affinity_name, abilities.id as ability_id, abilities.name as ability_name, abilities.effect, abilities.activation_scope, model_monsters.gold_drop, model_monsters.xp_drop, 
      model_monsters.id as monster_id, model_monsters.boss, model_monsters.ai, entities.name as monster_name, entities.id as entity_id, encounter_monsters.quantity, encounter_monsters.min_level, encounter_monsters.max_level,
      min_level AS random_level"))->
      leftJoin('model_monsters', 'encounter_monsters.model_monster_id', '=', 'model_monsters.id')->
      leftJoin('entities', 'model_monsters.entity_id', '=', 'entities.id')->
      leftJoin('level_schemas', 'entities.level_schema_id', '=', 'level_schemas.id')->
      leftJoin('affinities', 'entities.affinity_id', '=', 'affinities.id')->
      leftJoin('abilities', 'entities.ability_id', '=', 'abilities.id')->
      where('encounter_monsters.encounter_id', '=', $encounter->id)->get(); // $encounter->id

      $monsterCopy = $monsters;

      foreach($monsterCopy as $monster)
      {
         if($monster->quantity == 1)
         {continue;}

         for ($x = 1; $x < $monster->quantity; $x++)
         {
            $monsters[] = $monster;
         }
      }

      foreach($monsters as $monster)
      {
         $completeMonster = ['monsterData' => $monster, 'monsterEquipment' => null, 'monsterMoves' => null];

         $monsterEquipment = DB::table('equipment_monsters')->select(DB::raw("equipment.id as equipment_id, equipment_monsters.drop_chance, equipment.name as equipment_name, equipment.type, equipment.move_id,
         affinities.id as affinity_id, affinities.name as affinity_name, abilities.id as ability_id, abilities.name as ability_name, abilities.effect, abilities.activation_scope,
         equipment.boost_hp, equipment.boost_mp, equipment.boost_attack, equipment.boost_magic, equipment.boost_defense"))->
         leftJoin('equipment', 'equipment_monsters.equipment_id', '=', 'equipment.id')->
         leftJoin('affinities', 'equipment.affinity_id', '=', 'affinities.id')->
         leftJoin('abilities', 'equipment.ability_id', '=', 'abilities.id')->
         where('equipment_monsters.model_monster_id', '=', $monster->monster_id)->get(); 

         $completeMonster['monsterEquipment'] = $monsterEquipment;
         $weaponMoves = $monsterEquipment->map(fn($Equipment) => $Equipment->move_id)->toArray();
         
         $monster->random_level = random_int($monster->min_level, $monster->max_level);

         $monsterMoves = DB::table('moves')->select(DB::raw("level_schema_moves.level_requirement, moves.name as move_name, moves.type, 
         moves.id as move_id, moves.power, moves.effect, moves.cost, moves.category, moves.target, affinities.id as affinity_id, affinities.name as affinity_name"))->
         leftJoin('level_schema_moves', 'moves.id', '=', 'level_schema_moves.move_id')->
         leftJoin('affinities', 'moves.affinity_id', '=', 'affinities.id')->
         where('level_schema_moves.level_schema_id', '=', $monster->level_id)->
         where('level_requirement', '<=', $monster->random_level)->
         orwhereIn('moves.id', $weaponMoves)->
         orderBy('level_requirement', 'desc');

         if($monster->boss)
         {$monsterMoves = $monsterMoves->get();}
         else
         {$monsterMoves = $monsterMoves->limit(4)->get();}

         $completeMonster['monsterMoves'] = $monsterMoves;

         $totalMonsterData[] = $completeMonster;
      }

      $heroes = session()->get('heroes');
      $monsters = $this->processMonster($totalMonsterData);
      
      $monsterNames = implode(', ', array_map(fn(array $monster) => $monster['monster_name'], $monsters));

      $dialogue = $this->MService->processDialogue(['type' => 'encounter' ,'id' => 'encounter_start'], ['monster' => $monsterNames]);

      $encounter = 
      [
         'heroes' => $heroes,
         'monsters' => $monsters,
         'turn' => 1,
         'phase' => 'hero_turn'
      ];

      $encounter = $this->selectNextHero($encounter, -1);
      $encounter = $this->processAbilities($encounter);

      $this->EService->dispatch('encounter_start', $encounter);

      session([
         'encounter' => $encounter,
         'dialogue' => $dialogue
      ]);

      return $this->displayEncounter($encounter['monsters'], $encounter['heroes'], $dialogue);
   }

   private function displayEncounter(array $monsters, array $heroes, string $dialogue, array $selected = ['x' => 0, 'y' => 0])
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
         (in_array($monster['instance_id'], $targetMarkers['enemies']) ? '*' : ' ') . "{$monster['monster_name']} ",
         " HP {$monster['current_stats']['hp']}/{$monster['total_stats']['hp']} ",
      ]), $monsters);
      
      $heroBoxes = [];

      foreach ($heroes as $hero) 
      {
         $mark = in_array($hero['instance_id'], $targetMarkers['allies']) ? '*' : ' ';

         $box =
         [
            $mark . "{$hero['hero_name']} ",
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

   private function getHeroOptions(array $hero)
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

   public function processHero(array $rawDataHero)
   {
      $processedHeroes = array();

      foreach ($rawDataHero as $data) 
      {
         $Hdata = $data['heroData'];
         $EData = $data['heroEquipment'];
         $MData = $data['heroMoves'];

         $hero =
         [
            'instance_id' => count($processedHeroes),
            'hero_id' => $Hdata->hero_id,
            'entity_id' => $Hdata->entity_id,
            'entity_type' => 'hero',
            'hero_name' => $Hdata->hero_name,
            'level' => $Hdata->level,
            'xp' => $Hdata->xp,
            'base_stats' => [],
            'points_stats' => [],
            'equipment_stats' => [],
            'total_stats' => [],
            'current_stats' => [],
            'affinity' => ['affinity_id' => $Hdata->affinity_id, 'affinity_name' => $Hdata->affinity_name],
            'abilities' => [],
            'equipment' => $this->processEquipment($EData),
            'moves' => $this->processMove($MData),
            'selected_hero' => false,
            'move_preference' => null,
            'selected_action' => null,
            'selected_move' => null,
            'status_effects' => [],
            'targets' => 
            [
               'selectable' => ['allies' => [], 'enemies' => []], 
               'selected' => ['allies' => [], 'enemies' => []], 
               'target_mode' => null
            ]
         ];

         $stats = $this->calculateStats($hero, $Hdata);

         $hero['base_stats'] = $stats['base_stats'];
         $hero['equipment_stats'] = $stats['equipment_stats'];
         $hero['points_stats'] = $stats['points_stats'];
         $hero['total_stats'] = $stats['total_stats'];
         $hero['current_stats'] = $stats['current_stats'];

         $mainAbility = ['ability_id' => $Hdata->ability_id, 'ability_name' => $Hdata->ability_name, 'ability_effect' => $Hdata->effect];
         $hero['abilities'] = $this->getEntitiyAbilities($mainAbility, $EData);

         $processedHeroes[] = $hero;
      }

      return $processedHeroes;
   }

   private function processMonster(array $rawDataMonster)
   {
      $processedMonsters = array();

      foreach ($rawDataMonster as $data) 
      {
         $Mondata = $data['monsterData'];
         $EData = $data['monsterEquipment'];
         $MData = $data['monsterMoves'];

         $monster =
         [
            'instance_id' => count($processedMonsters),
            'monster_id' => $Mondata->monster_id,
            'entity_id' => $Mondata->entity_id,
            'entity_type' => 'monster',
            'monster_name' => $Mondata->monster_name,
            'level' => $Mondata->random_level,
            'base_stats' => [],
            'equipment_stats' => [],
            'total_stats' => [],
            'current_stats' => [],
            'affinity' => ['affinity_id' => $Mondata->affinity_id, 'affinity_name' => $Mondata->affinity_name],
            'abilities' => [],
            'gold_drop' => $Mondata->gold_drop,
            'xp_drop' => $Mondata->xp_drop,
            'boss' => $Mondata->boss,
            'ai' => json_decode($Mondata->ai, true),
            'equipment' => $this->processEquipment($EData),
            'moves' => $this->processMove($MData),
            'move_preference' => null,
            'selected_action' => null,
            'selected_move' => null,
            'status_effects' => [],
            'targets' => 
            [
               'selectable' => ['allies' => [], 'enemies' => []], 
               'selected' => ['allies' => [], 'enemies' => []], 
               'target_mode' => null
            ]
         ];

         $stats = $this->calculateStats($monster, $Mondata);

         $monster['base_stats'] = $stats['base_stats'];
         $monster['equipment_stats'] = $stats['equipment_stats'];
         $monster['total_stats'] = $stats['total_stats'];
         $monster['current_stats'] = $stats['current_stats'];

         $mainAbility = ['ability_id' => $Mondata->ability_id, 'ability_name' => $Mondata->ability_name, 'ability_effect' => $Mondata->effect];
         $monster['abilities'] = $this->getEntitiyAbilities($mainAbility, $EData);

         $processedMonsters[] = $monster;
      }

      return $processedMonsters;
   }

   private function getEntitiyAbilities(array $mainAbility, object $equipmentData)
   {
      $abilities = [];
      
      if($mainAbility['ability_id'] != null)
      {
         $abilities[] = 
         [
            'ability_id' => $mainAbility['ability_id'],
            'ability_name' => $mainAbility['ability_name'],
            'ability_effect' => $mainAbility['ability_effect'],
            'ability_source' => 'entity', 
            'event_id' => null
         ];
      }
      

      foreach ($equipmentData as $data)
      {
         if(!isset($data->ability_id))
         {continue;}

         $abilities[] = 
         [
            'ability_id' => $data->ability_id, 
            'ability_name' => $data->ability_name,
            'ability_effect' => $data->effect,
            'ability_source' => 'equipment',
            'event_id' => null
         ];
      }

      return $abilities;
   }

   private function processEquipment(object $rawDataEquipment)
   {
      $processedEquipment = array();

      foreach ($rawDataEquipment as $data)
      {
         $equipment =
         [
            'equipment_id' => $data->equipment_id,
            'equipment_name' => $data->equipment_name,
            'type' => $data->type,
            'affinity' => ['affinity_id' => $data->affinity_id, 'affinity_name' => $data->affinity_name],
            'move_id' => $data->move_id,
            'hp' => $data->boost_hp,
            'mp' => $data->boost_mp,
            'attack' => $data->boost_attack,
            'magic' => $data->boost_magic,
            'defense' => $data->boost_defense,
            'drop_chance' => $data->drop_chance
         ];

         $processedEquipment[] = $equipment;
      }

      return $processedEquipment;
   }

   private function processMove(object $rawDataMove)
   {
      $processedMoves = array();

      foreach ($rawDataMove as $data) 
      {
         $move =
         [
            'move_id' => $data->move_id,
            'move_name' => $data->move_name,
            'type' => $data->type,
            'power' => $data->power,
            'move_effect' => $data->effect,
            'cost' => $data->cost,
            'category' => $data->category,
            'target' => $data->target,
            'affinity' => ['affinity_id' => $data->affinity_id, 'affinity_name' => $data->affinity_name],
            'source' => isset($data->source) ? $data->source : null,
            'slot' => isset($data->slot) ? $data->slot : null,
         ];

         $processedMoves[] = $move;
      }

      return $processedMoves;
   }

   private function calculateStats(array $entity, object $data)
   {
      $stats =
      [
         'base_stats' =>
         [
            'hp' => 0,
            'mp' => 0,
            'attack' => 0,
            'magic' => 0,
            'defense' => 0
         ],
         'points_stats' =>
         [
            'hp' => 0,
            'mp' => 0,
            'attack' => 0,
            'magic' => 0,
            'defense' => 0
         ],
         'equipment_stats' =>
         [
            'hp' => 0,
            'mp' => 0,
            'attack' => 0,
            'magic' => 0,
            'defense' => 0
         ],
         'total_stats' =>
         [
            'hp' => 0,
            'mp' => 0,
            'attack' => 0,
            'magic' => 0,
            'defense' => 0
         ],
         'current_stats' =>
         [
            'hp' => 0,
            'mp' => 0
         ]
      ];

      foreach (['hp', 'mp', 'attack', 'magic', 'defense'] as $stat) 
      {
         $base = (int) floor($data->{'max_' . $stat} / 100 * $entity['level']);
         $stats['base_stats'][$stat] = $base;

         $equipmentBonus = collect($entity['equipment'])->sum(fn($item) => (int) ($item[$stat] ?? 0));
         $stats['equipment_stats'][$stat] = $equipmentBonus;

         $pointsStat = isset($data->{'stat_points_' . $stat}) ? $data->{'stat_points_' . $stat} : 0;
         $stats['points_stats'][$stat] = $pointsStat;

         $total = $base + $equipmentBonus + $pointsStat;
         $stats['total_stats'][$stat] = $total;
      }

      $stats['current_stats']['hp'] = $stats['total_stats']['hp'];
      $stats['current_stats']['mp'] = $stats['total_stats']['mp'];

      return $stats;
   } 

   private function getEncounterState(array $offset)
   {
      $encounter = session()->get('encounter');
      $this->dialogue = session()->get('dialogue');
      
      $hero = array_first(array_filter($encounter['heroes'], fn($hero) => $hero['selected_hero'] == true));
      
      // get the dimensions of the heroes options menu
      if($hero['selected_move'] !== null) // gets the dimensions for the target menu
      {
         $targetes = $this->processTargeting($hero, $encounter, 'heroes');
         $selectableTargets = $targetes['selectable'];

         $options = [$selectableTargets['enemies'], $selectableTargets['allies']];

         if($targetes['target_mode'] == 'all')
         {$options = [[null],[null]];}
         elseif($targetes['target_mode'] == 'single')
         {
            $max = max(count($options[0]), count($options[1]));
            $options = array_pad($options, 2, null);
            $options = array_map(fn (array $row) => array_pad($row, $max, null), $options); 
         }
      }
      else // gets the dimensions for the move/action menu
      {
         $options = array_values($this->getHeroOptions($hero));
         $options = $options === [] ? [null, null, null] : $options; // if the hero does not have that type of move
         $options = array_chunk($options, 2);
         $options = array_map(fn (array $row) => array_pad($row, 2, null), $options); 
      }
      
      $coordinates = $this->MService->clampCoordinates($options, $offset);

      return [$encounter, $coordinates];
   }

   private function processEncounterInput(array $encounter, array $coordinates, array $offset)
   {
      // make so backspace has offset of -1, -1 and make it so moveslect menu goes to the actions menu
      // and the if on the actions menu try to ge back to the prefes hero
      if($offset['x'] == -1 && $offset['y'] == -1)
      {
         $encounter = $this->processHeroBack($encounter, $coordinates);
      }

      // 0 x, 0 y means a enter and slect wat the player is hovering over
      elseif($offset['x'] == 0 && $offset['y'] == 0) 
      {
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
            $encounter['heroes'][$heroKey]['targets'] = $this->processTargeting($hero, $encounter, 'heroes');
            $coordinates = ["x" => 0, "y" => 0];
         }

      }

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
         $encounter['heroes'][$heroKey]['targets']['selectable']['enemies'] = [];
         $encounter['heroes'][$heroKey]['targets']['selectable']['allies'] = [];
         $encounter['heroes'][$heroKey]['targets']['target_mode'] = null;
         $encounter['heroes'][$heroKey]['selected_move'] = null;

         $this->dialogue = $this->MService->processDialogue(['type' => 'encounter' ,'id' => 'select_move'], ['type' => $hero['selected_action']]);
         return $encounter;
      }
      elseif (in_array($hero['selected_action'], ['Attack', 'Magic'], true))
      {
         $encounter['heroes'][$heroKey]['selected_action'] = null;

         $this->dialogue = $this->MService->processDialogue(['type' => 'encounter' ,'id' => 'select_action']);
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
   
   private function processTargeting(array $entity, array $encounter, string $entityType, string $target = '')
   {
      // 'targets' => 
      // [
      //    'selectable' => ['allies' => [], 'enemies' => []], wat the move can hit
      //    'selected' => ['allies' => [], 'enemies' => []], wat te move will hit
      //    'target_mode' => 'single'/'all' if it will hit all of the targets or one
      // ]

      if($entityType == 'heroes')
      {
         $allies = $encounter['heroes'];
         $enemies = $encounter['monsters'];
         $allieIds = array_map(fn($entity) => $entity['instance_id'], $allies);
         $enemieIds = array_map(fn($entity) => $entity['instance_id'], $enemies);
      }
      elseif($entityType == 'monsters')
      {
         $allies = $encounter['monsters'];
         $enemies = $encounter['heroes'];
         $allieIds = array_map(fn($entity) => $entity['instance_id'], $allies);
         $enemieIds = array_map(fn($entity) => $entity['instance_id'], $enemies);
      }
      else
      {throw new Exception('entity type must be heroes or monsters');}
      
      if($target == '')
      {
         $move = array_filter($entity['moves'], fn($move) => $move['move_id'] === $entity['selected_move']);
         $target = array_first($move)['target'];
      }
      
      $entityKey = $entity['instance_id']; 
      $selectable = $encounter[$entityType][$entityKey]['targets'];

      switch ($target) 
      {
         case 'self':
         {
            $selectable['selectable']['allies'] = [$entityKey];
            $selectable['selectable']['enemies'] = [];
            $selectable['target_mode'] = 'single';
            break;
         }
         case 'ally':
         {
            $selectableAllies = array_filter($allies, fn($ally) => $ally['instance_id'] != $entityKey);
            $selectableIds = array_map(fn($hero) => $hero['instance_id'], $selectableAllies);
            
            $selectable['selectable']['allies'] = $selectableIds;
            $selectable['target_mode'] = 'single';
            break;
         }
         case 'enemy':
         {
            $selectable['selectable']['enemies'] = $enemieIds;
            $selectable['target_mode'] = 'single';
            break;
         }
         case 'allies':
         {
            $selectableAllies = array_filter($allies, fn($ally) => $ally['instance_id'] != $entityKey);
            $selectableIds = array_map(fn($hero) => $hero['instance_id'], $selectableAllies);

            $selectable['selectable']['allies'] = $selectableIds;
            $selectable['target_mode'] = 'all';
            break;
         }
         case 'self_or_ally':
         {
            $selectable['selectable']['allies'] = $allieIds;
            $selectable['target_mode'] = 'single';
            break;
         }
         case 'self_and_allies':
         {
            $selectable['selectable']['allies'] = $allieIds;
            $selectable['target_mode'] = 'all';
            break;
         }
         case 'self_or_ally_or_enemy':
         {
            $selectable['selectable']['allies'] = $allieIds;
            $selectable['selectable']['enemies'] = $enemieIds;
            $selectable['target_mode'] = 'single';
            break;
         }
         case 'enemies':
         {
            $selectable['selectable']['enemies'] = $enemieIds;
            $selectable['target_mode'] = 'all';
            break;
         }
         case 'all_except_self':
         {
            $selectableAllies = array_filter($allies, fn($ally) => $ally['instance_id'] != $entityKey);
            $selectableIds = array_map(fn($hero) => $hero['instance_id'], $selectableAllies);

            $selectable['selectable']['allies'] = $selectableIds;
            $selectable['selectable']['enemies'] = $enemieIds;
            $selectable['target_mode'] = 'all';
            break;
         }
         case 'all':
         {
            $selectable['selectable']['allies'] = $allieIds;
            $selectable['selectable']['enemies'] = $enemieIds;
            $selectable['target_mode'] = 'all';
            break;
         }
         default:
         {
            throw new Exception('Unknown move target: ' . $target);
         }
      }

      return $selectable;
   }

   private function selectNextHero(array $encounter, int $currentHeroKey)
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
         if($targets['target_mode'] === 'single') // if the move only targets one
         {
            $selectedTarget = [$targets['selectable']['enemies'], $targets['selectable']['allies']];
            $targetId = $selectedTarget[$coordinates['y']][$coordinates['x']]; // choose one entity

            if($coordinates['y'] == 0) // monsters
            {
               $encounter['heroes'][$heroKey]['targets']['selected']['enemies'] = [$targetId];
            }
            if($coordinates['y'] == 1) // heroes
            {
               $encounter['heroes'][$heroKey]['targets']['selected']['allies'] = [$targetId];
            }
            
         }
         else // if move is multi target confirm the entitie group
         {
            $encounter['heroes'][$heroKey]['targets']['selected']['enemies'] = $targets['selectable']['enemies'];
            $encounter['heroes'][$heroKey]['targets']['selected']['allies'] = $targets['selectable']['allies'];
         }

         return $encounter;
      }

      $options = $this->getHeroOptions($hero);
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
               $this->dialogue = $this->MService->processDialogue(['type' => 'encounter' ,'id' => 'insufficient'], ['type' => 'HP' ,'move' => $move['move_name']]);
            }
         }
         else if($hero['selected_action'] == 'Magic')
         {
            if($hero['current_stats']['mp'] > 0)
            {$usable = true;}
            else
            {
               $this->dialogue = $this->MService->processDialogue(['type' => 'encounter' ,'id' => 'insufficient'],  ['type' => 'MP' ,'move' => $move['move_name']]);
            }
            
         }

         if($usable)
         {
            $encounter['heroes'][$heroKey]['selected_move'] = $hoverKey; // select the move that is hovered
            $this->dialogue = $this->MService->processDialogue(['type' => 'encounter' ,'id' => 'select_target'], ['move' => $move['move_name']]);
         }

         return $encounter;
      } 
      // action menu
      elseif(in_array($hoverValue, ['Attack', 'Magic', 'Run', 'Skip'], true)) // if no action is slected selected
      {
         $encounter['heroes'][$heroKey]['selected_action'] = $hoverValue; // select the action that is hovered
         $encounter['heroes'][$heroKey]['selected_move'] = null;
         $coordinates = ['x' => 0, 'y' => 0];

         if($hoverValue == 'Run')
         {
            $encounter['heroes'] = array_map(fn (array $hero) => [...$hero, 'selected_action' => 'Run'], $encounter['heroes']);
         }

         if(in_array($hoverValue, ['Attack', 'Magic'], true))
         {
            $this->dialogue = $this->MService->processDialogue(['type' => 'encounter' ,'id' => 'select_move'], ['type' => $hoverValue]);
         }

         return $encounter;
      }

      throw new Exception('not a valid state');
   }

   public function handleInput(array $offset) // offset has x and y and these can be 0, 1, -1
   {
      [$encounter, $coordinates] = $this->getEncounterState($offset);

      $encounter = $this->processAbilities($encounter);

      $phase = $encounter['phase'];

      if($phase == 'hero_turn')
      {
         [$encounter, $coordinates] = $this->processEncounterInput($encounter, $coordinates, $offset);

         $phase = $encounter['phase'];
      }
      
      if($phase == 'monster_turn')
      {
         foreach($encounter['monsters'] as &$monster)
         {
            $monster = $this->AiReader($monster, $encounter);
         }

         $phase = 'resolve_turn';
      }

      if($phase == 'resolve_turn')
      {
         $encounter = $this->resolveEncounter($encounter);

         $phase = $encounter['phase'];
         $encounter['turn']++;
      }

      if($phase == 'end_encounter')
      {
         return $this->endEncounter($encounter);
      }

      session(
      [
         'menu_x' => $coordinates["x"],
         'menu_y' => $coordinates["y"],
         'dialogue' => $this->dialogue,
         'encounter' => 
         [
            'heroes' => $encounter['heroes'],
            'monsters' => $encounter['monsters'],
            'turn' => $encounter['turn'],
            'phase' => $encounter['phase'],
         ]
      ]);

      $data = $this->displayEncounter($encounter['monsters'], $encounter['heroes'], $this->dialogue, $coordinates);

      return $data;
   }

   private function endEncounter(array $encounter)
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


   function useEventContext(array $encounter, string $trigger, array $data)
   {

      switch ($trigger)
      {
         case 'taking_damage':
         {
            $target = ['entity_type' => $data['target']['entity_type'], 'instance_id' => $data['target']['instance_id']];
            $triggerSource = ['entity_type' => $data['source']['entity_type'], 'instance_id' => $data['source']['instance_id']];
            break;
         }
         case 'dealing_damage':
         {
            $target = ['entity_type' => $data['target']['entity_type'], 'instance_id' => $data['target']['instance_id']];
            $triggerSource = ['entity_type' => $data['source']['entity_type'], 'instance_id' => $data['source']['instance_id']];
            break;
         }
         default:
         {
            throw new Exception('Unknown trigger source: ' . $trigger);
         }
      }

      $payload = $data['payload'] ?? [];

      $eventContext = 
      [
         'trigger_source' => $triggerSource,
         'target' => $target,
         'payload' => $payload
      ];

      [$allOutput, $encounter] = $this->EService->dispatch($trigger, $encounter, $eventContext);

      if($allOutput == null)
      {$output = [];}
      else
      {$output = $allOutput[0];}

      return [$output, $encounter];
   }

   // 'event_context' = >[
   //  'trigger_source' => [
   //    'entity_type' => 'monsters',
   //    'instance_id' => '5'
   //   ],
   //   'target' => [
   //       'entity_type' => 'heroes',
   //       'instance_id' => '2'
   //   ],
   //   'payload' => [
   //       'damage' => 20,
   //       'move_id' => 8,
   //       'move_type' => 'attack'
   //   ]
   // ];

   private function processAbilities(array $encounter)
   {

      foreach (['heroes', 'monsters'] as $entityType) 
      {
         foreach ($encounter[$entityType] as $entity) 
         {
            $completeAbilities = $entity['abilities'];

            foreach ($completeAbilities as $key => &$ability)
            {
               $effectSource = ['type' => 'ability', 'id' => $ability['ability_id']];
               $idStart = "({$entityType[0]}:{$entity['instance_id']}:A:{$key})";

               $eventId = $this->setUpEffectEvents($ability['ability_effect'], $entity['instance_id'], $entityType, $effectSource, $idStart);
               
               $ability['event_id'] = $eventId;
            }

            $encounter[$entityType][$entity['instance_id']]['abilities'] = $completeAbilities;
         }
      }

      return $encounter;
   }

   private function processReactions(array $encounter)
   {
      $monsters = $encounter['monsters'];

      foreach ($monsters as $monster) 
      {
         $ai = $monster['ai'];

         if(!isset($ai['reactions']))
         {
            continue;
         }
      
         $reactions = $ai['reactions'];

         foreach ($reactions as $key => $reaction)
         {
            $effectSource = ['type' => 'reaction', 'id' => $key];
            $idStart = "(m:{$monster['instance_id']}:R:{$key})";

            $eventId = $this->setUpEffectEvents($reaction['effect'], $monster['instance_id'], 'monsters', $effectSource, $idStart);
            
            $reaction['event_id'] = $eventId;

            $encounter['monsters'][$monster['instance_id']]['abilities'][] = $reaction; // not a great way of doing it
         }

      }

      return $encounter;
   }

   private function setUpEffectEvents(string $effect, string $instanceId, string $entityType, array $effectSource, string $idStart)
   {
      $effectData = json_decode($effect, true);
      
      $function = function(array $encounter, array $data) use ($instanceId, $entityType, $effect, $effectSource)
      {
         $effectData = 
         [
            'effect' => $effect, 
            'instance_id' => $instanceId, 
            'entity_type' => $entityType, 
            'effect_source' => $effectSource
         ];

         $encounterService = new EncounterService();
         [$output, $encounter] = $encounterService->effectReader($encounter, $data, $effectData);
         return [$output, $encounter];
      };

      $eventId = $this->EService->listen($effectData['triggers']['trigger'], $function, $idStart);

      return $eventId;
   }


   // 'target_entity' => ['entity_type', 'instance_id'], 
   // 'entity_source' => ['entity_type', 'instance_id' ?? null],
   // 'effect_source' => ['type', 'id']
   // 'payload' => ['damage', 'move_affinity', 'move_type', 'phase' ?? null]
   // $data = ['target', 'entity_source', 'effect_source', 'payload', 'used_trigger']
   private function effectReader(array $encounter, array $data, array $effectData)
   {
      $effectData['effect'] = json_decode($effectData['effect'], true);

      $triggers = $effectData['effect']['triggers'];
      $conditions = $effectData['effect']['conditions'] ?? null;
      $conditionLogic = $effectData['effect']['condition_logic'] ?? 'AND';
      $effects = $effectData['effect']['effects'];
      $execution = $effectData['effect']['execution'];

      $payload = $data['payload'] ?? [];
      $entitySource = $data['entity_source'] ?? null;
      $targetEntity = $data['target_entity'] ?? null;

      $activation = $execution['activation_type'];

      $entity = $encounter[$effectData['entity_type']][$effectData['instance_id']];
      $extraData = ['instance_id' => $effectData['instance_id'], 'entity_type' => $effectData['entity_type'], 'entity' => $entity];

      $totalData = array_merge($data, $extraData);

      $conditionData = 
      [
         'entity' => $totalData['entity'], 
         'entity_type' => $totalData['entity_type'], 
         'move_affinity' => $payload['move_affinity'] ?? null, 
         'move_type' => $payload['move_type'] ?? null,
         'phase' => $payload['phase'] ?? null, 
      ];

      if($conditions == null)
      {$output = true;}
      else
      {
         $output = $this->conditionsReader($conditions, $encounter, $conditionData, $conditionLogic);
      }

      if(!$output)
      {
         if($activation == 'persistent')
         {
            $statusEffects = array_filter($entity['status_effects'], fn($effect) => $effect['effect_source'] != $totalData['effect_source']);
            $encounter[$totalData['entity_type']][$totalData['instance_id']]['status_effects'] = $statusEffects;
         }

         return;
      }

      $effectDatas = 
      [
         'synergy' => false, 
         'effect_target' => $totalData['target'] ?? null,
         'total_entity' => ['entity_type' => $totalData['entity_type'], 'instance_id' => $totalData['instance_id'], 'entity' => $totalData['entity']],
         'target_entity' => $targetEntity,
         'entity_source' => $entitySource,
         'duration' => $execution['duration'] ?? null,
         'payload' => $payload,
         'effect_source' => $effectData['effect_source']
      ];

      [$output, $encounter] = $this->proscessEffect($effects, $encounter, $effectDatas);

      if($activation == 'once' || ($activation == 'persistent' && isset($triggers['update_trigger'])))
      {
         $this->EService->unsubscribe($triggers['trigger'], ''); // get the id of the event
      }

      if(isset($triggers['update_trigger']))
      {
         if($totalData['used_trigger'] == $triggers['update_trigger'])
         {return [$output, $encounter];}

         $entityData = $effectData['instance_id'];
         $ability = $effectData['effect'];

         $function = function(array $encounter, array $data) use ($entityData, $ability)
         {
            $effectData = ['effect' => $ability, 'instance_id' => $entityData['instance_id'], 'entity_type' => $entityData['entity_type']];

            $encounterService = new EncounterService();
            [$output, $encounter] = $encounterService->effectReader($encounter, $data, $effectData);
            return [$output, $encounter];
         };

         $eventIds[] = $this->EService->listen($triggers['update_trigger'], $function);
      }

      return [$output, $encounter];
   }

   // 'target_entity' => ['entity_type', 'instance_id'], 
   // 'entity_source' => ['entity_type', 'instance_id' ?? null],
   // 'payload' => ['damage', 'move_affinity', 'move_type', 'phase' ?? null]
   // 'total_entity' => ['entity_type', 'instance_id', 'entity']
   // 'effect_source' => ['type', 'id']

   // data = ['synergy', 'effect_target', 'total_entity', 'target_entity', 'entity_source', 'duration', 'payload', 'effect_source']
   private function proscessEffect(array $effects, array $encounter, array $data)
   {
      $output = [];

      $entity = $data['total_entity']['entity'];

      foreach ($effects as $effect)
      {
         switch ($effect['type'])
         {
            case 'use_move':
            {
               $move = DB::table('moves')->select(DB::raw("moves.name as move_name, moves.type, moves.id as move_id, moves.power, moves.effect, 
               moves.cost, moves.category, moves.target, affinities.id as affinity_id, affinities.name as affinity_name"))->
               leftJoin('affinities', 'moves.affinity_id', '=', 'affinities.id')->
               where('id', '=', $effect['move_id'])->get();

               $processedMove = $this->processMove($move)[0];
               $moveData = ['synergy' => $data['synergy'], 'entity' => $entity];
               $encounter = $this->MoveExecuter($moveData, $processedMove, $encounter, $data['total_entity']['entity_type']);
               break;
            }
            case 'stat_change':
            {
               $statData = 
               [
                  'target_entity' => $data['target_entity'],
                  'entity_source' => $data['entity_source'],
                  'total_entity' => $data['total_entity'], 
                  'effect_target' => $data['effect_target'],
                  'duration' => $data['duration'], 
                  'effect_source' => $data['effect_source']
               ];
               $encounter = $this->processStatusEffect($effect, $statData, $encounter);
               break;
            }
            case 'flee':
            {
               $encounter['phase'] = 'end_encounter';
               break;
            }
            case 'enable_synergy':
            {
               break;
            }
            case 'damage_modifier':
            {
               break;
            }
            case 'equipment_rule':
            {
               break;
            }
            case 'affinity_change':
            {
               break;
            }
         }
      }

      return [$output, $encounter];
   }

   // 'target_entity' => ['entity_type', 'instance_id'], 
   // 'entity_source' => ['entity_type', 'instance_id' ?? null],
   // 'total_entity' => ['entity_type', 'instance_id', 'entity']
   // 'effect_source' => ['type', 'id']

   // $data = ['target_entity', 'entity_source', 'total_entity', 'effect_target', 'duration', 'effect_source']
   private function processStatusEffect(array $effect, array $data, array $encounter)
   {

      if ($data['effect_source']['type'] == 'move')
      {

      }
      else if ($data['effect_source']['type'] == 'ability')
      {

      }

      $targetEntity = $data['target_entity'] ?? ['entity_type' => $data['total_entity']['entity_type'], 'instance_id' => $data['total_entity']['instance_id']];
      
      $encounter[$targetEntity['entity_type']][$targetEntity['instance_id']]['status_effects'][] =
      [
         'type' => $effect['type'],
         'effect' => $effect,
         'duration' => $data['duration'] ?? null,
         'effect_source' => $data['effect_source']
      ];

      return $encounter;
   }

   private function readStatusEffect(array $effect, array $data)
   {
      $statName = $effect['stat'];

      $entityStat = $data['entity']['total_stats'][$statName];

      $buffStat = $this->changeValues($entityStat, $effect['operator'], $effect['value']);

      if(in_array($statName, ['hp', 'mp']))
      {
         $changedAmount = $buffStat - $entityStat;
         $currentStat = $data['entity']['current_stats'][$statName] + $changedAmount;
      }

      $output = ['total_stats' => [], 'current_stats' => []];

      return $output;
   }

   private function resolveEncounter(array $encounter)
   {
      // 1. Run attempt
      // Check if any hero has selected Run.
      // If the encounter is a boss encounter, heroes cannot escape.
      // Otherwise, calculate the escape chance.
      // If escape is successful, end the encounter.
      // If escape fails, continue resolving the turn.
      // The remaining hero actions are discarded after a failed escape.

      foreach ($encounter['heroes'] as &$hero)
      {$encounter['heroes'][$hero['instance_id']]['selected_action'] = strtolower($hero['selected_action']);}

      $allEntities = array_merge($encounter['heroes'], $encounter['monsters']); // if alle monsters and heroes cant slect a move
      $skipEntities = array_filter($allEntities, fn($entity) => $entity['selected_action'] == 'skip');

      // when all entities skip it ends the encounter
      if(count($skipEntities) == count($allEntities))
      {
         $encounter['phase'] = 'end_encounter';
         return $encounter;
      }

      if(in_array(true, array_map(fn($hero) => $hero['selected_action'] == 'run', $encounter['heroes'])))
      {
         $isBossEncounter = in_array(true, array_map(fn($monster) => $monster['boss'] == true, $encounter['monsters']));

         if(!$isBossEncounter)
         {
            $heroLevels = array_map(fn($hero) => $hero['level'], $encounter['heroes']);
            $averageHeroLevel = array_sum($heroLevels) / count($heroLevels);

            $monsterLevels = array_map(fn($monster) => $monster['level'], $encounter['monsters']);
            $averageMonsterLevel = array_sum($monsterLevels) / count($monsterLevels);

            $roll = random_int(1, 10);

            $escape = ($averageHeroLevel - $averageMonsterLevel) + 7 >= $roll;

            if($escape)
            {
               $encounter['phase'] = 'end_encounter';
               return $encounter;
            }
         }
      }

      // 2. Synergy detection and validation
      // Collect the selected moves from all heroes and monsters.
      // Check whether all participants can afford the HP and MP costs of their original moves.
      // Query the synergy data using the selected move IDs.
      // If a synergy is found for the the selected move ID,
      // Check if the participant are using the corect moves to complete the synergy
      // If all requirements are satisfied, register the synergy.
      // Store the synergy move ID, calculation rules, original move IDs,
      // original targets and participant entity IDs.

      $entities = [];

      foreach (['heroes', 'monsters'] as $entityType) 
      {
         foreach ($encounter[$entityType] as $index => $entity) 
         {
            if (empty($entity['selected_move'])) 
            {continue;}

            $entities[] = 
            [
               'key' => $entityType . ':' . $entity['instance_id'],
               'index' => $index,
               'instance_id' => $entity['instance_id'],
               'entity_type' => $entityType,
               'selected_move' => $entity['selected_move'],
               'participant' => null,
               'synergy_complete' => false
            ];
         }
      }

      $selectedMoveIds = array_unique(array_column($entities, 'selected_move'));

      $synergyPotential = DB::table('synergy_moves')->select("synergy_id")->
      whereIn('synergy_moves.move_id', $selectedMoveIds)->distinct()->pluck('synergy_id')->toArray();
      $registeredSynergies = [];      

      if(!empty($synergyPotential))
      {
         $requirements = DB::table('synergy_moves')->select('id', 'synergy_id', 'move_id', 'participant')->
         whereIn('synergy_id', $synergyPotential)->
         orderBy('id')->get()->groupBy('synergy_id')->toArray();

         $synergyMoves = DB::table('synergies')->select(DB::raw("synergies.id as synergy_id, synergies.move_id as move_id, synergies.rules,
         moves.name as move_name, moves.type, moves.power, moves.effect, moves.cost, moves.category, moves.target, affinities.id as affinity_id, affinities.name as affinity_name"))->
         leftJoin('moves', 'synergies.move_id', '=', 'moves.id')->
         leftJoin('affinities', 'moves.affinity_id', '=', 'affinities.id')->
         whereIn('synergies.id', $synergyPotential)->get()->toArray();

         foreach ($requirements as $synergyId => $synergyRequirements) 
         {
            $allMovesFound = true;
            $matchingEntities = [];

            foreach ($synergyRequirements as $requirement) 
            {
               $moveFound = false;
   
               foreach ($entities as $entity) 
               {
                  if ($entity['selected_move'] == $requirement->move_id) 
                  {
                     $moveFound = true;
                     $matchingEntities[] = ['entity' => $entity, 'requirement' => $requirement];
                  }
               }
   
               if (!$moveFound) 
               {
                  $allMovesFound = false;
                  break;
               }
            }

            if (!$allMovesFound) 
            {continue;}

            if (count($synergyRequirements) === 1)
            {}// #todo add self synergy check/abilities

            $selfEntities = array_filter($matchingEntities, fn($entity) => $entity['requirement']->participant === 'self');
            $otherEntities = array_filter($matchingEntities, fn($entity) => $entity['requirement']->participant !== 'self');

            foreach ($selfEntities as $selfEntity)
            {
               $originalSelfEntity = collect($entities)->firstWhere('key', $selfEntity['entity']['key']);

               if ($originalSelfEntity['synergy_complete'])
               {continue;}

               $totalMoves = count($synergyRequirements);
               $foundMoves = 1;
               $matchedEntities = [$originalSelfEntity];
               $usedEntities = [$originalSelfEntity['key']];

               // check if the candidates are an enemy to self
               foreach ($otherEntities as &$entity)
               {
                  if($originalSelfEntity['entity_type'] != $entity['entity']['entity_type'])
                  { 
                     $entity['entity']['participant'] = 'enemy';
                  }
                  else
                  {
                     $entity['entity']['participant'] = 'ally';
                  }
               }

               unset($entity);

               foreach ($synergyRequirements as $requirement)
               {
                  if ($requirement->participant === 'self')
                  {continue;}

                  $candidates = array_filter($otherEntities, fn($entity) => 
                     $entity['entity']['selected_move'] == $requirement->move_id && 
                     ($entity['entity']['participant'] == $requirement->participant || 'ally_or_enemy' ==  $requirement->participant) && 
                     !$entity['entity']['synergy_complete'] &&
                     !in_array($entity['entity']['key'], $usedEntities));
                  
                  if(!empty($candidates))
                  {
                     $matchedEntity = collect($candidates)->sortBy("entity.instance_id")->first();
                     $usedEntities[] = $matchedEntity['entity']['key'];
                     $matchedEntities[] = $matchedEntity['entity'];
                     $foundMoves++;
                  }
               }

               if($foundMoves == $totalMoves)
               {
                  foreach ($matchedEntities as $entity)
                  {
                     $endKey = $entity['index'];
                     $entities[$endKey]['synergy_complete'] = true;
                  }

                  // reset/update $otherEntities
                  $updatedEntities = [];
                  foreach($matchingEntities as $entity) 
                  {
                     $index = array_search($entity['entity']['key'], array_column($entities, 'key'));
                     $originalEntity = $entities[$index];

                     $updatedEntities[] = ['entity' => $originalEntity, 'requirement' => $entity['requirement']];
                  }

                  $otherEntities = array_filter($updatedEntities, fn($entity) => $entity['requirement']->participant !== 'self');
                  
                  $slectedEntities = array_filter($entities, fn($entity) => in_array($entity['key'], $usedEntities));
                  $sortedEntities = ['heroes' => [], 'monsters' => []];

                  foreach ($slectedEntities as $entity)
                  {
                     $type = $entity['entity_type'];
                     $sortedEntities[$type][] = $encounter[$type][$entity['index']];
                  }

                  if (!empty($sortedEntities['heroes']) && !empty($sortedEntities['monsters']))
                  {$synergyType = 'hero_monster';}
                  elseif (!empty($sortedEntities['heroes']))
                  {$synergyType = 'hero';}
                  else
                  {$synergyType = 'monster';}

                  $registeredSynergies[] =
                  [
                     'participant' => $slectedEntities,
                     'entities' => $sortedEntities,
                     'synergy_move' => collect($synergyMoves)->firstWhere('synergy_id', $synergyId),
                     'synergy_type' => $synergyType,
                     'rules' => []
                  ];
               }

            }

         }

         if(count($registeredSynergies) > 1)
         {
            $order = ['hero_monster', 'hero', 'monster'];
            usort($registeredSynergies, function ($a, $b) use ($order)
            {
               $pos_a = array_search($a['synergy_type'], $order);
               $pos_b = array_search($b['synergy_type'], $order);
               return $pos_a <=> $pos_b;
            });
         }

      }

      // 3. Synergy execution
      // Process registered synergies in the following order: Hero-Monster synergies -> Hero synergies -> Monster synergies.
      // Process the synergy rules using the RuleReader.
      // Before executing each synergy, check whether all participants are alive.
      // If a participant has died, cancel the synergy.
      // If the synergy is cancelled, restore the original moves
      // If the synergy executes successfully, deduct the required costs, 
      // consume the original moves and execute the synergy move.

      if(count($registeredSynergies) > 0)
      {
         foreach ($registeredSynergies as &$synergy)
         {
            $synergy['rules'] = $this->ruleReader($synergy, $encounter);
         }
      }

      foreach ($registeredSynergies as $synergyData)
      {
         $participants = $synergyData['participant'];
         $synergy = $synergyData['synergy_move'];
         $allowSynergy = true;

         foreach ($participants as $participant)
         {
            $entityType = $participant['entity_type'];
            $index = $participant['index'];
            $entity = $encounter[$entityType][$index];

            if ($entity['current_stats']['hp'] <= 0)
            {
               $allowSynergy = false;
               break;
            }

            $move = array_filter($entity['moves'], fn($move) => $move['move_id'] === $entity['selected_move']);
            $cost = $move['cost'] + $synergy->cost;

            if ($entity['selected_action'] == 'attack' && $entity['current_stats']['hp'] <= $cost)
            {
               $allowSynergy = false;
               break;
            }
            elseif ($entity['selected_action'] == 'magic' && $entity['current_stats']['mp'] <= 0)
            {
               $allowSynergy = false;
               break;
            }
         }

         if (!$allowSynergy)
         {continue;}

         foreach ($participants as $participant)
         {
            $entityType = $participant['entity_type'];
            $index = $participant['index'];
            $entity = $encounter[$entityType][$index];

            if ($entity['selected_action'] == 'attack')
            {$encounter[$entityType][$index]['current_stats']['hp'] -= $cost;}
            else if ($entity['selected_action'] == 'magic')
            {$encounter[$entityType][$index]['current_stats']['mp'] -= $cost;}
         }

         $selfEntity = array_first(array_filter($synergyData['participant'], fn($entity) => $entity['requirement']->participant === 'self'));
         $entity = $encounter[$selfEntity['entity_type']][$selfEntity['index']];

         $synergyData['targets'] = $this->processTargeting($entity, $encounter, $selfEntity['entity_type']);
         $synergyData['synergy'] = true;

         $encounter = $this->MoveExecuter($synergyData, $synergy, $encounter, $selfEntity['entity_type']);
         	
         foreach ($participants as $participant)
         {
            $entityType = $participant['entity_type'];
            $index = $participant['index'];

            $encounter[$entityType][$index]['selected_move'] = null;
            $encounter[$entityType][$index]['selected_action'] = 'skip';
         }

      }

      // 4. Entity move execution
      // Process heroes first, followed by monsters.
      // Process entities from left to right, as seen on the screen.
      // For each entity:
      // - Retrieve the selected move and target.
      // - Skip the entity if it is dead.
      // - Skip the move if it has already been consumed by a synergy.
      // - Check whether the entity can still use the move.
      // - If the move cannot be used, skip the action.
      // - Otherwise, deduct the HP or MP cost.
      // - Execute the move using the MoveExecuter.

      $order = ['heroes', 'monsters'];
      usort($entities, function ($a, $b) use ($order)
      {
         $pos_a = array_search($a['entity_type'], $order);
         $pos_b = array_search($b['entity_type'], $order);
         $type_sort = $pos_a <=> $pos_b;

         if ($type_sort !== 0) 
         {return $type_sort;}

         return $a['instance_id'] <=> $b['instance_id'];
      });

      foreach ($entities as $entity)
      {
         $entityType = $entity['entity_type'];
         $index = $entity['index'];
         $completeEntity = $encounter[$entityType][$index];

         $move = array_first(array_filter($completeEntity['moves'], fn($move) => $move['move_id'] === $completeEntity['selected_move']));
         $cost = $move['cost'];

         if($completeEntity['selected_action'] == 'skip' || $completeEntity['current_stats']['hp'] <= 0)
         {continue;}

         if ($completeEntity['selected_action'] == 'attack' && $completeEntity['current_stats']['hp'] > $cost)
         {$encounter[$entityType][$index]['current_stats']['hp'] -= $cost;}
         else if ($completeEntity['selected_action'] == 'magic' && $completeEntity['current_stats']['mp'] > 0)
         {$encounter[$entityType][$index]['current_stats']['mp'] -= $cost;}
         else
         {continue;}

         $encounter = $this->MoveExecuter(['synergy' => false, 'entity' => $completeEntity], $move, $encounter, $entityType);
      }

      // 5. End-of-turn processing
      // Prepare the encounter for the next turn.
      // remove selected_action, selected_move, move_preference and clear targets
      // of alle the monster and heroes

      foreach ($entities as $entity)
      {
         $entityType = $entity['entity_type'];
         $index = $entity['index'];
         
         $encounter[$entityType][$index]['selected_action'] = null;
         $encounter[$entityType][$index]['selected_move'] = null;
         $encounter[$entityType][$index]['move_preference'] = null;

         $encounter[$entityType][$index]['targets'] =
         [
            'selectable' => ['allies' => [], 'enemies' => []], 
            'selected' => ['allies' => [], 'enemies' => []], 
            'target_mode' => null
         ];
      }

      foreach (['heroes' => $encounter['heroes'], 'monsters' => $encounter['monsters']] as $entityType => $entities)
      {
         $partyWipe = true;

         foreach ($entities as $entity)
         {
            if($entity['current_stats']['hp'] != 0)
            {
               $partyWipe = false;
               break;
            }
         }

         if($partyWipe)
         {
            $encounter['phase'] = 'end_encounter';
            return $encounter;
         }
      }

      $encounter['phase'] = 'hero_turn';

      foreach ($encounter['heroes'] as $hero)
      {
         if($hero['current_stats']['hp'] == 0)
         {continue;}

         $encounter['heroes'][$hero['instance_id']]['selected_hero'] = true;
      }

      return $encounter;
   }

   // data = ['synergy', 'rules', 'targets, 'synergy_data', 'entities', 'entity', 'target_mode']
   private function MoveExecuter(array $data, array $move, array $encounter, string $entityType)
   {
      // 1. Determine enemies, allies and move type
      // check wat a enemies or allies is

      if($entityType == 'heroes')
      {
         $allies = $encounter['heroes'];
         $enemies = $encounter['monsters'];
         $allyType = 'heroes';
         $enemyType = 'monsters';
      }
      elseif($entityType == 'monsters')
      {
         $allies = $encounter['monsters'];
         $enemies = $encounter['heroes'];
         $allyType = 'monsters';
         $enemyType = 'heroes';
      }
      else
      {throw new Exception('entity type must be heroes or monsters');}

      $moveType = $move['type'];

      // 2.  Determine whether the move is a synergy move.
      // $data['synergy'] determines whether the move is a synergy.

      
      if($data['synergy'])
      {
         $synergyId = $data['synergy_move']->synergy_id;
         $rules = $data['rules'];
         $targets = $data['targets'];
         $entities = $data['entities'];
         $targetMode = $targets['target_mode'];

         if($targetMode == 'single')
         {
            $targets = $rules['actions']['targets'];
         }
         else // if($targetMode == 'all')
         {
            $targets = $targets['selected'];
         }
      }
      else
      {
         $entities = [$data['entity']];

         if(!isset($data['targets']))
         {
            $targets = $data['entity']['targets']['selected'];
            $targetMode = $data['entity']['targets']['target_mode'];
         }

      }

      // 3. Determine the affected targets.
      // Identify each affected entity using its instance ID.

      $targetedAllies = array_filter($allies, fn($ally) => in_array($ally['instance_id'], $targets['allies']));
      $targetedEnemies = array_filter($enemies, fn($enemy) => in_array($enemy['instance_id'], $targets['enemies']));

      // 4. Determine how the move should be processed.
      // Check the move's effects for:
      // - Healing effect.
      // - Additional effects that should be applied alongside damage.

      if(!empty($move['effect']))
      {
         $moveEffect = json_decode($move['effect'], true);

         // 'target_entity' => ['entity_type', 'instance_id'], 
         // 'entity_source' => ['entity_type', 'instance_id' ?? null],
         // 'total_entity' => ['entity_type', 'instance_id', 'entity']
         // 'effect_source' => ['type', 'id']

         // $effectData = ['target_entity', 'entity_source', 'total_entity', 'effect_target', 'duration', 'effect_source']

         $effectData = 
         [
            'effect_target' => ['allies' => $targetedAllies, 'enemies' => $targetedEnemies], 
            'total_entity' => ['entity_type' => $entityType, 'instance_id' => $data['entity']['instance_id'] ?? null, 'entity' => $data['entity']],
            'target_entity' => null,
            'entity_source' => ['entity_type' => $entityType, 'instance_id' => $data['entity']['instance_id'] ?? null],
            'duration' => $moveEffect['duration'] ?? null,
            'effect_source' => ['type' => 'move', 'id' => $move['move_id']]
         ];

         $encounter =$this->processStatusEffect($moveEffect, $effectData, $encounter);
      }

      // A move with 0 Power does not perform damage calculations.
      // It only applies its specified effects.

      // 5. Calculate the move's offensive stat.
      // Attack moves use the user's Attack stat.
      // Magic moves use the user's Magic stat.
      // Piercing moves use the highest offensive stat of the user (Attack or Magic).

      if($move['power'] > 0)
      {
         if($data['synergy'])
         {$offensiveStat = $data['synergy_data']['rules']['total_state'];}
         else if($moveType == 'attack')
         {$offensiveStat = $data['entity']['total_stats']['attack'];}
         elseif($moveType == 'magic')
         {$offensiveStat = $data['entity']['total_stats']['magic'];}
         elseif($moveType == 'piercing')
         {$offensiveStat = max($data['entity']['total_stats']['attack'], $data['entity']['total_stats']['magic']);}
      }

      // 6. Calculate damage for each target.
      // Base Damage = Offensive Stat × Move Power × Affinity Multiplier
      // Determine Effective Defense:
      // - Attack: Target Defense.
      // - Magic: Target Defense × 0.5.
      // - Piercing: 0 Defense.

      if($moveType == 'attack')
      {
         $defenseMultiplier = 1;
      }
      elseif($moveType == 'magic')
      {
         $defenseMultiplier = 0.5;
      }
      elseif($moveType == 'piercing')
      {
         $defenseMultiplier = 0;
      }
      else
      {throw new Exception('move type not found: ' . $moveType);}

      if($move['power'] <= 0)
      {return $encounter;}

      $affinityMultipliers = DB::table('affinity_relationships')->select(DB::raw("affinity_id, target_affinity_id, multiplier"))->
      where('affinity_id', '=', $move['affinity']['affinity_id'])->get();

      foreach ([$allyType => $targetedAllies, $enemyType => $targetedEnemies] as $targetKey => $targetType)
      {

         foreach ($targetType as $entity)
         {
            $affinityId = null;

            foreach ($entity['equipment'] as $equipment)
            {
               if(isset($equipment['affinity']['affinity_id']))
               {
                  $affinityId = $equipment['affinity']['affinity_id'];
                  break;
               }
            }

            $affinityId = $affinityId ?? $entity['affinity']['affinity_id'];

            $affinityMultiplier = $affinityMultipliers->filter(fn($affinity) => $affinity->target_affinity_id == $affinityId);
            $affinityMultiplier = count($affinityMultiplier) != 0 ? $affinityMultiplier->first()->multiplier : 1;
            $damage = round(($offensiveStat * $move['power'] * $affinityMultiplier) - ($entity['total_stats']['defense'] * $defenseMultiplier));

            $damage = $entity['current_stats']['hp'] >= $damage ? $damage : $entity['current_stats']['hp'];
            $damage = $damage > 1 ? $damage : 1;

            $current_hp = $encounter[$targetKey][$entity['instance_id']]['current_stats']['hp'];

            $eventData = 
            [
               'target' => ['entity_type' => $targetKey, 'instance_id' => $entity['instance_id']], 
               'source' => ['entity_type' => $entityType, 'instance_id' => $data['entity']['instance_id'] ?? null],
               'payload' => ['damage' => $damage, 'move_affinity' => $move['affinity']['affinity_name'], 'move_type' => $moveType, 'phase' => $data['entity']['phase'] ?? null]
            ];
            
            [$output, $encounter] = $this->useEventContext($encounter, 'taking_damage', $eventData);


            $current_hp -= $damage;
            $current_hp = $current_hp > $entity['total_stats']['hp'] ? $entity['total_stats']['hp'] : $current_hp;

            $current_hp = 0 > $current_hp ? 0 : $current_hp;

            $encounter[$targetKey][$entity['instance_id']]['current_stats']['hp'] = $current_hp;
         }
      }
      

      // Do not calculate Affinity Multipliers or Effective Defense for healing moves.

      // 7. Apply additional move effects.
      // Process any additional effects defined in move.effect.
      // These can include status Stat modifications, Damage reduction.
      // Store the applied effects in entity['effects'] in $encounter.

      return $encounter;
   }

   // $data = ['synergy', 'entities', 'participant']
   private function ruleReader(array $synergyData, array $encounter)
   {
      // - calculation: Determines how the synergy's stats are calculated.
      // - actions: Contains additional rules.
      $rules = json_decode($synergyData['synergy']['rules'], true);

      // Process calculation rules.
      // Retrieve the participating entities and their current stats.
      // Determine which stat should be used.
      // Determine the calculation method.

      $calculation = $rules['calculation'];
      $calculationMethod = $calculation['method'];
      $entities = array_merge($synergyData['entities']['heroes'], $synergyData['entities']['monsters']);
      $usedStats = collect($entities)->pluck('total_stats.'.$calculation['stat'])->toArray();
      
      // Possible calculation methods:
      // - average: Calculate the average stat of all participants.
      // - highest: Use the highest stat among participants.
      // - lowest: Use the lowest stat among participants.
      // - added: Add together the stats of all participants.
      if($synergyData['participant'] != 1)
      {
         switch($calculationMethod)
         {
            case 'average':
            {
               $totalState = round(array_sum($usedStats) / count($usedStats));
               break;
            }
            case 'highest':
            {
               $totalState = max($usedStats);
               break;
            }
            case 'lowest':
            {
               $totalState = min($usedStats);
               break;
            }
            case 'added':
            {
               $totalState = array_sum($usedStats);
               break;
            }
         }
      }
      else
      {
         $totalState = array_first($usedStats);
      }

      $output = ['total_state' => $totalState];

      if(!empty($rules['actions']))
      {
         $selfEntity = array_first(array_filter($synergyData['participant'], fn($entity) => $entity['requirement']->participant === 'self'));
         $entity = array_first(array_filter($synergyData['entities'][$selfEntity['entity']['entity_type']], fn($entity) => $entity['instance_id'] === $selfEntity['entity']['instance_id']));
         $data = ['entity_type' => $selfEntity['entity']['entity_type'], 'synergy' => $synergyData['synergy']['move_id'], 'entity' => $entity];

         $output['actions'] = $this->actionsReader($rules['actions'], $data, $encounter);
      }

      return $output;
   }
   
   private function AiReader(array $monster, array $encounter)
   {
      // check if the monster is a boss.
      // if it is, determine which phase the boss is currently in
      // The boss's current phase determines which moves it can use,
      // and its move_selection type

      $AI = $monster['ai'];

      if($monster['boss'])
      {
         $phases = $AI['phases'];

         foreach ($phases as $phase)
         {
            $conditionLogic = $phase['condition_logic'] ?? 'AND';
            $data = ['entity' => $monster, 'entity_type' => 'monsters', 'phase' => null];

            $condition = $this->conditionsReader($phase['conditions'], $encounter, $data, $conditionLogic);

            if($condition)
            {
               $selectPhase = $phase;
               break;
            }
         }

         if(!isset($selectPhase))
         {throw new Exception('phase not found');}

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

         return $monster;
      }

      // first check if ai strategy conditions 
      // a ai strategy can be a wat to target or a move it use
      // if multiple triger take the one with the highest priorty of eath type (move/target)
      // if the 2 are incompatible use the move and pick a target based on the moves type
      // ai strategy has more priorty then ai move_selection

      if(isset($AI['strategies']))
      {
         $strategies = $AI['strategies'];

         foreach ($strategies as $strategy)
         {
            $condition = true;
            
            if(isset($strategy['conditions']))
            {
               $conditionLogic = $strategy['condition_logic'] ?? 'AND';
               $data = ['entity' => $monster, 'entity_type' => 'monsters', 'phase' => $monster['phase'] ?? ''];
               $condition = $this->conditionsReader($strategy['conditions'], $encounter, $data, $conditionLogic);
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
                  $targetAction = collect($actions)->where('strategy_type', '=', 'target')->first();
               }
               
               if(!isset($movesAction))
               {
                  $movesAction = collect($actions)->where('strategy_type', '=', 'move')->first();
               }
            }

            foreach ([$targetAction, $movesAction] as $action)
            {
               if(isset($action))
               {
                  $data = ['entity_type' => 'monsters', 'synergy' => null, 'entity' => $monster];
                  $monster = $this->actionsReader($action, $data, $encounter);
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

      $moveTarget = $this->processTargeting($monster, $encounter, 'monsters');
      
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
   
   // $data = ['entity', 'entity_type', 'phase', 'affinity_name'];
   private function conditionsReader(array $conditions, array $encounter, array $data, string $conditionLogic = 'AND')
   {
      foreach ($conditions as $condition) 
      {
         $entity = $data['entity'];
         $allies = $encounter[$data['entity_type']];

         $conditionType = $condition['type'];
         switch ($conditionType)
         {
            case "move_type": // Attack, Magic, Piercing
            {
               $result = $entity['move_type'] == $condition['move_type'];
               break;
            }
            case "move_affinity": // fire, water, nature, none, metal
            {
               $result = $data['affinity_name'] == $condition['move_affinity'];
               break;
            }
            case "same_type_allies_alive":
            {
               $amount = count(array_filter($allies, fn($ally) => $ally['entity_id'] == $entity['entity_id'] && $ally['current_stats']['hp'] > 0));
               $result = ($amount >= 2) == $condition['value'];
               break;
            }
            case "stat_threshold": // hp_percent, mp_percent, hp, mp, attack, magic, defense
            {
               $statName = $condition['stat'];

               if(in_array($statName, ['hp_percent', 'mp_percent'])) // percentage stats
               {
                  $statType = explode('_', $statName)[0];
                  $current = $entity['current_stats'][$statType];
                  $total = $entity['total_stats'][$statType];

                  $stat = $current / $total * 100;
               }
               else // regular stats
               {$stat = $entity['total_stats'][$statName];}
               
               $result = $this->compareValues($stat, $condition['operator'], $condition['value']);
               break;
            }
            case "turn_count": // string
            {
               $result = $this->compareValues($encounter['turn'], $condition['operator'], $condition['value']);
               break;
            }
            case "phase": // string
            {
               $result = $data['phase'] == $condition['phase_name'];
               break;
            }
            case "party_level": // int
            {
               $partyLevels = array_map(fn($ally) => $ally['level'], $allies);
               $averagePartyLevel = array_sum($partyLevels) / count($partyLevels);

               $result = $this->compareValues($averagePartyLevel, $condition['operator'], $condition['value']);
               break;
            }
            case "monster_defeat_count": // int
            {
               $defeatedMonster = DB::table('player_defeated_monsters')
               ->where('model_monster_id', '=', $condition['monster_id'])
               ->where('player_id', '=', session()->get('player'))->first();

               $amount = $defeatedMonster->amount ?? 0;

               $result = $this->compareValues($amount, $condition['operator'], $condition['value']);
               break;
            }
            case "gold_amount": // int
            {
               $player = DB::table('players')
               ->where('user_id', '=', session()->get('player'))->first();

               $result = $this->compareValues($player->gold, $condition['operator'], $condition['value']);
               break;
            }
            default:
            {throw new Exception('condition type not found: ' . $conditionType);}
         }

         // AND every condition must be true.
         if ($conditionLogic == "AND" && !$result)
         {return false;}

         // OR one condition must be true.
         if ($conditionLogic == "OR" && $result)
         {return true;}
         
      }

      if($conditionLogic == "AND")
      {return true;}
      if($conditionLogic == "OR")
      {return false;}
   }

   // data = ['synergy', 'entity_type']
   private function actionsReader(array $actions, array $data, array $encounter)
   {
      $entity = $data['entity'];

      if($data['synergy'] != null)
      {$entity['selected_move'] = $data['synergy'];}
      

      $output = [
         'targets' => null, 
         'selected_action' => null, 
         'selected_move' => null, 
         'move_preference' => null
      ];

      if($entity['entity_type'] == 'heroes')
      {
         $allies = $encounter['heroes'];
         $enemies = $encounter['monsters'];
      }
      elseif($entity['entity_type'] == 'monsters')
      {
         $allies = $encounter['monsters'];
         $enemies = $encounter['heroes'];
      }

      foreach ($actions as $action)
      {
         $actionType = $action['type'];
         switch ($actionType)
         {
            case "stat_target": 
            {
               $targetes = $this->processTargeting($entity, $encounter, $data['entity_type'], $action['target']);
               $statName = $action['stat']; // (current_hp, current_mp, hp, mp, attack, magic, defense)
               if(in_array($statName, ['current_hp', 'current_mp']))
               {
                  $statType = explode('_', $statName)[1];
                  $sortState = 'current_stats';
               }
               else
               {
                  $statType = $statName;
                  $sortState = 'total_stats';
               }

               $measure = $action['stat_measure']; // (lowest, highest)
               $filteredAllies = array_filter($allies, fn($ally) => in_array($ally['instance_id'], $targetes['selectable']['allies']) && $ally['current_stats']['hp'] > 0);
               $filteredEnemies = array_filter($enemies, fn($enemy) => in_array($enemy['instance_id'], $targetes['selectable']['enemies']) && $enemy['current_stats']['hp'] > 0);   

               $entities = array_merge($filteredAllies, $filteredEnemies);
               $sort = collect($entities)->sortBy($sortState . "." . $statType); 

               if($measure == 'lowest')
               {$targetEntity = $sort->first();}
               else if ($measure == 'highest')
               {$targetEntity = $sort->last();}
               else 
               {throw new Exception('Invalid measure: ' . $measure);}

               $entityType = $targetEntity['entity_type'] == 'monster' ? 'allies' : 'enemies';
               $output['targets'] = ['target' => $targetEntity['instance_id'], 'entityType' => $entityType];

               break;
            }
            case "move_preference":
            {
               $output['move_preference'] = $action['value'];
               break;
            }
            case "use_move":
            {
               $move = array_first(array_filter($entity['moves'], fn($move) => $move['move_id'] == $action['move_id']));
               $moveType = $move['type'];

               $moveallowed = false;

               if($moveType == 'attack' )
               {
                  if($move['cost'] < $entity['current_stats']['hp'])
                  {$moveallowed = true;}
               }
               else if($moveType == 'magic')
               {
                  if(0 < $entity['current_stats']['mp'])
                  {$moveallowed = true;}
               }
               else 
               {
                  $moveallowed = true;
               }

               if($moveallowed)
               {
                  $output['selected_action'] = $moveType;
                  $output['selected_move'] = $move['move_id'];
               }
               
               break;
            }
            
         }
      }

      // if the entity has a selected move and there are selected target(s).
      // check if the target and the move are compatible, if not clear the selectable targets
      if($data['synergy'] != null &&
         $output['selected_move'] != null && 
         isset($output['targets']['target']))
      {
         $moveTarget = $this->processTargeting($entity, $encounter, $data['entity_type'])['selectable'];
         $actionTarget = $entity['targets']['selectable'];
         
         $allyId = array_filter($moveTarget['allies'], fn($ally) => in_array($ally, $actionTarget['allies']));
         $enemyId = array_filter($moveTarget['enemies'], fn($enemy) => in_array($enemy, $actionTarget['enemies'])); 

         $entityId = array_merge($allyId, $enemyId);

         if($entityId == [])
         {$output['targets'] = null;}
      }

      return $output;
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

   private function compareValues(int|float $value1, string $operator, int|float $value2)
   {
      return match ($operator) 
      {
         '==' => $value1 == $value2,
         '!=' => $value1 != $value2,
         '<'  => $value1 < $value2,
         '<=' => $value1 <= $value2,
         '>'  => $value1 > $value2,
         '>=' => $value1 >= $value2,
         default => throw new Exception('Invalid comparison operator: ' . $operator),
      };
   }

   private function changeValues(int|float $value1, string $operator, int|float $value2)
   {
      return match ($operator) 
      {
         '*' => $value1 * $value2,
         '/' => $value1 / $value2,
         '+'  => $value1 + $value2,
         '-' => $value1 - $value2,
         default => throw new Exception('Invalid comparison operator: ' . $operator),
      };
   }
}
