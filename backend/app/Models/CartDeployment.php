<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartDeployment extends Model
{
    protected $table = 'cart_deployments';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'scheduled_start_at' => 'immutable_datetime',
            'scheduled_end_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'effective_period' => 'string',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function mobileCart(): BelongsTo
    {
        return $this->belongsTo(MobileCart::class);
    }
}
