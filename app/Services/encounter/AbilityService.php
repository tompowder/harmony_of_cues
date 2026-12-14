<?php

namespace App\Services\encounter;

use App\Services\MenuService;
use App\Services\MapService;
use App\Services\EventService;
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

            $encounterService = new AbilityService($data['menu_service'], $data['event_service']);
            [$output, $encounter] = $encounterService->effectReader($encounter, $data, $effectData);
            return [$output, $encounter];
        };

        $eventId = $this->EventService->listen($effectData['triggers']['trigger'], $function, $idStart);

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
            if($activation == 'persistent')
            {
                $statusEffects = array_filter($entity['status_effects'], fn($effect) => $effect['effect_source'] != $totalData['effect_source']);
                $encounter[$totalData['entity_type']][$totalData['instance_id']]['status_effects'] = $statusEffects;
            }

            return [[], $encounter];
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
            $this->EventService->unsubscribe($triggers['trigger'], ''); // get the id of the event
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

                $encounterService = new AbilityService($data['menu_service'], $data['event_service']);
                [$output, $encounter] = $encounterService->effectReader($encounter, $data, $effectData);
                return [$output, $encounter];
            };

            $eventIds[] = $this->EventService->listen($triggers['update_trigger'], $function);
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

                    $processedMove = new LoadEncounterService()->processMove($move)[0];
                    $moveData = ['synergy' => $data['synergy'], 'entity' => $entity];
                    $encounter = new ResolveEncounterService($this->MenuService, $this->EventService)->MoveExecuter($moveData, $processedMove, $encounter, $data['total_entity']['entity_type']);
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
                    $encounter = $this->EncounterService->processStatusEffect($effect, $statData, $encounter);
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

}