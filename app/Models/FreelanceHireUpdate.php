<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A progress update / message on a freelance hire (freelancer, dropshipper or admin). */
class FreelanceHireUpdate extends Model
{
    protected $fillable = ['hire_id', 'user_id', 'author_role', 'body', 'link'];

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
