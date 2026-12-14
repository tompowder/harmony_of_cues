<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\MapService;
use App\Services\EncounterService;
use App\Services\MenuService;
use App\Services\encounter\LoadEncounterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Exception;

class GameController extends Controller
{
   public function loadGame()
   {
      $user = Auth::user();

      $player = DB::table('players')->where('user_id', '=', $user->id)->get()[0];
      $map = DB::table('maps')->where('id', '=', $player->map_id)->get()[0];

      $mapData = explode("\n", $map->map_data);

      $x = $player->x;
      $y = $player->y;

      session(
      [
         "map_x" => $x, 
         "map_y" => $y,
         "menu_x" => 0, 
         "menu_y" => 0,
         "map" => $mapData,
         "player" => $player,
         "gameState" => "map"
      ]);

      $mapData[$y][$x] = "X";

      foreach ($mapData as &$mapPart) {
         $mapPart = str_replace(' ', '&nbsp', $mapPart);
      }

      $totalheroData = array();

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

      $heroes = new EncounterService()->processHero($totalheroData);

      session(["heroes" => $heroes]);

      return view(
         "game",
         [
            "script" => "<script> </script>",
            "display" => $mapData,
            "coordinates" => ["x" => $x, "y" => $y]
         ]
      );
   }

   public function dispatchInput(Request $request)
   {
      $validated = $request->validate(
      [
         'direction' =>
         [
            'required_if:action,move',
            'in:left,right,up,down,enter,back',
         ],
      ]);

      $offsets =
      [
         'left'  => ['x' => -1, 'y' => 0],
         'right' => ['x' => 1, 'y' => 0],
         'up'    => ['x' => 0, 'y' => -1],
         'down'  => ['x' => 0, 'y' => 1],
         'enter' => ['x' => 0, 'y' => 0],
         'back' => ['x' => -1, 'y' => -1]
      ];

      $offset = $offsets[$validated['direction']];

      $gameState = session()->get('gameState');

      $output = null;

      if($gameState == "map")
      {
         $mapService = new MapService();
         $output = $mapService->handleInput($offset);
      }
      else if($gameState == "encounter")
      {
         $encounterService = new EncounterService();// new LoadEncounterService();
         $output = $encounterService->handleInput($offset);
      }
      else if($gameState == "menu")
      {
         $menuService = new MenuService();
         $output = $menuService->handleInput($offset);
      }
      else
      {throw new Exception('infaled game state');}
      
      return $output;
   }
}
