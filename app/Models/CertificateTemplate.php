<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A certificate design: the exported Canva image, the font for the name and where the name goes.
 *
 * @property int $id
 * @property string $title
 * @property string $audience
 * @property string|null $image_path
 * @property string|null $font_path
 * @property string|null $font_name
 * @property float $name_x
 * @property float $name_y
 * @property float $name_size
 * @property float $name_max_width
 * @property string $name_color
 * @property string|null $email_subject
 * @property string|null $email_body
 * @property Carbon|null $updated_at
 */
#[Fillable(['title', 'audience', 'image_path', 'font_path', 'font_name', 'name_x', 'name_y', 'name_size', 'name_max_width', 'name_color', 'email_subject', 'email_body'])]
class CertificateTemplate extends Model
{
    public const DELEGATES = 'delegates';

    public const AMBASSADORS = 'ambassadors';

    protected function casts(): array
    {
        return [
            'name_x' => 'float',
            'name_y' => 'float',
            'name_size' => 'float',
            'name_max_width' => 'float',
        ];
    }

    /**
     * @return HasMany<Certificate, $this>
     */
    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    public function audienceLabel(): string
    {
        return $this->audience === self::AMBASSADORS ? __('Campus ambassadors') : __('Verified delegates');
    }

    /**
     * Whether it has everything needed to draw a certificate.
     */
    public function isReady(): bool
    {
        return filled($this->image_path) && filled($this->font_path);
    }

    public function emailSubject(): string
    {
        return $this->email_subject ?: __('Your :conference :title', ['conference' => config('conference.name'), 'title' => $this->title]);
    }

    public function emailBody(): string
    {
        return $this->email_body ?: __('Thank you for being part of :conference. Your certificate is attached to this email, and you can download it again any time from your dashboard.', ['conference' => config('conference.name')]);
    }

    /**
     * A version stamp that changes whenever the design or name placement changes.
     */
    public function version(): string
    {
        return substr(md5(implode('|', [$this->image_path, $this->font_path, $this->name_x, $this->name_y, $this->name_size, $this->name_max_width, $this->name_color])), 0, 10);
    }
}
