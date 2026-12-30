<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Ticket extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'created' => 'datetime',
        'updated' => 'datetime',
        'closed' => 'datetime',
        'closed_at' => 'datetime',
        'support_start' => 'datetime',
        'support_end' => 'datetime',
    ];

    public function thread(): HasOne
    {
        return $this->hasOne(Thread::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'dept_id');
    }

    public function priority(): BelongsTo
    {
        return $this->belongsTo(Priority::class);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(TicketStatus::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function report(): HasOne
    {
        return $this->hasOne(TicketReport::class);
    }

    public function helpTopic(): BelongsTo
    {
        return $this->belongsTo(HelpTopic::class, 'topic_id');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * Vínculos salientes hacia otros tickets asociados.
     */
    public function vinculos(): HasMany
    {
        return $this->hasMany(TicketLink::class, 'ticket_id');
    }

    /**
     * Vínculos entrantes iniciados desde otros tickets hacia este.
     */
    public function vinculosEntrantes(): HasMany
    {
        return $this->hasMany(TicketLink::class, 'linked_ticket_id');
    }

    /**
     * Referencias a miembros del personal o departamentos.
     */
    public function referidos(): HasMany
    {
        return $this->hasMany(TicketReferral::class, 'ticket_id');
    }

    /**
     * Solicitudes de aprobación o revisiones ejecutivas.
     */
    public function aprobaciones(): HasMany
    {
        return $this->hasMany(TicketApproval::class, 'ticket_id');
    }

    /**
     * Requisiciones de materiales e inventario asociadas.
     */
    public function requisiciones(): HasMany
    {
        return $this->hasMany(Requisition::class, 'ticket_id');
    }

    /**
     * Colaboradores adicionales asignados al ticket.
     */
    public function colaboradores(): HasMany
    {
        return $this->hasMany(TicketCollaborator::class, 'ticket_id');
    }

    /**
     * Determina si el ticket se encuentra en estado cerrado o resuelto.
     */
    public function estaCerrado(): bool
    {
        if (! is_null($this->closed)) {
            return true;
        }

        $nombreEstado = strtolower((string) optional($this->status)->name);

        return in_array($nombreEstado, ['cerrado', 'resuelto'], true);
    }
}
