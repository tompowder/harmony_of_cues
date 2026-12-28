<?php

namespace App\Services\encounter;

use App\Services\MenuService;
use App\Services\MapService;
use App\Services\EventService;
use Dom\Entity;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EncounterService
{

    public function processTargeting(array $entity, array $encounter, string $entityType, string $target = '')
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

    // $data = ['entity', 'entity_type', 'phase', 'affinity_name'];
    public function conditionsReader(array $conditions, array $encounter, array $data, string $conditionLogic = 'AND')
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
    public function actionsReader(array $actions, array $data, array $encounter)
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


    public function effectTarget(string $target, array $data, array $entity, string $entityType, array $encounter)
    {
        $targetEntities = ['allies' => [], 'enemies' => []];

        $targetEnemies =  $entityType != 'monsters' ? $encounter['monsters'] : $encounter['heroes'];
        $targetAllies =  $entityType == 'monsters' ? $encounter['monsters'] : $encounter['heroes'];

        switch ($target)
        {
            case 'random_enemy':
            {
                $roll = random_int(1, count($targetEnemies)) - 1;

                $targetEntities['enemies'][] = $targetEnemies[$roll]['instance_id'];
            }
            case 'random_ally':
            {
                $roll = random_int(1, count($targetAllies)) - 1;

                $targetEntities['allies'][] = $targetAllies[$roll]['instance_id'];
            }
            case 'attacker':
            {
                $targetEntities['enemies'][] = $data['target_entity']['instance_id'];
            }
            default:
            {
                $output = $this->processTargeting($entity, $encounter, $entityType, $target);

                $targetEntities = $output['selectable'];
            }

        }

        return $targetEntities;
    }

    // 'entity_source' => ['entity_type', 'instance_id' ?? null], ('total_entity') 
    // 'effect_target' => ['allies', 'enemies'], ('effect_target' will have 'target_entity')
    // 'effect_source' => ['type', 'id']

    // $data = ['entity_source', 'effect_target', 'effect_source', 'duration']
    public function processStatusEffect(array $effect, array $data, array $encounter)
    {

        foreach (['heroes', 'monsters'] as $entityType)
        {
            $targetEntities = $data['entity_source']['entity_type'] == $entityType ? $data['effect_target']['allies'] : $data['effect_target']['enemies'];
            $effectSource = ($data['entity_source']['instance_id'] ?? 'synergy') == 'synergy' ? 'synergy' : $encounter[$data['entity_source']['entity_type']][$data['entity_source']['instance_id']];
            $effectSourceName = ($effectSource == 'synergy') ?: "{$effectSource['entity_type']} {$effectSource['instance_id']} {$effectSource['entity_name']}";

            foreach ($targetEntities as $entityId)
            {
                $encounter[$entityType][$entityId]['status_effects'][] =
                [
                    'type' => $effect['type'],
                    'effect' => $effect,
                    'effect_source' => $data['effect_source'],
                    'activation' => $data['activation'],
                    'duration' => $data['duration'] ?? 'permanent'
                ];

                $targetEntity = $encounter[$entityType][$entityId];
                $entityName = "{$targetEntity['entity_type']} {$targetEntity['instance_id']} {$targetEntity['entity_name']}";
                Log::info("{$effectSourceName} applied effect {$effect['type']} to {$entityName}");
            }
        }
        
        return $encounter;
    }

    public function readStatusEffect(array &$entity, string $effectType, array $data = []) : bool
    {
        $statusEffects = array_filter($entity['status_effects'], fn($statusEffect) => $statusEffect['type'] == $effectType);

        if(count($statusEffects) == 0)
        {return false;}

        $entityName = "{$entity['entity_type']} {$entity['instance_id']} {$entity['entity_name']}";
        Log::info("use effect on {$entityName}");

        foreach ($statusEffects as $statusEffect)
        {
            switch ($statusEffect['type'])
            {
                case 'stat_change':
                {
                    $effect = $statusEffect['effect'];
                    $statName = $effect['stat'];

                    $entityStat = $entity['total_stats'][$statName];
                    $buffStat = (int) round($this->changeValues($entityStat, $effect['operator'], $effect['value']));

                    $entity['buffed_stats'][$statName] = $buffStat - $entity['total_stats'][$statName];
                    $entity['total_stats'][$statName] = $buffStat;

                    if(in_array($statName, ['hp', 'mp']))
                    {
                        $changedAmount = $buffStat - $entityStat;
                        $entity['current_stats'][$statName] += $changedAmount;
                    }

                    return true;
                }
                case 'affinity_change':
                {
                    $effect = $statusEffect['effect'];
                    $outputAffinity = ['affinity_id' => 4, 'affinity_name' => 'none'];

                    if($effect['affinity'] == 'user_affinity')
                    {$outputAffinity = $entity['affinity'];}
                    else
                    {$outputAffinity = $effect['affinity'];}

                    $entity['affinity'] = $outputAffinity;

                    return true;
                }
                case 'enable_synergy':
                {
                    $statusEffects = array_filter($statusEffects, fn($statusEffects) => $statusEffects['effect']['value'] == $data['synergy_id']);

                    return !empty($statusEffects);
                }
            }
        }

        return false;
    }

    public function updateTurnDuration(array $encounter)
    {
        
        foreach (['heroes', 'monsters'] as $entityType) 
        {
            foreach ($encounter[$entityType] as $entity) 
            {
                $statusEffects = $entity['status_effects'];

                foreach ($statusEffects as $index => $statusEffect)
                {
                    $duration = $statusEffect['duration'];

                    if($duration == 'permanent' || $duration == 'battle')
                    {continue;}

                    //['value' => 2, 'unit' => 'turns']
                    if($duration['unit'] != 'turns')
                    {continue;}

                    (int)$duration['value'] -= 1;
                    
                    $encounter[$entityType][$entity['instance_id']]['status_effects'][$index] = $statusEffect;

                    if($duration == 0)
                    {unset($encounter[$entityType][$entity['instance_id']]['status_effects'][$index]);}

                }

            }

        }

        return $encounter;
    }

    public function compareValues(int|float $value1, string $operator, int|float $value2)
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

    public function changeValues(int|float $value1, string $operator, int|float $value2)
    {
        return match ($operator) 
        {
            '*' => $value1 * $value2,
            '/' => $value1 / $value2,
            '+' => $value1 + $value2,
            '-' => $value1 - $value2,
            default => throw new Exception('Invalid comparison operator: ' . $operator),
        };
    }
}