<?php

namespace App\Models;

use App\Events\SupportTicketAssignmentUpdated;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportTicket extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'subject',
        'body',
        'status',
        'priority',
        'support_ticket_category_id',
        'assigned_to',
        'support_team_id',
        'resolved_at',
        'resolved_by',
        'customer_satisfaction_rating',
    ];

    protected $casts = [
        'resolved_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(SupportTeam::class, 'support_team_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * @return HasMany<SupportTicketMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class)->orderBy('created_at');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(SupportTicketCategory::class, 'support_ticket_category_id');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(SupportTicketAudit::class);
    }

    protected static function booted(): void
    {
        static::updated(function (self $ticket): void {
            if ($ticket->wasChanged(['assigned_to', 'support_team_id'])) {
                event(new SupportTicketAssignmentUpdated($ticket));
            }
        });

        static::deleting(function (self $ticket): void {
            foreach ($ticket->messages()->cursor() as $message) {
                $message->delete();
            }
        });
    }
}
