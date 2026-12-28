<?php

namespace App\Services\encounter;

use App\Services\MenuService;
use App\Services\MapService;
use App\Services\EventService;
use Illuminate\Support\Facades\Log;
use Dom\Entity;
use Exception;
use Illuminate\Support\Facades\DB;

class AbilityService
{
    private EventService $EventService;
    private MenuService $MenuService;
    private EncounterService $EncounterService;

    function __construct(MenuService $MenuService, EventService $EventService) 
    {
        $this->EventService = $EventService;
        $this->MenuService = $MenuService;
        $this->EncounterService = new EncounterService();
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

    public function processAbilities(array $encounter)
    {
        Log::info("loading all abilities");

        foreach (['heroes', 'monsters'] as $entityType) 
        {
            foreach ($encounter[$entityType] as $entity) 
            {
                $completeAbilities = $entity['abilities'];

                foreach ($completeAbilities as $key => &$ability)
                {
                    $effectSource = ['type' => 'ability', 'name' => $ability['ability_name'], 'id' => $ability['ability_id']];
                    $idStart = "({$entityType[0]}:{$entity['instance_id']}:A:{$key})";

                    $eventId = $this->setUpEffectEvent($ability['ability_effect'], $entity['instance_id'], $entityType, $effectSource, $idStart);
                    
                    $ability['event_id'] = $eventId;

                    $entityName = "{$entity['entity_type']} {$entity['instance_id']} {$entity['entity_name']}";
                    Log::info("{$entityName} ability {$ability['ability_id']} {$ability['ability_name']} with id {$eventId} has bin loaded");
                }

                $encounter[$entityType][$entity['instance_id']]['abilities'] = $completeAbilities;
            }
        }

        return $encounter;
    }

    public function processReactions(array $encounter)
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
                $effectSource = ['type' => 'reaction', 'name' => $reactions['name'], 'id' => $key];
                $idStart = "(m:{$monster['instance_id']}:R:{$key})";

                $eventId = $this->setUpEffectEvent($reaction['effect'], $monster['instance_id'], 'monsters', $effectSource, $idStart);
                
                $reaction['event_id'] = $eventId;

                $encounter['monsters'][$monster['instance_id']]['abilities'][] = $reaction; // not a great way of doing it
            }

        }

        return $encounter;
    }

    private function setUpEffectEvent(string $effect, string $instanceId, string $entityType, array $effectSource, string $idStart)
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

            $encounterService = new AbilityService($data['menu_service'], $data['event_service']);
            [$output, $encounter] = $encounterService->effectReader($encounter, $data, $effectData);
            return [$output, $encounter];
        };

        $eventId = $this->EventService->listen($effectData['triggers']['trigger'], $function, $idStart);

        return $eventId;
    }


    // 'target_entity' => ['entity_type', 'instance_id'], 
    // 'entity_source' => ['entity_type', 'instance_id' ?? null],
    // 'effect_source' => ['type', 'name', 'id']
    // 'payload' => ['damage', 'move_affinity', 'move_type', 'phase' ?? null]
    // $data = ['target', 'entity_source', 'effect_source', 'payload', 'used_trigger']
    private function effectReader(array $encounter, array $data, array $effectData)
    {
        $effectData['effect'] = json_decode($effectData['effect'], true);

        $triggers = $effectData['effect']['triggers'];
        $conditions = $effectData['effect']['conditions'];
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

        $entityName = "{$entity['entity_type']} {$entity['instance_id']} {$entity['entity_name']}";
        $message = "{$entityName} {$effectData['effect_source']['type']} {$effectData['effect_source']['id']} {$effectData['effect_source']['name']} with id";
        Log::info("{$message} {$data['event_id']} has bin trigered {$triggers['trigger']}");

        $conditionData = 
        [
            'entity' => $totalData['entity'], 
            'entity_type' => $totalData['entity_type'], 
            'move_affinity' => $payload['move_affinity'] ?? null, 
            'move_type' => $payload['move_type'] ?? null,
            'phase' => $payload['phase'] ?? null, 
        ];

        $output = new EncounterService()->conditionsReader($conditions, $encounter, $conditionData, $conditionLogic);

        if(!$output)
        {

            if($activation == 'once')
            {return [[], $encounter];}

            if($activation == 'persistent')
            {
                $statusEffects = array_filter($entity['status_effects'], fn($effect) => $effect['effect_source'] != $totalData['effect_source']);
                $encounter[$totalData['entity_type']][$totalData['instance_id']]['status_effects'] = $statusEffects;
            }

            $removeBuff = array_filter($entity['status_effects'], fn($statusEffect) => $statusEffect['effect_source']['id'] == $totalData['effect_source']['id']);

            if(count($removeBuff) != 0);
            {unset($encounter[$effectData['entity_type']][$effectData['instance_id']]['status_effects'][key(array_first($removeBuff))]);}

            $entity = $encounter[$effectData['entity_type']][$effectData['instance_id']];

            $this->EncounterService->readStatusEffect($entity, 'stat_change');
            $this->EncounterService->readStatusEffect($entity, 'affinity_change');

            $encounter[$effectData['entity_type']][$effectData['instance_id']] = $entity;
            return [[], $encounter];
        }

        $effectDatas = 
        [
            'synergy' => false, 
            'effect_target' => $totalData['target'] ?? null,
            'total_entity' => ['entity_type' => $totalData['entity_type'], 'instance_id' => $totalData['instance_id'], 'entity' => $totalData['entity']],
            'target_entity' => $targetEntity,
            'entity_source' => $entitySource,
            'activation' => $activation,
            'duration' => $execution['duration'] ?? null,
            'payload' => $payload,
            'effect_source' => $effectData['effect_source']
        ];

        [$output, $encounter] = $this->proscessEffect($effects, $encounter, $effectDatas);

        if($activation == 'once' || ($activation == 'persistent' && isset($triggers['update_trigger'])))
        {
            $this->EventService->unsubscribe($triggers['trigger'], $data['event_id']);
            Log::info("{$message} {$data['event_id']} has bin removed from trigger {$triggers['trigger']}");
        }

        if(isset($triggers['update_trigger']))
        {
            if($totalData['used_trigger'] == $triggers['update_trigger'])
            {return [$output, $encounter];}

            preg_match('/\((.*?)\)/', $data['event_id'], $matches);

            $splitId = explode(':', $matches[1]);
            $idStart = "({$splitId[0]}:{$splitId[1]}:{$splitId[2]}:{$splitId[3]})";

            $effect = json_encode($effectData['effect']);
            $instanceId = $effectData['instance_id'];
            $entityType = $effectData['entity_type'];
            $effectSource = $effectDatas['effect_source'];

            $function = function(array $encounter, array $data) use ($instanceId, $entityType, $effect, $effectSource)
            {
                $effectData = 
                [
                    'effect' => $effect, 
                    'instance_id' => $instanceId, 
                    'entity_type' => $entityType, 
                    'effect_source' => $effectSource
                ];

                $encounterService = new AbilityService($data['menu_service'], $data['event_service']);
                [$output, $encounter] = $encounterService->effectReader($encounter, $data, $effectData);
                return [$output, $encounter];
            };

            $newId = $this->EventService->listen($triggers['update_trigger'], $function, $idStart);

            Log::info("{$message} {$newId} has bin added with the update trigger {$triggers['update_trigger']}");
        }

        return [$output, $encounter];
    }

    // 'target_entity' => ['entity_type', 'instance_id'], 
    // 'entity_source' => ['entity_type', 'instance_id' ?? null],
    // 'payload' => ['damage', 'move_affinity', 'move_type', 'phase' ?? null]
    // 'total_entity' => ['entity_type', 'instance_id', 'entity']
    // 'effect_source' => ['type', 'id']

    // data = ['synergy', 'effect_target', 'total_entity', 'target_entity', 'entity_source', 'duration', 'payload', 'effect_source']
    public function proscessEffect(array $effects, array $encounter, array $data)
    {
        $output = 
        [
            'effect_source' => $data['effect_source'],
            'entity_source' => $data['total_entity'], 
            'values' => []
        ];

        $entity = $data['total_entity']['entity'];
        Log::info("prosses effect");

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

                    $processedMove = new LoadEncounterService()->processMove($move)[0];
                    $moveData = ['synergy' => $data['synergy'], 'entity' => $entity];
                    $encounter = new ResolveEncounterService($this->MenuService, $this->EventService)->MoveExecuter($moveData, $processedMove, $encounter, $data['total_entity']['entity_type']);
                    break;
                }
                case 'enable_synergy':
                case 'stat_change': 
                case 'affinity_change':
                {
                    $effectTarget = $this->EncounterService->effectTarget($effect['target'], ['target_entity' => $data['target_entity']], $entity, $data['total_entity']['entity_type'], $encounter);

                    $statData = 
                    [
                        'entity_source' => $data['total_entity'], 
                        'effect_target' => $effectTarget,
                        'effect_source' => $data['effect_source'],
                        'activation' => $data['activation'],
                        'duration' => $data['duration'],
                    ];

                    //['entity_source', 'effect_target', 'effect_source', 'duration']

                    $encounter = $this->EncounterService->processStatusEffect($effect, $statData, $encounter);
                    break;
                }
                case 'flee':
                {
                    Log::debug('flee');
                    $encounter['phase'] = 'end_encounter';
                    break;
                }
                case 'damage_modifier':
                {
                    $damage = $output['values']['damage'];
                    $output['values']['damage'] = $this->EncounterService->changeValues($damage, $effect['operator'], $effect['value']);
                    Log::debug("damage modifier from {$damage} to {$output['values']['damage']}");
                    break;
                }
                case 'equipment_rule':
                {
                    $equipment = array_filter($entity['equipment'], fn($equipment) => $equipment['type'] == $effect['slot']);
                    $output['values']['alowed'] = count($equipment) > $effect['maximum'];

                    break;
                }
            }
        }

        return [$output, $encounter];
    }

}