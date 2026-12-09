<?php

namespace App\Services;

use App\Services\EncounterService;

class EventService
{
   private array $listeners = [];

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

      foreach ($this->listeners[$event] ?? [] as $key => $callback) 
      {
         $eventContext = array_merge($eventContext, ['event_id' => $key, 'used_trigger' => $event]);

         [$output, $encounter] = $callback($encounter, $eventContext);

         $allOutput[] = $output;
      }

      return [$allOutput, $encounter];
   }
}