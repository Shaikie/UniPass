<?php
namespace App\Models;
class Organization extends \Illuminate\Database\Eloquent\Model {
    protected $fillable=['name','slug','type','parent_id','status'];
}
