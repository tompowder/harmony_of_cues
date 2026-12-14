<?php

namespace App\Services;

use App\Services\EncounterService;
use App\Services\MenuService;
use App\Services\encounter\AbilityService;
use Exception;

class EventService
{
   public array $listeners = [];

   public function listen(string $event, callable $callback, string $id = ''): string
   {
      $id = $id . uniqid() ?: uniqid();
      
      $this->listeners[$event][$id] = $callback;

      return $id;
   }

   public function unsubscribe(string $event, string $id): void
   {
      unset($this->listeners[$event][$id]);
   }

   public function unsubscribeAll(string $event): void
   {
      unset($this->listeners[$event]);
   }

   public function dispatch(string $event, array $encounter, array $eventContext = [])
   {
      $allOutput = [];

      $eventContext = array_merge($eventContext, ['event_service' => $this, 'menu_service' => new MenuService()]);

      foreach ($this->listeners[$event] ?? [] as $key => $callback) 
      {
         $eventContext = array_merge($eventContext, ['event_id' => $key, 'used_trigger' => $event]);

         [$output, $encounter] = $callback($encounter, $eventContext);

         $output['dialogue'] = $eventContext['menu_service']->dialogue ?? null;
                  
         $allOutput[] = $output;
      }

      return [$allOutput, $encounter];
   }

   public function dispatchOne(string $event, string $id, array $encounter, array $eventContext)
   {
      // $id = "({m or h}:{entity id}:{a or r}:{event key})";
      // $eventContext = 'event_context' => 
      // [
      //  'trigger_source' => [
      //    'entity_type' => 'monsters',
      //    'instance_id' => '5'
      //   ],
      //   'target' => [
      //       'entity_type' => 'heroes',
      //       'instance_id' => '2'
      //   ]
      // ]

      $splitId = explode(':', $id);
      $triggerSource = $eventContext['event_context']['trigger_source'];

      $events = array_filter($this->listeners, function ($key, $value) use ($triggerSource, $splitId) 
      {
         $id = explode(':', $key);

         $output = 
            $triggerSource['entity_type'] === $id[0] && 
            $triggerSource['instance_id'] === $id[1] ||
            $splitId[0] === $id[0] &&
            $splitId[1] === $id[1];

         return $output;
      }, ARRAY_FILTER_USE_BOTH) ?? [];

      $allOutput = [];

      foreach ($events as $key => $callback) 
      {
         $eventContext = array_merge($eventContext, ['event_id' => $key, 'used_trigger' => $event]);

         [$output, $encounter] = $callback($encounter, $eventContext);

         $allOutput[] = $output;
      }

      return [$allOutput, $encounter];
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
         {throw new Exception('Unknown trigger source: ' . $trigger);}
      }

      $payload = $data['payload'] ?? [];

      $eventContext = 
      [
         'trigger_source' => $triggerSource,
         'target' => $target,
         'payload' => $payload
      ];

      [$allOutput, $encounter] = $this->dispatch($trigger, $encounter, $eventContext);

      if($allOutput == null)
      {$output = [];}
      else
      {$output = $allOutput[0];}

      return [$output, $encounter];
   }
}