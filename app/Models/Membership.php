<?php
namespace App\Models;
class Membership extends \Illuminate\Database\Eloquent\Model {
    use \App\Domain\Organizations\BelongsToOrganization;
    protected $fillable=['user_id','status'];
}
