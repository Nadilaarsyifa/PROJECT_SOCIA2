<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketEntity extends Model
{
    protected $table = 'ticket_entities';

    protected $fillable = [
        'no_ticket',
        'entity_type',
        'entity_role',
        'entity_value',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'no_ticket', 'no_ticket');
    }


    public function entities(): HasMany
    {
        return $this->hasMany(TicketEntity::class, 'no_ticket', 'no_ticket');
    }
}
