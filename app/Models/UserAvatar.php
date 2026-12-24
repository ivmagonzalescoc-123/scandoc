<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A small JPEG. The app shrinks photos before sending them, and hosts without a
 * permanent disk would lose files.
 */
#[Fillable(['image'])]
class UserAvatar extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    public $timestamps = false;
}
