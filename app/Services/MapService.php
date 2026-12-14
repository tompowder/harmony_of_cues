<?php

namespace App\Services;

use App\Services\EncounterService;
use App\Services\encounter\LoadEncounterService;
use App\Services\MenuService;

class MapService
{

   public function loadMap()
   {
      $currentX  = (int) session()->get('map_x');
      $currentY  = (int) session()->get('map_y');
      session(["gameState" => "map"]);

      $map = session()->get("map");
      $coordinates = ["x" => $currentX, "y" => $currentY];

      $map[$coordinates['y']][$coordinates['x']] = 'X';

      foreach ($map as &$mapPart) 
      {$mapPart = str_replace(' ', '&nbsp', $mapPart);}

      $data = ["display" => $map, "coordinates" => $coordinates];

      return response()->json($data);
   }

   static private $solid = ['-', '|', '<', '>', 'S', '$', '#', 'I', 'R'];

   public function handleInput(array $offset)
   {
      $currentX  = (int) session()->get('map_x');
      $currentY  = (int) session()->get('map_y');
      session(["gameState" => "map"]);

      if($offset['x'] == -1 && $offset['y'] == -1)
      {
         $offset['x'] = 0; 
         $offset['y'] = 0;
      }

      $newX = $offset['x'] + $currentX;
      $newY = $offset['y'] + $currentY;

      $map = session()->get("map");
      $tile = $map[$newY][$newX];

      if (!collect(self::$solid)->contains($tile)) 
      {
         $map[$newY][$newX] = 'X';
         session(["map_x" => $newX, "map_y" => $newY]);
         $coordinates = ["x" => $newX, "y" => $newY];
      } 
      else 
      {
         $map[$currentY][$currentX] = 'X';
         $coordinates = ["x" => $currentX, "y" => $currentY];
      }

      foreach ($map as &$mapPart) 
      {$mapPart = str_replace(' ', '&nbsp', $mapPart);}

      $data = ["display" => $map, "coordinates" => $coordinates];

      $activator =
      [
         '<' => 'activateTransitionPoint',
         '>' => 'activateTransitionPoint',
         'S' => 'activateSavePoint',
         '$' => 'activateShopPoint',
         '#' => 'activateBossEncounterPoint',
         'I' => 'activateInformationPoint',
         'R' => 'activateRecruitmentPoint',
         '.' => 'activateEncounterPoint',
      ];

      if (isset($activator[$tile])) 
      {$data = $this->{$activator[$tile]}();}

      return response()->json($data);
   }

   private function activateEncounterPoint() 
   {
      session(["gameState" => "encounter"]);
      $encounterService = new EncounterService();// new LoadEncounterService();
      return $encounterService->loadEncounter();
   }

   private function activateInformationPoint()
   {
      session(["gameState" => "menu"]);
      $menuService = new MenuService();
      return $menuService->handleInput();
   }
}