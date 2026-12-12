<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SupportTeam extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(fn () => SupportAssignmentRule::flushCache());
        static::deleted(fn () => SupportAssignmentRule::flushCache());
        static::registerModelEvent('forceDeleted', fn () => SupportAssignmentRule::flushCache());
    }

    protected $fillable = [
        'name',
    ];

    /**
     * @return BelongsToMany<SupportResponseTemplate, $this>
     */
    public function templates(): BelongsToMany
    {
        return $this->belongsToMany(SupportResponseTemplate::class, 'support_response_template_support_team')
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'support_team_user')
            ->withTimestamps();
    }
}
