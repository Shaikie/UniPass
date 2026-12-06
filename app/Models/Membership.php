<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Membership extends Model {
    use \App\Domain\Organizations\BelongsToOrganization;
    protected $fillable=['user_id','organization_id','status'];
    public function organization() { return $this->belongsTo(Organization::class); }
    public function user() { return $this->belongsTo(User::class); }
}
