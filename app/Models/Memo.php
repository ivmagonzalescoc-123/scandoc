<?php

namespace App\Models;

use App\Models\Concerns\CreatedByStaff;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A message from staff to everyone with an account.
 */
#[Fillable(['title', 'body'])]
class Memo extends Model
{
    use CreatedByStaff;
}
