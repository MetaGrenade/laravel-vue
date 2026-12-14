<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportTicket extends Model
{
    use HasFactory;

    /**
     * What the database fills in for a column that is not given. The API answers a ticket it has just made with the model as it is in
     * memory, so without this a new ticket said `"status": null` where a read says `pending`.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
    ];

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

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * @return BelongsTo<SupportTeam, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(SupportTeam::class, 'support_team_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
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

    /**
     * @return BelongsTo<SupportTicketCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(SupportTicketCategory::class, 'support_ticket_category_id');
    }

    /**
     * @return HasMany<SupportTicketAudit, $this>
     */
    public function audits(): HasMany
    {
        return $this->hasMany(SupportTicketAudit::class);
    }

    protected static function booted(): void
    {
        static::deleting(function (self $ticket): void {
            foreach ($ticket->messages()->cursor() as $message) {
                $message->delete();
            }
        });
    }
}
