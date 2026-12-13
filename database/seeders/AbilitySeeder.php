<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AbilitySeeder extends Seeder
{
   /**
    * Run the database seeds.
    */
   public function run(): void
   {
      DB::table('abilities')->insert(
      [
         [
            'id' => 1,
            'name' => 'Burning Body',
            'activation_scope' => 'battle',
            'description' => 'Attackers receive damage when physically attacking the target',
            'effect' => json_encode(['triggers' => ['trigger' => 'taking_damage'] , 'conditions' => [['type' => 'move_type', 'move_type' => 'attack']], 'effects' => [['type' => 'use_move', 'target' => ['entity_type' => 'enemies', 'slected_entity' => 'attacker'], 'move_id' => 12]], 'execution' => ['activation_type' => 'repeated']])
         ],
         [
            'id' => 2,
            'name' => 'Self Necromancy',
            'activation_scope' => 'battle',
            'description' => 'When the user is defeated it will continue to attack until all of the users ally are defeated',
            'effect' => json_encode(['triggers' => ['trigger' => 'defeated_skip'], 'effects' => [['type' => 'use_move', 'target' => ['entity_type' => 'enemies', 'slected_entity' => 'random'], 'move_id' => 13]], 'execution' => ['activation_type' => 'repeated']]),
         ],
         [
            'id' => 3,
            'name' => 'Pack Hunter',
            'activation_scope' => 'battle',
            'description' => 'Become stronger when another ally of the same type is alive.',
            'effect' => json_encode(['triggers' => ['trigger' => 'encounter_start', 'update_trigger' => 'ally_defeated'], 'conditions' => [['type' => 'same_type_allies_alive', 'value' => true]], 'effects' => [['type' => 'stat_change', 'operator' => '*', 'stat' => 'attack', 'value' => 1.3, 'target' => 'self']], 'execution' => ['activation_type' => 'persistent']])
         ],
         [
            'id' => 4,
            'name' => 'Dual Wielding',
            'activation_scope' => 'always',
            'description' => 'Allows the user to use 2 weapons.',
            'effect' => json_encode(['triggers' => ['trigger' => 'equipment_check'], 'effects' => [['type' => 'equipment_rule', 'slot' => 'weapon', 'maximum' => 2]], 'execution' => ['activation_type' => 'persistent']])
         ],
         [
            'id' => 5,
            'name' => 'Layered Armor',
            'activation_scope' => 'always',
            'description' => 'Allows the user to use 2 armors.',
            'effect' => json_encode(['triggers' => ['trigger' => 'equipment_check'], 'effects' => [['type' => 'equipment_rule', 'slot' => 'armor', 'maximum' => 2]], 'execution' => ['activation_type' => 'persistent']])
         ],
         [
            'id' => 6,
            'name' => 'Fire Guard',
            'activation_scope' => 'battle',
            'description' => 'Reduce the amount of Fire damage taken.',
            'effect' => json_encode(['triggers' => ['trigger' => 'taking_damage'], 'conditions' => [['type' => 'move_affinity', 'affinity' => 'fire']], 'effects' => [['type' => 'damage_modifier', 'operator' => '*', 'value' => 0.75]], 'execution' => ['activation_type' => 'repeated']])
         ],
         [
            'id' => 7,
            'name' => 'Burning Resolve',
            'activation_scope' => 'battle',
            'description' => 'The user becomes stronger when badly injured.',
            'effect' => json_encode(['triggers' => ['trigger' => 'hp_changed'], 'conditions' => [['type' => 'stat_threshold', 'stat' => 'hp_percent', 'operator' => '<=', 'value' => 40]], 'effects' => [['type' =>'stat_change', 'operator' => '*', 'stat' => 'attack', 'value' => 1.3, 'target' => 'self'], ['type' => 'enable_synergy', 'enable' => true, 'value' => 1]], 'execution' => ['duration' => 'battle', 'activation_type' => 'once']])
         ],
         [
            'id' => 8,
            'name' => 'Coward',
            'activation_scope' => 'battle',
            'description' => 'Will run away after 5 turns.',
            'effect' => json_encode(['triggers' => ['trigger' => 'turn_end'], 'conditions' => [['type' => 'turn_count', 'operator' => '>=', 'value' => 5]], 'effects' => [['type' => 'flee', 'target' => 'self']], 'execution' => ['activation_type' => 'once']])
         ]
      ]);
   }
}
