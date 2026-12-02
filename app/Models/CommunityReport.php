<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Maps public.community_reports (migration 051). Rider posts have organization_id NULL, official posts
 * carry the posting organization. With the organization scope an org_admin can only ever load their
 * own official posts; a super_admin sees all.
 *
 * The author is NEVER exposed: author_profile_id is $hidden (so toArray()/toJson() omit it) and no view
 * reads it. Moderation acts on it server side only, through authorProfileId().
 */
class CommunityReport extends Model
{
    use BelongsToOrganization;

    protected $table = 'community_reports';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['author_profile_id'];

    protected $casts = [
        'is_official' => 'boolean',
        'latitude' => 'float',
        'longitude' => 'float',
        'extensions' => 'integer',
        'observed_at' => 'datetime',
        'expires_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** Server-side only: the hidden author id, or null when the account was deleted. Never render it. */
    public function authorProfileId(): ?string
    {
        return $this->getRawOriginal('author_profile_id') ?: null;
    }

    public function typeLabel(): string
    {
        return \App\Support\CommunityReportRules::TYPES[$this->report_type] ?? $this->report_type;
    }
}
