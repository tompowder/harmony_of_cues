<?php

namespace App\Services\encounter;

use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\encounter\EncounterService;
use App\Services\MenuService;
use App\Services\EventService;

class ResolveEncounterService
{
    private MenuService $MenuService;
    private EventService $EventService;
    private EncounterService $EncounterService;

    function __construct(MenuService $MenuService, EventService $EventService) 
    {
        $this->MenuService = $MenuService;
        $this->EventService = $EventService;
        $this->EncounterService = new EncounterService();
    }

    public function resolveEncounter(array $encounter)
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
            Log::info("end the encounter no move can be made");
            $encounter['phase'] = 'end_encounter';
            return $encounter;
        }

        if(in_array(true, array_map(fn($hero) => $hero['selected_action'] == 'run', $encounter['heroes'])))
        {
            Log::info("check if the hero(es) can run away");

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
                    Log::info("successfully escaped");
                    $encounter['phase'] = 'end_encounter';
                    return $encounter;
                }
            }

            Log::info("failed to escaped");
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

        Log::info("check for synergies");

        if(!empty($synergyPotential))
        {
            Log::info("potential synergy found");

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

                // check if a self synergy can be trigered
                if (count($synergyRequirements) === 1)
                {
                    $selfSynergyEntity = $encounter[$entity['entity_type']['instance_id']];

                    $data['synergy_id'] = $synergyId;

                    $output = $this->EncounterService->readStatusEffect($selfSynergyEntity, 'enable_synergy', $data);
                    if(!$output)
                    {continue;}
                }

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

                        $synergyData = collect($synergyMoves)->firstWhere('synergy_id', $synergyId);

                        Log::info("synergy confirmed {$synergyData->move_name}");

                        $registeredSynergies[] =
                        [
                            'participant' => $slectedEntities,
                            'entities' => $sortedEntities,
                            'synergy_move' => $synergyData,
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

            $synergyData['targets'] = $this->EncounterService->processTargeting($entity, $encounter, $selfEntity['entity_type']);
            $synergyData['synergy'] = true;

            Log::info("execut synergy {$synergy->move_name}");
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

            $moveUserName = $completeEntity['entity_name'];
            Log::info("{$moveUserName} uses move {$move['move_name']}");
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

        $encounter = $this->EncounterService->updateTurnDuration($encounter);

        [$output, $encounter] = $this->EventService->dispatch('turn_end', $encounter);

        return $encounter;
    }

    // data = ['synergy', 'rules', 'targets, 'synergy_data', 'entities', 'entity', 'target_mode']
    public function MoveExecuter(array $data, array $move, array $encounter, string $userEntityType)
    {
        // 1. Determine enemies, allies and move type
        // check wat a enemies or allies is

        if($userEntityType == 'heroes')
        {
            $allies = $encounter['heroes'];
            $enemies = $encounter['monsters'];
            $allyType = 'heroes';
            $enemyType = 'monsters';
        }
        elseif($userEntityType == 'monsters')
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
            $entities = ['heroes' => [], 'monsters' => []];

            $entities[$userEntityType][] = $data['entity'];            

            if(!isset($data['targets']))
            {
                $targets = $data['entity']['targets']['selected'];
                $targetMode = $data['entity']['targets']['target_mode'];
            }

        }

        // update the status of the move/synergy user
        foreach (['heroes', 'monsters'] as $entityType) 
        {
            foreach ($entities[$entityType] as $entity) 
            {
                $this->EncounterService->readStatusEffect($entity, 'stat_change');
                $this->EncounterService->readStatusEffect($entity, 'affinity_change');

                $encounter[$entityType][$entity['instance_id']] = $entity;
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

        if(!empty($move['move_effect']))
        {
            $moveEffect = json_decode($move['move_effect'], true);

            // 'entity_source' => ['entity_type', 'instance_id' ?? null],
            // 'effect_target' => ['allies', 'enemies'], 
            // 'effect_source' => ['type', 'id']

            // $effectData = [ 'entity_source', 'effect_target', 'effect_source', 'duration']

            $effectData = 
            [
                'entity_source' => ['entity_type' => $userEntityType, 'instance_id' => $data['entity']['instance_id'] ?? null],
                'effect_target' => $targets, 
                'effect_source' => ['type' => 'move', 'id' => $move['move_id']],
                'activation' => 'none',
                'duration' => $moveEffect['duration'] ?? null,
            ];

            Log::info("applied a effect");
            $encounter = $this->EncounterService->processStatusEffect($moveEffect, $effectData, $encounter);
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

        if($move['power'] <= 0)
        {return $encounter;}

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

        $affinityMultipliers = DB::table('affinity_relationships')->select(DB::raw("affinity_id, target_affinity_id, multiplier"))->
        where('affinity_id', '=', $move['affinity']['affinity_id'])->get();

        foreach ([$allyType => $targetedAllies, $enemyType => $targetedEnemies] as $targetKey => $targetType)
        {

            foreach ($targetType as $entity)
            {
                // update the status of the target
                $this->EncounterService->readStatusEffect($entity, 'stat_change');
                $this->EncounterService->readStatusEffect($entity, 'affinity_change');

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

                // Do not calculate Affinity Multipliers or Effective Defense for healing moves.
                if(($move['effect']['type'] ?? null) == 'healing')
                {
                    $damage = -($offensiveStat * $move['power']);

                    $current_hp = $encounter[$targetKey][$entity['instance_id']]['current_stats']['hp'];

                    $eventData = 
                    [
                        'synergy' => $data['synergy'],
                        'target' => ['entity_type' => $targetKey, 'instance_id' => $entity['instance_id']], 
                        'source' => ['entity_type' => $userEntityType, 'instance_id' => $data['entity']['instance_id'] ?? null],
                        'payload' => ['damage' => $damage, 'move_affinity' => $move['affinity']['affinity_name'], 'move_type' => $moveType, 'phase' => $data['entity']['phase'] ?? null]
                    ];

                }
                else
                {
                    $damage = round(($offensiveStat * $move['power'] * $affinityMultiplier) - ($entity['total_stats']['defense'] * $defenseMultiplier));

                    $damage = $entity['current_stats']['hp'] >= $damage ? $damage : $entity['current_stats']['hp'];
                    $damage = $damage > 1 ? $damage : 1;

                    $current_hp = $encounter[$targetKey][$entity['instance_id']]['current_stats']['hp'];

                    $eventData = 
                    [
                        'synergy' => $data['synergy'],
                        'target' => ['entity_type' => $targetKey, 'instance_id' => $entity['instance_id']], 
                        'source' => ['entity_type' => $userEntityType, 'instance_id' => $data['entity']['instance_id'] ?? null],
                        'payload' => ['damage' => $damage, 'move_affinity' => $move['affinity']['affinity_name'], 'move_type' => $moveType, 'phase' => $data['entity']['phase'] ?? null]
                    ];

                    [$output, $encounter] = $this->EventService->useEventContext($encounter, 'taking_damage', $eventData);

                    if(!empty($output['values']))
                    {$damage = $output['values']['damage'];}
                }

                
                $damageSource = ($data['entity'] ?? 'synergy') == 'synergy' ?: "{$data['entity']['entity_type']} {$data['entity']['instance_id']} {$data['entity']['entity_name']}";
                $damageTarget = "{$entity['entity_type']} {$entity['instance_id']} {$entity['entity_name']}";

                Log::info("{$damageSource} did {$damage} to {$damageTarget}");

                $new_hp = $current_hp - $damage;
                $new_hp = $new_hp > $entity['total_stats']['hp'] ? $entity['total_stats']['hp'] : $new_hp;

                $new_hp = 0 > $new_hp ? 0 : $new_hp;

                $entity['current_stats']['hp'] = $new_hp;
                $encounter[$targetKey][$entity['instance_id']] = $entity;

                Log::info("{$damageTarget} hp is form {$current_hp} to {$new_hp}");

                [$output, $encounter] = $this->EventService->useEventContext($encounter, 'hp_changed', $eventData);

                if($new_hp == 0)
                {
                    [$output, $encounter] = $this->EventService->dispatch('ally_defeated', $encounter);
                }
            }
        }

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

            $output['actions'] = $this->EncounterService->actionsReader($rules['actions'], $data, $encounter);
        }

        return $output;
    }
}