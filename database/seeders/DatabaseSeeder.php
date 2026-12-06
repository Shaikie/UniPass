<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
class DatabaseSeeder extends Seeder {
    public function run(): void {
        DB::table('organizations')->updateOrInsert(['slug'=>'udsm'],['name'=>'University of Dar es Salaam','type'=>'university']);
        $id=DB::table('organizations')->where('slug','udsm')->value('id');
        DB::table('organizations')->updateOrInsert(['slug'=>'coict'],['name'=>'CoICT','type'=>'college','parent_id'=>$id]);
    }
}
