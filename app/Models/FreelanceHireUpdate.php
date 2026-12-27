<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A progress update / message on a freelance hire (freelancer, dropshipper or admin). */
class FreelanceHireUpdate extends Model
{
    public const THREAD_DROPSHIPPER = 'dropshipper';
    public const THREAD_EXPERT = 'expert'; // the expert and the admin; the dropshipper never sees it

    protected $fillable = ['hire_id', 'user_id', 'author_role', 'thread', 'body', 'link'];

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
