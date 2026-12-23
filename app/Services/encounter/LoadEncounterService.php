<?php

namespace App\Services\encounter;

use App\Services\MenuService;
use App\Services\MapService;
use App\Services\EventService;
use Dom\Entity;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LoadEncounterService
{
    private MenuService $MenuService;
    private EventService $EventService;
    private EncounterHeroService $HeroService;
    private AbilityService $AbilityService;
    private DisplayEncounterService $DisplayService;
    private ResolveEncounterService $ResolveService;

    function __construct() 
    {
        $this->MenuService = new MenuService();
        $this->EventService = new EventService();
        $this->ResolveService = new ResolveEncounterService($this->MenuService, $this->EventService);
        $this->AbilityService = new AbilityService($this->MenuService, $this->EventService);
        $this->DisplayService = new DisplayEncounterService();
        $this->HeroService = new EncounterHeroService($this->MenuService);
    }

    public function loadEncounter()
    {
        $player = session()->get('player');

        Log::info('start encounter');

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
        where('encounter_monsters.encounter_id', '=', 4)->get(); // $encounter->id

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

        Log::info('monster(s)');

        foreach($monsters as $monster)
        {
            $completeMonster = ['monsterData' => $monster, 'monsterEquipment' => null, 'monsterMoves' => null];

            Log::info($monster->monster_name);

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

        $dialogue = $this->MenuService->processDialogue(['type' => 'encounter' ,'id' => 'encounter_start'], ['monster' => $monsterNames]);

        $encounter = 
        [
            'heroes' => $heroes,
            'monsters' => $monsters,
            'turn' => 1,
            'phase' => 'hero_turn'
        ];

        $encounter = $this->HeroService->selectNextHero($encounter, -1);
        $encounter = $this->AbilityService->processAbilities($encounter);
        $encounter = $this->AbilityService->processReactions($encounter);

        [$output, $encounter] = $this->EventService->dispatch('encounter_start', $encounter);

        session(
        [
            'encounter' => $encounter,
            'dialogue' => $dialogue
        ]);

        return $this->DisplayService->displayEncounter($encounter['monsters'], $encounter['heroes'], $dialogue);
    }

    public function loadHeroes(object $player)
    {
        $totalheroData = array();

        Log::info('hero(es)');

        $heroes = DB::table('saved_heroes')->select(DB::raw("level_schemas.id as level_id, level_schemas.max_hp, level_schemas.max_mp, level_schemas.max_attack, level_schemas.max_magic, level_schemas.max_defense,
        hero_stat_points.stat_points_hp, hero_stat_points.stat_points_mp, hero_stat_points.stat_points_attack, hero_stat_points.stat_points_magic, hero_stat_points.stat_points_defense,
        saved_heroes.level, saved_heroes.xp, saved_heroes.id as hero_id, affinities.id as affinity_id, affinities.name as affinity_name, abilities.id as ability_id, abilities.name as ability_name, abilities.effect, abilities.activation_scope, entities.name as hero_name, entities.id as entity_id" ))->
        leftJoin('model_heroes', 'saved_heroes.model_hero_id', '=', 'model_heroes.id')->
        leftJoin('entities', 'model_heroes.entity_id', '=', 'entities.id')->
        leftJoin('level_schemas', 'entities.level_schema_id', '=', 'level_schemas.id')->
        leftJoin('affinities', 'entities.affinity_id', '=', 'affinities.id')->
        leftJoin('abilities', 'entities.ability_id', '=', 'abilities.id')->
        leftJoin('hero_stat_points', 'saved_heroes.hero_stat_point_id', '=', 'hero_stat_points.id')->
        where('saved_heroes.player_id', '=', $player->id)->get();

        foreach($heroes as $hero)
        {
            Log::info($hero->hero_name);

            $totalhero = ['heroData' => $hero, 'heroEquipment' => null, 'heroMoves' => null];

            $heroEquipment = DB::table('equipment_saved_hero')->select(DB::raw("equipment.id as equipment_id, equipment.name as equipment_name, equipment.type, equipment.move_id,
            affinities.id as affinity_id, affinities.name as affinity_name, abilities.id as ability_id, abilities.name as ability_name, abilities.effect, abilities.activation_scope,
            equipment.boost_hp, equipment.boost_mp, equipment.boost_attack, equipment.boost_magic, equipment.boost_defense"))->
            leftJoin('inventories', 'equipment_saved_hero.id', '=', 'inventories.equipment_id')->
            leftJoin('equipment', 'inventories.equipment_id', '=', 'equipment.id')->
            leftJoin('affinities', 'equipment.affinity_id', '=', 'affinities.id')->
            leftJoin('abilities', 'equipment.ability_id', '=', 'abilities.id')->
            where('equipment_saved_hero.saved_hero_id', '=', $hero->hero_id)->
            where('inventories.player_id', '=', $player->id)->get();

            $totalhero['heroEquipment'] = $heroEquipment;
            //$weaponMoves = $heroEquipment->map(fn($Equipment) => $Equipment->move_id)->toArray();

            $heroMoves = DB::table('move_saved_heroes')->select(DB::raw('move_saved_heroes.slot, move_saved_heroes.source, moves.name as move_name, moves.type, 
            moves.id as move_id, moves.power, moves.effect, moves.cost, moves.category, moves.target, affinities.id as affinity_id, affinities.name as affinity_name'))->
            leftJoin('moves', 'move_saved_heroes.move_id', '=', 'moves.id')->
            leftJoin('affinities', 'moves.affinity_id', '=', 'affinities.id')->
            where('saved_heroes_id', '=', $hero->hero_id)->get();
            //orwhereIn('moves.id', $weaponMoves)->get();

            $totalhero['heroMoves'] = $heroMoves;
            $totalheroData[] = $totalhero;
        }

        return $this->processHero($totalheroData);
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
                'buffed_stats' => [],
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
            $hero['buffed_stats'] = $stats['buffed_stats'];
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
                'buffed_stats' => [],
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
            $monster['buffed_stats'] = $stats['buffed_stats'];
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

    public function processMove(object $rawDataMove)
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
            'buffed_stats' => 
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

    public function handleInput(array $offset) // offset has x and y and these can be 0, 1, -1
    {
        Log::info('');

        [$encounter, $coordinates] = $this->getEncounterState($offset);

        $phase = $encounter['phase'];

        if($phase == 'hero_turn')
        {
            Log::info('start phase hero_turn');

            [$encounter, $coordinates] = $this->HeroService->processEncounterInput($encounter, $coordinates, $offset);

            $phase = $encounter['phase'];
        }

        $encounter = $this->AbilityService->processAbilities($encounter);
        $encounter = $this->AbilityService->processReactions($encounter);
        
        if($phase == 'monster_turn')
        {
            Log::info('start phase monster_turn');

            foreach($encounter['monsters'] as &$monster)
            {
                $monster = new EncounterMonsterService()->AiReader($monster, $encounter);
            }

            $phase = 'resolve_turn';
        }

        if($phase == 'resolve_turn')
        {
            Log::info('resolve_turn');

            $encounter = $this->ResolveService->resolveEncounter($encounter);

            $phase = $encounter['phase'];
            $encounter['turn']++;
        }

        if($phase == 'end_encounter')
        {
            Log::info('end_encounter');
            return new EndEncounterService()->endEncounter($encounter);
        }

        session(
        [
            'menu_x' => $coordinates["x"],
            'menu_y' => $coordinates["y"],
            'dialogue' => $this->MenuService->dialogue,
            'encounter' => 
            [
                'heroes' => $encounter['heroes'],
                'monsters' => $encounter['monsters'],
                'turn' => $encounter['turn'],
                'phase' => $encounter['phase'],
            ]
        ]);

        $data = $this->DisplayService->displayEncounter($encounter['monsters'], $encounter['heroes'], $this->MenuService->dialogue, $coordinates);

        return $data;
    }

    private function getEncounterState(array $offset)
    {
        $encounter = session()->get('encounter');
        $this->MenuService->dialogue = session()->get('dialogue') ?? '';
        
        $hero = array_first(array_filter($encounter['heroes'], fn($hero) => $hero['selected_hero'] == true));
        
        // get the dimensions of the heroes options menu
        if($hero['selected_move'] !== null) // gets the dimensions for the target menu
        {
            $targetes = new EncounterService()->processTargeting($hero, $encounter, 'heroes');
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
            $options = array_values(new DisplayEncounterService()->getHeroOptions($hero));
            $options = $options === [] ? [null, null, null] : $options; // if the hero does not have that type of move
            $options = array_chunk($options, 2);
            $options = array_map(fn (array $row) => array_pad($row, 2, null), $options); 
        }
        
        $coordinates = $this->MenuService->clampCoordinates($options, $offset);

        return [$encounter, $coordinates];
    }
    
}