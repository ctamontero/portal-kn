<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DomispSyncRun extends Model
{
    public $timestamps = false;

    protected $fillable = ['trigger', 'user_id', 'received', 'imported', 'updated', 'closed_remotely', 'errors', 'message', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
