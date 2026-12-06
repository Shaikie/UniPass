<?php
namespace App\Models;
class User extends \Illuminate\Foundation\Auth\User {
    use \Spatie\Permission\Traits\HasRoles;
    protected $fillable = ['name','email','password'];
    protected $hidden = ['password','remember_token'];
    protected function casts(): array {return ['password'=>'hashed','email_verified_at'=>'datetime'];}
}
