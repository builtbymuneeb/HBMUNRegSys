<?php

use App\Actions\Certificates\AddCertificateRecipients;
use App\Enums\PageAccess;
use App\Enums\UserRole;
use App\Models\CampusAmbassador;
use App\Models\Certificate;
use App\Models\CertificateTemplate;
use App\Models\Delegate;
use App\Models\MailLog;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\CertificateIssued;
use App\Support\CertificateChecks;
use App\Support\CertificateRenderer;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(fn () => Storage::fake('local'));

function certificateFont(): string
{
    foreach (['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf'] as $font) {
        if (is_file($font)) {
            return $font;
        }
    }

    test()->markTestSkipped('No TrueType font on this machine.');
}

function readyTemplate(string $audience = CertificateTemplate::DELEGATES): CertificateTemplate
{
    $image = imagecreatetruecolor(400, 283);
    ob_start();
    imagepng($image);
    Storage::disk('local')->put('certificate-designs/design.png', ob_get_clean());
    Storage::disk('local')->put('certificate-fonts/font.ttf', file_get_contents(certificateFont()));

    return CertificateTemplate::create([
        'title' => 'Certificate of participation',
        'audience' => $audience,
        'image_path' => 'certificate-designs/design.png',
        'font_path' => 'certificate-fonts/font.ttf',
        'font_name' => 'Test font',
    ]);
}

function certificateDelegate(array $attributes = [], bool $verified = true): Delegate
{
    $registration = $verified ? Registration::factory()->verified()->create() : Registration::factory()->create();

    return Delegate::factory()->for($registration)->create(['user_id' => User::factory()->create()->id, ...$attributes]);
}

function certificateStaff(UserRole $role = UserRole::Registrations, array $pageAccess = []): User
{
    return User::factory()->role($role)->create(['page_access' => $pageAccess ?: null]);
}

test('names are tidied for printing', function (string $typed, string $printed) {
    expect(CertificateChecks::tidyName($typed))->toBe($printed);
})->with([
    ['MUHAMMAD ALI KHAN', 'Muhammad Ali Khan'],
    ['ayesha  siddiqui ', 'Ayesha Siddiqui'],
    ['muhammad Ali', 'Muhammad Ali'],
    ['Syed Hassan McDonald', 'Syed Hassan McDonald'],
    ['M.Ali Raza', 'M. Ali Raza'],
    ['zara-noor ahmed', 'Zara-Noor Ahmed'],
]);

test('details worth a second look are flagged', function () {
    MailLog::create(['status' => MailLog::FAILED, 'to' => 'bounced@gmail.com', 'error' => '550']);

    expect(collect(CertificateChecks::emailProblems('ali@gmial.com'))->pluck('text')->join(' '))->toContain('gmail.com')
        ->and(CertificateChecks::emailProblems('not-an-email'))->not->toBeEmpty()
        ->and(CertificateChecks::emailProblems('ali@nowhere.invalid'))->not->toBeEmpty()
        ->and(CertificateChecks::emailProblems('ali@gmail.com'))->toBeEmpty()
        ->and(CertificateChecks::phoneProblems('0300 1234567'))->toBeEmpty()
        ->and(CertificateChecks::phoneProblems('+92-300-1234567'))->toBeEmpty()
        ->and(CertificateChecks::phoneProblems('12345'))->not->toBeEmpty()
        ->and(CertificateChecks::nameProblems('Ali'))->not->toBeEmpty()
        ->and(CertificateChecks::nameProblems('Ali Khan 2'))->not->toBeEmpty()
        ->and(CertificateChecks::nameProblems('Ali Khan'))->toBeEmpty()
        ->and(CertificateChecks::emailProblems('Bounced@gmail.com'))->not->toBeEmpty();
});

test('adding everyone covers verified delegates only, once each, without touching registrations', function () {
    $template = readyTemplate();
    $verified = certificateDelegate(['name' => 'SARA  AHMED', 'email' => 'sara@gmail.com']);
    certificateDelegate(verified: false);

    expect(app(AddCertificateRecipients::class)->handle($template))->toBe(Certificate::count())
        ->and(app(AddCertificateRecipients::class)->handle($template))->toBe(0);

    $certificate = Certificate::where('delegate_id', $verified->id)->sole();

    expect($certificate->name)->toBe('Sara Ahmed')
        ->and($certificate->original_name)->toBe('SARA  AHMED')
        ->and($verified->fresh()->name)->toBe('SARA  AHMED')
        ->and(Certificate::whereHas('delegate.registration', fn ($query) => $query->where('status', '!=', 'verified'))->count())->toBe(0);
});

test('ambassador certificates go to every campus ambassador', function () {
    $template = readyTemplate(CertificateTemplate::AMBASSADORS);
    CampusAmbassador::factory()->count(3)->create();

    expect(app(AddCertificateRecipients::class)->handle($template))->toBe(3);
});

test('the renderer makes a one page PDF', function () {
    $template = readyTemplate();
    $certificate = $template->certificates()->create(['original_name' => 'Ali Khan', 'name' => 'Ali Khan', 'email' => 'ali@gmail.com']);

    $pdf = app(CertificateRenderer::class)->pdf($certificate);

    expect($pdf)->toStartWith('%PDF-1.4')->toContain('/DCTDecode')->toEndWith("%%EOF\n")
        ->and(Storage::disk('local')->files('certificates'))->toHaveCount(1);

    // A name fix replaces the stored copy.
    $certificate->update(['name' => 'Ali Raza Khan']);
    app(CertificateRenderer::class)->pdf($certificate->fresh());
    expect(Storage::disk('local')->files('certificates'))->toHaveCount(1);
});

test('people download their own certificate only once it is released', function () {
    $template = readyTemplate();
    $delegate = certificateDelegate();
    $other = certificateDelegate();
    app(AddCertificateRecipients::class)->handle($template);
    $certificate = Certificate::where('delegate_id', $delegate->id)->sole();

    $this->actingAs($delegate->user)->get(route('certificates.download', $certificate))->assertNotFound();
    $this->actingAs($delegate->user)->get(route('dashboard'))->assertDontSee('data-test="my-certificates"', false);

    $certificate->update(['released_at' => now()]);

    $this->actingAs($delegate->user)->get(route('dashboard'))->assertSee('data-test="my-certificates"', false)->assertSeeText('Certificate of participation');
    $this->actingAs($delegate->user)->get(route('certificates.download', $certificate))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($certificate->fresh()->downloaded_at)->not->toBeNull();

    $this->actingAs($other->user)->get(route('certificates.download', $certificate))->assertNotFound();
});

test('people see their certificate on the dashboard and can get it as a PNG too', function () {
    $template = readyTemplate();
    $delegate = certificateDelegate();
    $other = certificateDelegate();
    app(AddCertificateRecipients::class)->handle($template);
    $certificate = Certificate::where('delegate_id', $delegate->id)->sole();
    $certificate->update(['released_at' => now()]);

    $this->actingAs($delegate->user)->get(route('dashboard'))
        ->assertSee(route('certificates.download', [$certificate, 'preview']), false)
        ->assertSee('data-test="certificate-png"', false)
        ->assertSee('data-test="certificate-pdf"', false);

    // The dashboard image doesn't count as a download.
    $this->actingAs($delegate->user)->get(route('certificates.download', [$certificate, 'preview']))
        ->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect($certificate->fresh()->downloaded_at)->toBeNull();

    $png = $this->actingAs($delegate->user)->get(route('certificates.download', [$certificate, 'png']));
    $png->assertOk()->assertHeader('Content-Type', 'image/png');
    expect(str_starts_with($png->getContent(), "\x89PNG"))->toBeTrue()
        ->and($png->headers->get('Content-Disposition'))->toContain('.png')
        ->and($certificate->fresh()->downloaded_at)->not->toBeNull();

    $this->actingAs($other->user)->get(route('certificates.download', [$certificate, 'png']))->assertNotFound();
    $this->actingAs($delegate->user)->get('/certificates/'.$certificate->id.'/gif')->assertNotFound();
});

test('an admin viewing as a delegate sees that delegate’s certificate', function () {
    $template = readyTemplate();
    $delegate = certificateDelegate();
    app(AddCertificateRecipients::class)->handle($template);
    Certificate::query()->update(['released_at' => now()]);
    $admin = certificateStaff(UserRole::Admin);
    $admin->setRelation('delegate', $delegate);

    expect(Certificate::ownedBy($admin)->released()->pluck('delegate_id')->all())->toBe([$delegate->id])
        ->and(Certificate::ownedBy(certificateStaff(UserRole::Admin))->count())->toBe(0);
});

test('an admin viewing as a delegate can download that delegate’s certificate without marking it downloaded', function () {
    $template = readyTemplate();
    $delegate = certificateDelegate();
    app(AddCertificateRecipients::class)->handle($template);
    $certificate = Certificate::sole();
    $certificate->update(['released_at' => now()]);
    $admin = certificateStaff(UserRole::Admin);

    $this->actingAs($admin)
        ->post(route('role-preview.store'), ['role' => UserRole::Delegate->value, 'delegate' => $delegate->id]);

    $this->actingAs($admin)->get(route('certificates.download', $certificate))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($certificate->fresh()->downloaded_at)->toBeNull();
});

test('an ambassador sees their released certificate on their portal home', function () {
    $template = readyTemplate(CertificateTemplate::AMBASSADORS);
    $user = User::factory()->role(UserRole::Ambassador)->create();
    $ambassador = CampusAmbassador::factory()->create();
    $ambassador->forceFill(['user_id' => $user->id])->save();
    app(AddCertificateRecipients::class)->handle($template);
    Certificate::query()->update(['released_at' => now()]);

    $this->actingAs($user)->get(route('dashboard'))->assertSee('data-test="my-certificates"', false);
    $this->actingAs($user)->get(route('certificates.download', Certificate::sole()))->assertOk();
});

test('staff email a certificate with the PDF attached and it is released', function () {
    Notification::fake();
    $template = readyTemplate();
    certificateDelegate(['name' => 'Hina Malik', 'email' => 'hina@gmail.com', 'phone' => '03001234567']);
    app(AddCertificateRecipients::class)->handle($template);
    $certificate = Certificate::sole();
    $staff = certificateStaff();

    Livewire::actingAs($staff)->test('pages::staff.certificates')
        ->assertSee('Hina Malik')
        ->call('email', $certificate->id);

    Notification::assertSentTo(new AnonymousNotifiable, CertificateIssued::class, function (CertificateIssued $notification, array $channels, AnonymousNotifiable $notifiable) use ($certificate) {
        $mail = $notification->toMail($notifiable);

        return array_key_first($notifiable->routes['mail']) === 'hina@gmail.com'
            && $notification->certificate->is($certificate)
            && count($mail->rawAttachments) === 1
            && $mail->rawAttachments[0]['options']['mime'] === 'application/pdf';
    });

    expect($certificate->fresh())
        ->last_emailed_by->toBe($staff->id)
        ->email_count->toBe(1)
        ->released_at->not->toBeNull();
});

test('flagged certificates are not emailed until fixed or marked checked', function () {
    Notification::fake();
    $template = readyTemplate();
    certificateDelegate(['name' => 'Usman Tariq', 'email' => 'usman@gmial.com', 'phone' => '03001234567']);
    app(AddCertificateRecipients::class)->handle($template);
    $certificate = Certificate::sole();

    $page = Livewire::actingAs(certificateStaff())->test('pages::staff.certificates')
        ->call('email', $certificate->id);
    Notification::assertNothingSent();

    $page->call('edit', $certificate->id)
        ->set('editEmail', 'usman@gmail.com')
        ->call('saveEdit')
        ->assertHasNoErrors()
        ->call('email', $certificate->id);

    Notification::assertCount(1);
    expect($certificate->delegate->fresh()->email)->toBe('usman@gmial.com');
});

test('marking as checked lets a flagged certificate through', function () {
    Notification::fake();
    $template = readyTemplate();
    certificateDelegate(['name' => 'Bilal', 'email' => 'bilal@gmail.com', 'phone' => '03001234567']);
    app(AddCertificateRecipients::class)->handle($template);
    $certificate = Certificate::sole();

    Livewire::actingAs(certificateStaff())->test('pages::staff.certificates')
        ->call('toggleChecked', $certificate->id)
        ->call('email', $certificate->id);

    Notification::assertCount(1);
});

test('release to dashboards skips people still flagged', function () {
    $template = readyTemplate();
    certificateDelegate(['name' => 'Fine Person', 'email' => 'fine@gmail.com', 'phone' => '03001234567']);
    certificateDelegate(['name' => 'Typo Person', 'email' => 'typo@gmial.com', 'phone' => '03001234567']);
    app(AddCertificateRecipients::class)->handle($template);

    Livewire::actingAs(certificateStaff())->test('pages::staff.certificates')->call('releaseReady');

    expect(Certificate::released()->pluck('name')->all())->toBe(['Fine Person']);
});

test('view only staff can look but not send', function () {
    Notification::fake();
    $template = readyTemplate();
    certificateDelegate(['name' => 'Hina Malik', 'email' => 'hina@gmail.com', 'phone' => '03001234567']);
    app(AddCertificateRecipients::class)->handle($template);
    $viewer = certificateStaff(UserRole::OtherManagement, ['certificates' => PageAccess::View->value]);

    $this->actingAs($viewer)->get(route('staff.certificates'))->assertOk()->assertSeeText('Hina Malik');
    Livewire::actingAs($viewer)->test('pages::staff.certificates')->call('email', Certificate::sole()->id);

    Notification::assertNothingSent();
});

test('people without access cannot open the page or preview certificates', function () {
    $template = readyTemplate();
    $delegate = certificateDelegate();
    app(AddCertificateRecipients::class)->handle($template);

    $this->actingAs(certificateStaff(UserRole::OtherManagement))->get(route('staff.certificates'))->assertForbidden();
    $this->actingAs($delegate->user)->get(route('staff.certificates.preview', $template))->assertForbidden();
});

test('staff upload a design and font and see a preview', function () {
    $template = CertificateTemplate::create(['title' => 'Participation', 'audience' => CertificateTemplate::DELEGATES]);
    $image = UploadedFile::fake()->image('design.png', 800, 566);
    $font = UploadedFile::fake()->createWithContent('Amsterdam Four.ttf', file_get_contents(certificateFont()));
    $staff = certificateStaff();

    Livewire::actingAs($staff)->test('pages::staff.certificates', ['templateId' => $template->id])
        ->set('image', $image)
        ->set('font', $font)
        ->call('saveTemplate')
        ->assertHasNoErrors()
        ->call('placeName', 0.5, 0.6);

    $template->refresh();
    expect($template->isReady())->toBeTrue()
        ->and($template->font_name)->toBe('Amsterdam Four')
        ->and($template->name_y)->toBe(0.6);

    $this->actingAs($staff)->get(route('staff.certificates.preview', $template))
        ->assertOk()->assertHeader('Content-Type', 'image/jpeg');
});
