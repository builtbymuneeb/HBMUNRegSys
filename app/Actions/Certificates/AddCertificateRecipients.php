<?php

namespace App\Actions\Certificates;

use App\Enums\RegistrationStatus;
use App\Models\CampusAmbassador;
use App\Models\Certificate;
use App\Models\CertificateTemplate;
use App\Models\Delegate;
use App\Support\CertificateChecks;

/**
 * Gives everyone in a certificate's audience a certificate, with their name tidied for printing.
 * People who already have one are left alone, so it is safe to run again after late changes.
 */
class AddCertificateRecipients
{
    /**
     * @return int How many certificates were added.
     */
    public function handle(CertificateTemplate $template): int
    {
        $added = 0;

        if ($template->audience === CertificateTemplate::AMBASSADORS) {
            $taken = $template->certificates()->whereNotNull('campus_ambassador_id')->pluck('campus_ambassador_id')->all();

            foreach (CampusAmbassador::whereNotIn('id', $taken)->orderBy('name')->get() as $ambassador) {
                $this->add($template, ['campus_ambassador_id' => $ambassador->id], $ambassador->name, (string) $ambassador->email, $ambassador->phone);
                $added++;
            }

            return $added;
        }

        $taken = $template->certificates()->whereNotNull('delegate_id')->pluck('delegate_id')->all();

        $delegates = Delegate::query()
            ->whereHas('registration', fn ($query) => $query->where('status', RegistrationStatus::Verified))
            ->whereNotIn('id', $taken)
            ->orderBy('name')
            ->get();

        foreach ($delegates as $delegate) {
            $this->add($template, ['delegate_id' => $delegate->id], $delegate->name, $delegate->email, $delegate->phone);
            $added++;
        }

        return $added;
    }

    /**
     * @param  array<string, int>  $owner
     */
    private function add(CertificateTemplate $template, array $owner, string $name, string $email, ?string $phone): Certificate
    {
        return $template->certificates()->create([
            ...$owner,
            'original_name' => $name,
            'name' => CertificateChecks::tidyName($name),
            'email' => trim($email),
            'phone' => $phone !== null ? trim($phone) : null,
        ]);
    }
}
