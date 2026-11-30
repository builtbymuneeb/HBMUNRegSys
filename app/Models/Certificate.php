<?php

namespace App\Models;

use App\Notifications\CertificateIssued;
use App\Support\CertificateChecks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One person's certificate. The name, email and phone are copies taken from the registration
 * (or the ambassador) that staff can correct here; the originals are left as they were.
 *
 * @property int $id
 * @property int $certificate_template_id
 * @property int|null $delegate_id
 * @property int|null $campus_ambassador_id
 * @property string $original_name
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property Carbon|null $checked_at
 * @property Carbon|null $released_at
 * @property Carbon|null $last_emailed_at
 * @property int $email_count
 * @property Carbon|null $downloaded_at
 */
#[Fillable(['certificate_template_id', 'delegate_id', 'campus_ambassador_id', 'original_name', 'name', 'email', 'phone', 'checked_at', 'checked_by', 'released_at', 'last_emailed_at', 'last_emailed_by', 'email_count', 'downloaded_at'])]
class Certificate extends Model
{
    protected function casts(): array
    {
        return [
            'checked_at' => 'datetime',
            'released_at' => 'datetime',
            'last_emailed_at' => 'datetime',
            'downloaded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CertificateTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(CertificateTemplate::class, 'certificate_template_id');
    }

    /**
     * @return BelongsTo<Delegate, $this>
     */
    public function delegate(): BelongsTo
    {
        return $this->belongsTo(Delegate::class);
    }

    /**
     * @return BelongsTo<CampusAmbassador, $this>
     */
    public function ambassador(): BelongsTo
    {
        return $this->belongsTo(CampusAmbassador::class, 'campus_ambassador_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function emailer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_emailed_by');
    }

    /**
     * Certificates belonging to this user, as a delegate or as an ambassador.
     *
     * @param  Builder<Certificate>  $query
     */
    public function scopeOwnedBy(Builder $query, User $user): void
    {
        // An admin using "view as" has the previewed delegate or ambassador loaded on their account.
        $delegateId = $user->delegate?->id;
        $ambassadorId = $user->ambassador?->id;

        $query->where(fn (Builder $query) => $query
            ->whereHas('delegate', fn (Builder $query) => $query->where('user_id', $user->id))
            ->orWhereHas('ambassador', fn (Builder $query) => $query->where('user_id', $user->id))
            ->when($delegateId, fn (Builder $query) => $query->orWhere('delegate_id', $delegateId))
            ->when($ambassadorId, fn (Builder $query) => $query->orWhere('campus_ambassador_id', $ambassadorId)));
    }

    /**
     * @param  Builder<Certificate>  $query
     */
    public function scopeReleased(Builder $query): void
    {
        $query->whereNotNull('released_at');
    }

    public function isOwnedBy(User $user): bool
    {
        // An admin using "view as" has the previewed delegate or ambassador loaded on their account.
        return ($this->delegate_id && ($this->delegate?->user_id === $user->id || $user->delegate?->id === $this->delegate_id))
            || ($this->campus_ambassador_id && ($this->ambassador?->user_id === $user->id || $user->ambassador?->id === $this->campus_ambassador_id));
    }

    public function isReleased(): bool
    {
        return $this->released_at !== null;
    }

    /**
     * The committee and portfolio, or the ambassador code, to tell people with the same name apart.
     */
    public function context(): string
    {
        if ($this->delegate) {
            $committee = $this->delegate->allocatedCommittee;

            return collect([$committee?->code, $this->delegate->allocated_portfolio])->filter()->join(' · ');
        }

        return $this->ambassador ? collect([$this->ambassador->code, $this->ambassador->institution])->filter()->join(' · ') : '';
    }

    /**
     * Things staff should look at before sending, unless someone has already checked them.
     *
     * @return list<array{field: string, text: string}>
     */
    public function problems(): array
    {
        return CertificateChecks::for($this);
    }

    public function needsCheck(): bool
    {
        return $this->checked_at === null && $this->problems() !== [];
    }

    public function wasTidied(): bool
    {
        return $this->name !== $this->original_name;
    }

    public function fileName(string $extension = 'pdf'): string
    {
        return Str::slug(config('conference.name').' '.$this->template->title.' '.$this->name).'.'.$extension;
    }

    /**
     * The most recent log entry for a certificate email sent to this address.
     */
    public function lastMailLog(): ?MailLog
    {
        return MailLog::where('to', $this->email)
            ->where('notification', CertificateIssued::class)
            ->latest('id')
            ->first();
    }
}
