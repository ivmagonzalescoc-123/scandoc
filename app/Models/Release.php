<?php

namespace App\Models;

use App\Models\Concerns\CreatedByStaff;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A version of the app and where to download it. Phones with an older version
 * than the newest entry are asked to update.
 */
#[Fillable(['version', 'link', 'notes'])]
class Release extends Model
{
    use CreatedByStaff;
}
