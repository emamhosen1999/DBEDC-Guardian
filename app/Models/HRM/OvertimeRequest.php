<?php

namespace App\Models\HRM;

use App\Models\Concerns\HasClearAttachments;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Overtime claim, of two kinds side by side (owner decision 2026-10-16):
 *  - HOURLY: work beyond the rostered shift end on a working day (claim_type working_day), paid by the hour. The original
 *    minute-based requests (claim_type legacy_hours) are hourly claims too: they display and stay approvable as such.
 *  - DAY: work on a holiday or a rostered rest day (claim_type holiday | rest_day), credited 1 / 0.5 day.
 */
class OvertimeRequest extends Model implements HasMedia
{
    use HasClearAttachments;
    use HasFactory;
    use InteractsWithMedia;

    public const LEGACY = 'legacy_hours';

    /** An hourly claim for work beyond the shift end on a working day. */
    public const WORKING_DAY = 'working_day';

    /** claim_type values that are paid by the hour. */
    public const HOURLY_TYPES = [self::WORKING_DAY, self::LEGACY];

    /** claim_type values that are credited in days. */
    public const DAY_TYPES = ['holiday', 'rest_day'];

    protected $fillable = [
        'user_id', 'date', 'requested_minutes', 'reason', 'status',
        'approval_chain', 'current_approval_level', 'approved_by', 'approved_at', 'comp_off_granted',
        'claim_type', 'compensation', 'day_credit', 'original_day_credit', 'end_time_declared', 'declared_end_at',
        'credit_adjusted_by', 'credit_adjusted_at', 'credit_adjust_reason',
        'reupload_requested_at', 'reupload_requested_by', 'reupload_reason', 'reupload_count',
        'eligible_minutes', 'approved_minutes',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'requested_minutes' => 'integer',
        'approval_chain' => 'array',
        'current_approval_level' => 'integer',
        'approved_at' => 'datetime',
        'comp_off_granted' => 'boolean',
        'day_credit' => 'float',
        'original_day_credit' => 'float',
        'end_time_declared' => 'boolean',
        'declared_end_at' => 'datetime',
        'credit_adjusted_at' => 'datetime',
        'reupload_requested_at' => 'datetime',
        'reupload_count' => 'integer',
        'eligible_minutes' => 'integer',
        'approved_minutes' => 'integer',
    ];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')
            ->useDisk(config('attachments.disk'))
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png']);
        // Page images of a scanned PDF, for the inline viewer (the PDF stays the document of record).
        $this->addMediaCollection('attachment_previews')
            ->useDisk(config('attachments.disk'))
            ->acceptsMimeTypes(['image/jpeg']);
    }

    /** A minute-based request from before day/hour claims (kept, shown and approvable as an hourly claim). */
    public function isLegacy(): bool
    {
        return $this->claim_type === null || $this->claim_type === self::LEGACY;
    }

    /** Paid by the hour: a working-day claim or a legacy minute-based request. */
    public function isHourly(): bool
    {
        return $this->isLegacy() || $this->claim_type === self::WORKING_DAY;
    }

    /** 'hourly' | 'day': how the claim is counted. */
    public function claimKind(): string
    {
        return $this->isHourly() ? 'hourly' : 'day';
    }

    /** The minutes that count once approved: what the approver accepted, else what was claimed. Hourly claims only. */
    public function payableMinutes(): int
    {
        return $this->isHourly() ? (int) ($this->approved_minutes ?? $this->requested_minutes ?? 0) : 0;
    }

    /** The fields every client reads to show a claim (web, mobile, approvals). */
    public function presentationFields(): array
    {
        return [
            'legacy' => $this->isLegacy(),
            'claim_kind' => $this->claimKind(),
            'claimed_minutes' => $this->isHourly() ? (int) $this->requested_minutes : null,
            'payable_minutes' => $this->isHourly() ? $this->payableMinutes() : null,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'employee_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
