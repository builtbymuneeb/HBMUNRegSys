<?php

namespace App\Support;

use App\Enums\RegistrationStatus;
use App\Models\Certificate;
use App\Models\MailLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Tidies names for printing and spots names, emails and phone numbers worth a second look.
 */
class CertificateChecks
{
    /**
     * Common misspellings of big email providers, and what was probably meant.
     */
    public const DOMAIN_TYPOS = [
        'gmial.com' => 'gmail.com', 'gamil.com' => 'gmail.com', 'gmai.com' => 'gmail.com', 'gmal.com' => 'gmail.com',
        'gmil.com' => 'gmail.com', 'gmaill.com' => 'gmail.com', 'gmail.co' => 'gmail.com', 'gmail.con' => 'gmail.com',
        'gmail.cm' => 'gmail.com', 'gmail.om' => 'gmail.com', 'gmail.comm' => 'gmail.com', 'gnail.com' => 'gmail.com',
        'gmail.cim' => 'gmail.com', 'gmail.vom' => 'gmail.com', 'gmail.xom' => 'gmail.com', 'gmali.com' => 'gmail.com',
        'gemail.com' => 'gmail.com', 'g.mail.com' => 'gmail.com', 'gmail.pk' => 'gmail.com', 'gmail' => 'gmail.com',
        'yaho.com' => 'yahoo.com', 'yahooo.com' => 'yahoo.com', 'yahoo.co' => 'yahoo.com', 'yahoo.con' => 'yahoo.com', 'yhoo.com' => 'yahoo.com',
        'hotmial.com' => 'hotmail.com', 'hotmal.com' => 'hotmail.com', 'hotmail.co' => 'hotmail.com', 'hotmail.con' => 'hotmail.com', 'hotmai.com' => 'hotmail.com',
        'outlok.com' => 'outlook.com', 'outlook.co' => 'outlook.com', 'outlook.con' => 'outlook.com', 'outllok.com' => 'outlook.com',
        'iclod.com' => 'icloud.com', 'icloud.co' => 'icloud.com', 'icoud.com' => 'icloud.com',
    ];

    /**
     * A name as it should be printed: no stray spaces, and in normal capitals when it was typed
     * all in capitals or all in small letters. Names typed in mixed case are left as they are.
     */
    public static function tidyName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $name = (string) preg_replace('/\s*([.,])\s*(?=\S)/u', '$1 ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), " ,");

        $letters = (string) preg_replace('/[^\p{L}]/u', '', $name);

        if ($letters !== '' && ($letters === mb_strtoupper($letters) || $letters === mb_strtolower($letters))) {
            return mb_convert_case(mb_strtolower($name), MB_CASE_TITLE, 'UTF-8');
        }

        // Mixed case: only lift a word that starts with a small letter ("muhammad Ali").
        return implode(' ', array_map(
            fn (string $word) => preg_match('/^\p{Ll}/u', $word) && mb_strlen($word) > 1 ? mb_strtoupper(mb_substr($word, 0, 1)).mb_substr($word, 1) : $word,
            explode(' ', $name),
        ));
    }

    /**
     * @return list<array{field: string, text: string}>
     */
    public static function for(Certificate $certificate): array
    {
        return [
            ...self::nameProblems($certificate->name),
            ...self::emailProblems($certificate->email),
            ...self::phoneProblems($certificate->phone),
            ...self::recordProblems($certificate),
        ];
    }

    /**
     * @return list<array{field: string, text: string}>
     */
    public static function nameProblems(string $name): array
    {
        $problems = [];

        if (mb_strlen($name) < 3) {
            $problems[] = ['field' => 'name', 'text' => __('Name is very short')];
        } elseif (! str_contains($name, ' ')) {
            $problems[] = ['field' => 'name', 'text' => __('Only one name, no surname')];
        }

        if (preg_match('/[^\p{L}\p{M}\s.\'’\-]/u', $name)) {
            $problems[] = ['field' => 'name', 'text' => __('Name has numbers or symbols')];
        }

        if (mb_strlen($name) > 32) {
            $problems[] = ['field' => 'name', 'text' => __('Long name, it will print smaller')];
        }

        return $problems;
    }

    /**
     * @return list<array{field: string, text: string}>
     */
    public static function emailProblems(?string $email): array
    {
        $email = trim((string) $email);

        if ($email === '') {
            return [['field' => 'email', 'text' => __('No email')]];
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [['field' => 'email', 'text' => __('Email doesn’t look valid')]];
        }

        $problems = [];
        $domain = Str::lower(Str::after($email, '@'));

        if (isset(self::DOMAIN_TYPOS[$domain])) {
            $problems[] = ['field' => 'email', 'text' => __('Probably a typo for @:domain', ['domain' => self::DOMAIN_TYPOS[$domain]])];
        } elseif (! self::domainTakesMail($domain)) {
            $problems[] = ['field' => 'email', 'text' => __('@:domain can’t receive email', ['domain' => $domain])];
        }

        $failedBefore = once(fn () => MailLog::where('status', MailLog::FAILED)->pluck('to')->map(fn ($to) => Str::lower($to))->flip()->all());

        if (isset($failedBefore[Str::lower($email)])) {
            $problems[] = ['field' => 'email', 'text' => __('An email to this address failed before')];
        }

        return $problems;
    }

    /**
     * @return list<array{field: string, text: string}>
     */
    public static function phoneProblems(?string $phone): array
    {
        if (blank($phone)) {
            return [['field' => 'phone', 'text' => __('No phone number')]];
        }

        if (! preg_match('/^(\+92|0092|92|0)3\d{9}$/', (string) preg_replace('/[\s\-().]/', '', $phone))) {
            return [['field' => 'phone', 'text' => __('Not a Pakistani mobile number')]];
        }

        return [];
    }

    /**
     * @return list<array{field: string, text: string}>
     */
    public static function recordProblems(Certificate $certificate): array
    {
        if ($certificate->delegate_id && $certificate->delegate?->registration?->status !== RegistrationStatus::Verified) {
            return [['field' => 'record', 'text' => __('Registration is no longer verified')]];
        }

        if ($certificate->delegate_id === null && $certificate->campus_ambassador_id === null) {
            return [['field' => 'record', 'text' => __('Their registration was deleted')]];
        }

        return [];
    }

    /**
     * Whether the domain has a mail server. Looked up once a day per domain.
     */
    public static function domainTakesMail(string $domain): bool
    {
        if (app()->runningUnitTests()) {
            return ! str_ends_with($domain, '.invalid');
        }

        return Cache::remember('mail-domain:'.$domain, now()->addDay(), fn () => checkdnsrr($domain, 'MX') || checkdnsrr($domain, 'A'));
    }
}
