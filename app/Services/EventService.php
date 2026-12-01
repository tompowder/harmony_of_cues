<?php

namespace App\Services;

class EventService
{
   private array $listeners = [];

   public function listen(string $event, callable $callback, string $id = ''): string
   {
      $id = $id ?: uniqid();
      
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

   public function dispatch(string $event, mixed $data = null): void
   {
      foreach ($this->listeners[$event] ?? [] as $callback) 
      {$callback($data);}
   }
}