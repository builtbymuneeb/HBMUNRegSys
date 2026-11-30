<?php

use App\Actions\Certificates\AddCertificateRecipients;
use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\CertificateTemplate;
use App\Models\MailLog;
use App\Notifications\CertificateIssued;
use App\Support\CertificateChecks;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Title('Certificates')] class extends Component {
    use WithFileUploads;

    #[Url(as: 'design')]
    public ?int $templateId = null;

    #[Url]
    public string $search = '';

    #[Url]
    public string $show = '';

    // A new certificate type.
    public string $newTitle = '';

    public string $newAudience = CertificateTemplate::DELEGATES;

    // The selected design's settings.
    public string $title = '';

    /** @var TemporaryUploadedFile|null */
    public $image;

    /** @var TemporaryUploadedFile|null */
    public $font;

    public float $nameX = 0.5;

    public float $nameY = 0.49;

    public float $nameSize = 0.075;

    public float $nameMaxWidth = 0.55;

    public string $nameColor = '#ffffff';

    public string $emailSubject = '';

    public string $emailBody = '';

    public string $previewName = '';

    public bool $designOpen = false;

    // The certificate being corrected.
    public ?int $editingId = null;

    public string $editName = '';

    public string $editEmail = '';

    public string $editPhone = '';

    public function mount(): void
    {
        $this->templateId ??= CertificateTemplate::orderBy('id')->value('id');
        $this->loadTemplate();
        $this->designOpen = $this->template !== null && ! $this->template->isReady();
    }

    public function updatedTemplateId(): void
    {
        unset($this->template, $this->certificates);
        $this->loadTemplate();
    }

    protected function loadTemplate(): void
    {
        $template = $this->template;

        if (! $template) {
            return;
        }

        $this->title = $template->title;
        $this->nameX = $template->name_x;
        $this->nameY = $template->name_y;
        $this->nameSize = $template->name_size;
        $this->nameMaxWidth = $template->name_max_width;
        $this->nameColor = $template->name_color;
        $this->emailSubject = (string) $template->email_subject;
        $this->emailBody = (string) $template->email_body;
        $this->reset('image', 'font');
    }

    /**
     * @return Collection<int, CertificateTemplate>
     */
    #[Computed]
    public function templates(): Collection
    {
        return CertificateTemplate::withCount('certificates')->orderBy('id')->get();
    }

    #[Computed]
    public function template(): ?CertificateTemplate
    {
        return $this->templateId ? CertificateTemplate::find($this->templateId) : null;
    }

    /**
     * Every certificate of the selected design, with its problems worked out once.
     *
     * @return \Illuminate\Support\Collection<int, array{certificate: Certificate, problems: list<array{field: string, text: string}>, mail: ?MailLog}>
     */
    #[Computed]
    public function rows(): \Illuminate\Support\Collection
    {
        if (! $this->template) {
            return collect();
        }

        $certificates = $this->template->certificates()
            ->with(['template', 'delegate.registration', 'delegate.allocatedCommittee', 'ambassador', 'checker', 'emailer'])
            ->orderBy('name')
            ->get();

        $logs = MailLog::where('notification', CertificateIssued::class)
            ->whereIn('to', $certificates->pluck('email'))
            ->orderBy('id')
            ->get()
            ->keyBy(fn (MailLog $log) => Str::lower($log->to));

        return $certificates->map(fn (Certificate $certificate) => [
            'certificate' => $certificate,
            'problems' => $certificate->problems(),
            'mail' => $logs[Str::lower($certificate->email)] ?? null,
        ]);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function counts(): array
    {
        $rows = $this->rows;

        return [
            'all' => $rows->count(),
            'check' => $rows->filter(fn ($row) => $row['problems'] && ! $row['certificate']->checked_at)->count(),
            'tidied' => $rows->filter(fn ($row) => $row['certificate']->wasTidied())->count(),
            'unsent' => $rows->filter(fn ($row) => ! $row['certificate']->last_emailed_at)->count(),
            'sent' => $rows->filter(fn ($row) => $row['certificate']->last_emailed_at)->count(),
            'failed' => $rows->filter(fn ($row) => $row['mail']?->failed())->count(),
            'released' => $rows->filter(fn ($row) => $row['certificate']->released_at)->count(),
            'downloaded' => $rows->filter(fn ($row) => $row['certificate']->downloaded_at)->count(),
        ];
    }

    #[Computed]
    public function visibleRows(): \Illuminate\Support\Collection
    {
        $search = Str::lower(trim($this->search));

        return $this->rows
            ->filter(fn ($row) => match ($this->show) {
                'check' => $row['problems'] && ! $row['certificate']->checked_at,
                'tidied' => $row['certificate']->wasTidied(),
                'unsent' => ! $row['certificate']->last_emailed_at,
                'sent' => (bool) $row['certificate']->last_emailed_at,
                'failed' => (bool) $row['mail']?->failed(),
                default => true,
            })
            ->filter(fn ($row) => $search === '' || Str::contains(Str::lower(implode(' ', [
                $row['certificate']->name, $row['certificate']->original_name, $row['certificate']->email, $row['certificate']->phone, $row['certificate']->context(),
            ])), $search))
            ->values();
    }

    public function showStatus(string $show): void
    {
        $this->show = $show;
    }

    public function createTemplate(): void
    {
        Gate::authorize('edit-page', 'certificates');

        $validated = $this->validate([
            'newTitle' => ['required', 'string', 'max:120'],
            'newAudience' => ['required', Rule::in([CertificateTemplate::DELEGATES, CertificateTemplate::AMBASSADORS])],
        ], attributes: ['newTitle' => 'name', 'newAudience' => 'who gets it']);

        $template = CertificateTemplate::create(['title' => $validated['newTitle'], 'audience' => $validated['newAudience']]);
        AuditLog::record('certificate_template_created', $template, Auth::user(), ['title' => $template->title]);

        $this->reset('newTitle');
        $this->templateId = $template->id;
        $this->updatedTemplateId();
        $this->designOpen = true;
        Flux::modal('new-template')->close();
        Flux::toast(variant: 'success', text: __('Added. Now upload the design and the font.'));
    }

    public function saveTemplate(): void
    {
        Gate::authorize('edit-page', 'certificates');

        $template = $this->template ?? abort(404);

        $validated = $this->validate([
            'title' => ['required', 'string', 'max:120'],
            'image' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:12288'],
            'font' => ['nullable', 'file', 'extensions:ttf,otf', 'max:5120'],
            'nameX' => ['required', 'numeric', 'between:0,1'],
            'nameY' => ['required', 'numeric', 'between:0,1'],
            'nameSize' => ['required', 'numeric', 'between:0.01,0.3'],
            'nameMaxWidth' => ['required', 'numeric', 'between:0.05,1'],
            'nameColor' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'emailSubject' => ['nullable', 'string', 'max:200'],
            'emailBody' => ['nullable', 'string', 'max:3000'],
        ]);

        $changes = [
            'title' => $validated['title'],
            'name_x' => $validated['nameX'],
            'name_y' => $validated['nameY'],
            'name_size' => $validated['nameSize'],
            'name_max_width' => $validated['nameMaxWidth'],
            'name_color' => Str::lower($validated['nameColor']),
            'email_subject' => $validated['emailSubject'] ?: null,
            'email_body' => $validated['emailBody'] ?: null,
        ];

        if ($this->image) {
            if (@getimagesize($this->image->getRealPath()) === false) {
                $this->addError('image', __('That file isn’t an image we can read.'));

                return;
            }

            $template->image_path && Storage::disk('local')->delete($template->image_path);
            $changes['image_path'] = $this->image->store('certificate-designs', 'local');
        }

        if ($this->font) {
            if (@imagettfbbox(20, 0, $this->font->getRealPath(), 'Test') === false) {
                $this->addError('font', __('That font file couldn’t be read. Try the .ttf version.'));

                return;
            }

            $template->font_path && Storage::disk('local')->delete($template->font_path);
            $changes['font_path'] = $this->font->storeAs('certificate-fonts', Str::random(20).'.'.Str::lower($this->font->getClientOriginalExtension()), 'local');
            $changes['font_name'] = pathinfo($this->font->getClientOriginalName(), PATHINFO_FILENAME);
        }

        $template->update($changes);
        AuditLog::record('certificate_template_updated', $template, Auth::user(), ['title' => $template->title]);

        $this->reset('image', 'font');
        unset($this->template, $this->templates, $this->rows);
        Flux::toast(variant: 'success', text: __('Design saved.'));
    }

    /**
     * Clicking the preview puts the middle of the name's baseline there.
     */
    public function placeName(float $x, float $y): void
    {
        $this->nameX = round(max(0, min(1, $x)), 4);
        $this->nameY = round(max(0, min(1, $y)), 4);
        $this->saveTemplate();
    }

    public function addRecipients(AddCertificateRecipients $action): void
    {
        Gate::authorize('edit-page', 'certificates');

        $added = $action->handle($this->template ?? abort(404));
        AuditLog::record('certificate_recipients_added', $this->template, Auth::user(), ['added' => $added]);

        unset($this->rows, $this->templates);
        Flux::toast(variant: $added ? 'success' : null, text: $added
            ? trans_choice(':count person added.|:count people added.', $added)
            : __('Everyone already has one.'));
    }

    public function edit(int $id): void
    {
        $certificate = $this->find($id);

        $this->editingId = $certificate->id;
        $this->editName = $certificate->name;
        $this->editEmail = $certificate->email;
        $this->editPhone = (string) $certificate->phone;
        $this->resetErrorBag();

        Flux::modal('edit-certificate')->show();
    }

    public function saveEdit(): void
    {
        Gate::authorize('edit-page', 'certificates');

        $certificate = $this->find((int) $this->editingId);

        $validated = $this->validate([
            'editName' => ['required', 'string', 'max:80'],
            'editEmail' => ['required', 'email', 'max:255'],
            'editPhone' => ['nullable', 'string', 'max:30'],
        ], attributes: ['editName' => 'name', 'editEmail' => 'email', 'editPhone' => 'phone']);

        $before = $certificate->only(['name', 'email', 'phone']);

        $certificate->update([
            'name' => trim((string) preg_replace('/\s+/u', ' ', $validated['editName'])),
            'email' => trim($validated['editEmail']),
            'phone' => trim((string) $validated['editPhone']) ?: null,
        ]);

        AuditLog::record('certificate_edited', $certificate, Auth::user(), ['before' => $before, 'after' => $certificate->only(['name', 'email', 'phone'])]);

        unset($this->rows);
        Flux::modal('edit-certificate')->close();
        Flux::toast(variant: 'success', text: __('Saved.'));
    }

    /**
     * Use the tidied name suggestion, or go back to exactly what they typed.
     */
    public function useOriginalName(): void
    {
        $certificate = $this->find((int) $this->editingId);
        $this->editName = $certificate->original_name;
    }

    public function toggleChecked(int $id): void
    {
        Gate::authorize('edit-page', 'certificates');

        $certificate = $this->find($id);
        $certificate->update($certificate->checked_at
            ? ['checked_at' => null, 'checked_by' => null]
            : ['checked_at' => now(), 'checked_by' => Auth::id()]);

        unset($this->rows);
    }

    public function toggleReleased(int $id): void
    {
        Gate::authorize('edit-page', 'certificates');

        $certificate = $this->find($id);
        $certificate->update(['released_at' => $certificate->released_at ? null : now()]);
        AuditLog::record($certificate->released_at ? 'certificate_released' : 'certificate_hidden', $certificate, Auth::user());

        unset($this->rows);
        Flux::toast(text: $certificate->released_at ? __(':name can now download it.', ['name' => $certificate->name]) : __('Hidden from :name’s dashboard.', ['name' => $certificate->name]));
    }

    /**
     * Show every certificate that has nothing left to check on people's dashboards.
     */
    public function releaseReady(): void
    {
        Gate::authorize('edit-page', 'certificates');

        $ids = $this->rows
            ->filter(fn ($row) => ! $row['certificate']->released_at && (! $row['problems'] || $row['certificate']->checked_at))
            ->map(fn ($row) => $row['certificate']->id);

        Certificate::whereKey($ids)->update(['released_at' => now()]);
        $this->template && AuditLog::record('certificates_released', $this->template, Auth::user(), ['count' => $ids->count()]);

        unset($this->rows);
        Flux::modal('release-ready')->close();
        Flux::toast(variant: 'success', text: trans_choice(':count certificate is now on their dashboard.|:count certificates are now on people’s dashboards.', $ids->count()));
    }

    public function email(int $id): void
    {
        Gate::authorize('edit-page', 'certificates');

        $certificate = $this->find($id);

        if (! $certificate->template->isReady()) {
            Flux::toast(variant: 'danger', text: __('Upload the design and the font first.'));

            return;
        }

        if ($certificate->needsCheck()) {
            Flux::toast(variant: 'warning', text: __('Fix the flagged details first, or tick “Checked” if they’re fine.'));

            return;
        }

        Notification::route('mail', [$certificate->email => $certificate->name])->notify(new CertificateIssued($certificate));

        $certificate->update([
            'last_emailed_at' => now(),
            'last_emailed_by' => Auth::id(),
            'email_count' => $certificate->email_count + 1,
            'released_at' => $certificate->released_at ?? now(),
        ]);

        AuditLog::record('certificate_emailed', $certificate, Auth::user(), ['to' => $certificate->email]);

        unset($this->rows);
        Flux::toast(variant: 'success', text: __('Sending to :email…', ['email' => $certificate->email]));
    }

    protected function find(int $id): Certificate
    {
        return Certificate::with('template')->where('certificate_template_id', $this->templateId)->findOrFail($id);
    }

    #[Computed]
    public function previewUrl(): ?string
    {
        $template = $this->template;

        return $template?->isReady()
            ? route('staff.certificates.preview', ['template' => $template, 'name' => $this->previewName ?: null, 'v' => $template->version()])
            : null;
    }
}; ?>

<div class="flex w-full flex-col gap-6 p-6 lg:p-8">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ __('Certificates') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Check names and emails, then email certificates one by one. Released certificates also appear on people’s dashboards to download.') }}</flux:text>
        </div>
        <flux:modal.trigger name="new-template">
            <flux:button icon="plus" size="sm">{{ __('New certificate type') }}</flux:button>
        </flux:modal.trigger>
    </div>

    @if ($this->templates->isEmpty())
        <flux:callout icon="document-text" :heading="__('No certificates yet')" :text="__('Add a certificate type, for example “Certificate of participation” for verified delegates, then upload its design from Canva.')" />
    @else
        <flux:radio.group wire:model.live="templateId" variant="segmented" class="w-fit max-w-full overflow-x-auto">
            @foreach ($this->templates as $option)
                <flux:radio :value="$option->id" :label="$option->title.' · '.$option->certificates_count" />
            @endforeach
        </flux:radio.group>
    @endif

    @if ($template = $this->template)
        {{-- Design --}}
        <flux:card class="flex flex-col gap-4">
            <button type="button" wire:click="$toggle('designOpen')" class="flex w-full items-center justify-between gap-3 text-left">
                <div>
                    <flux:heading size="lg">{{ __('Design') }}</flux:heading>
                    <flux:text class="mt-0.5">
                        {{ $template->audienceLabel() }} ·
                        @if ($template->isReady())
                            {{ __('Font: :font', ['font' => $template->font_name]) }}
                        @else
                            <span class="text-amber-500">{{ __('Upload the design and font to start') }}</span>
                        @endif
                    </flux:text>
                </div>
                <flux:icon :name="$designOpen ? 'chevron-up' : 'chevron-down'" class="size-5 text-zinc-400" />
            </button>

            @if ($designOpen)
                <div class="grid gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                    <div class="flex flex-col gap-2">
                        @if ($this->previewUrl)
                            <div x-data style="cursor: crosshair" class="relative overflow-hidden rounded-lg border border-zinc-200 dark:border-white/10">
                                <img src="{{ $this->previewUrl }}" alt="{{ __('Preview') }}" class="block w-full select-none" wire:loading.class="opacity-60" data-test="certificate-preview"
                                    x-on:click="const r = $el.getBoundingClientRect(); $wire.placeName((event.clientX - r.left) / r.width, (event.clientY - r.top) / r.height)" />
                                <div class="pointer-events-none absolute h-px bg-red-500/70" style="left: {{ ($template->name_x - $template->name_max_width / 2) * 100 }}%; width: {{ $template->name_max_width * 100 }}%; top: {{ $template->name_y * 100 }}%"></div>
                            </div>
                            <flux:text class="text-xs">{{ __('Click where the middle of the name should sit (on the line). The red line shows the widest a name may get; longer names shrink to fit.') }}</flux:text>
                            <flux:input wire:model.live.debounce.600ms="previewName" size="sm" :placeholder="__('Try a name…')" icon="pencil" />
                        @else
                            <div style="aspect-ratio: 1.414" class="flex items-center justify-center rounded-lg border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-white/15">
                                {{ __('The preview appears once the design and font are uploaded.') }}
                            </div>
                        @endif
                    </div>

                    <form wire:submit="saveTemplate" class="flex flex-col gap-4">
                        <flux:input wire:model="title" :label="__('Name of this certificate')" />
                        <flux:input type="file" wire:model="image" accept="image/png,image/jpeg,image/webp" :label="__('Design (PNG, JPG or WebP from Canva, without the name)')"
                            :description="$template->image_path ? __('Uploaded. Choose a file only to replace it.') : null" />
                        <flux:input type="file" wire:model="font" accept=".ttf,.otf" :label="__('Font for the name (.ttf or .otf)')"
                            :description="$template->font_name ? __('Using :font. Choose a file only to replace it.', ['font' => $template->font_name]) : null" />
                        <div class="grid grid-cols-2 gap-3">
                            <flux:input type="number" step="0.005" wire:model="nameSize" :label="__('Name size')" :description="__('Share of the height, e.g. 0.075')" />
                            <flux:input type="number" step="0.01" wire:model="nameMaxWidth" :label="__('Widest')" :description="__('Share of the width, e.g. 0.55')" />
                            <flux:input type="number" step="0.002" wire:model="nameX" :label="__('Across')" :description="__('0.5 is the middle')" />
                            <flux:input type="number" step="0.002" wire:model="nameY" :label="__('Down')" :description="__('Where the name sits')" />
                        </div>
                        <flux:input type="color" wire:model="nameColor" :label="__('Name colour')" class="max-w-32" />
                        <flux:input wire:model="emailSubject" :label="__('Email subject')" :placeholder="$template->emailSubject()" />
                        <flux:textarea wire:model="emailBody" rows="4" :label="__('Email message')" :placeholder="$template->emailBody()" :description="__('Starts with “Dear [name],”. Leave empty to use the text shown.')" />
                        <div class="flex justify-end">
                            <flux:button type="submit" variant="primary">{{ __('Save design') }}</flux:button>
                        </div>
                    </form>
                </div>
            @endif
        </flux:card>

        {{-- Summary --}}
        @php($counts = $this->counts)
        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4 sm:gap-4">
            @foreach ([
                ['', __('People'), $counts['all'], null],
                ['check', __('Need checking'), $counts['check'], $counts['check'] ? 'text-amber-500' : null],
                ['sent', __('Emailed'), $counts['sent'], null],
                ['failed', __('Email failed'), $counts['failed'], $counts['failed'] ? 'text-red-400' : null],
            ] as [$key, $label, $value, $color])
                <button type="button" wire:click="showStatus('{{ $key }}')" @class(['rounded-xl border p-3 text-left lg:p-4', 'border-zinc-200 bg-white dark:border-white/8 dark:bg-zinc-900/70', 'ring-2 ring-accent' => $show === $key])>
                    <div @class(['font-display text-2xl font-semibold lg:text-3xl', $color ?? 'text-zinc-900 dark:text-white'])>{{ $value }}</div>
                    <div class="mt-1 text-xs font-semibold text-zinc-500 dark:text-zinc-400">{{ $label }}</div>
                </button>
            @endforeach
        </div>
        <flux:text class="-mt-3 text-xs">
            {{ __(':released on dashboards · :downloaded downloaded · :tidied names tidied automatically', ['released' => $counts['released'], 'downloaded' => $counts['downloaded'], 'tidied' => $counts['tidied']]) }}
        </flux:text>

        <div class="flex flex-wrap items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Name, email, phone, committee…')" class="flex-1" style="min-width: 15rem" />
            <flux:select wire:model.live="show" class="max-w-52">
                <flux:select.option value="">{{ __('Everyone') }}</flux:select.option>
                <flux:select.option value="check">{{ __('Needs checking') }}</flux:select.option>
                <flux:select.option value="tidied">{{ __('Name tidied') }}</flux:select.option>
                <flux:select.option value="unsent">{{ __('Not emailed yet') }}</flux:select.option>
                <flux:select.option value="sent">{{ __('Emailed') }}</flux:select.option>
                <flux:select.option value="failed">{{ __('Email failed') }}</flux:select.option>
            </flux:select>
            <flux:button wire:click="addRecipients" icon="user-plus">{{ __('Add everyone') }}</flux:button>
            <flux:modal.trigger name="release-ready">
                <flux:button icon="eye">{{ __('Release to dashboards') }}</flux:button>
            </flux:modal.trigger>
        </div>

        @if ($counts['all'] === 0)
            <flux:callout icon="user-plus" :heading="__('Nobody added yet')"
                :text="__('“Add everyone” gives a certificate to all :audience, with names tidied for printing. Running it again later only adds people who are missing.', ['audience' => Str::lower($template->audienceLabel())])" />
        @else
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Name on certificate') }}</flux:table.column>
                    <flux:table.column>{{ __('Contact') }}</flux:table.column>
                    <flux:table.column>{{ __('Check') }}</flux:table.column>
                    <flux:table.column>{{ __('Sent') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @forelse ($this->visibleRows as $row)
                        @php($certificate = $row['certificate'])
                        @php($problems = collect($row['problems']))
                        <flux:table.row :key="$certificate->id">
                            <flux:table.cell class="max-w-72">
                                <div class="font-medium whitespace-normal text-zinc-800 dark:text-white">{{ $certificate->name }}</div>
                                @if ($certificate->wasTidied())
                                    <div class="text-xs whitespace-normal text-zinc-400">{{ __('Typed as “:name”', ['name' => $certificate->original_name]) }}</div>
                                @endif
                                @if ($context = $certificate->context())
                                    <div class="text-xs whitespace-normal">{{ $context }}</div>
                                @endif
                                @foreach ($problems->where('field', 'name') as $problem)
                                    <div @class(['text-xs', 'text-amber-500' => ! $certificate->checked_at, 'text-zinc-400 line-through' => $certificate->checked_at])>{{ $problem['text'] }}</div>
                                @endforeach
                            </flux:table.cell>
                            <flux:table.cell class="max-w-72">
                                <div class="truncate">{{ $certificate->email }}</div>
                                @foreach ($problems->where('field', 'email') as $problem)
                                    <div @class(['text-xs whitespace-normal', 'text-red-400' => ! $certificate->checked_at, 'text-zinc-400 line-through' => $certificate->checked_at])>{{ $problem['text'] }}</div>
                                @endforeach
                                <div class="text-xs">{{ $certificate->phone ?: '—' }}</div>
                                @foreach ($problems->whereIn('field', ['phone', 'record']) as $problem)
                                    <div @class(['text-xs whitespace-normal', 'text-amber-500' => ! $certificate->checked_at, 'text-zinc-400 line-through' => $certificate->checked_at])>{{ $problem['text'] }}</div>
                                @endforeach
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($certificate->checked_at)
                                    <flux:badge size="sm" color="green" inset="top bottom" icon="check">{{ __('Checked') }}</flux:badge>
                                    <div class="mt-1 text-xs">{{ $certificate->checker?->name }}</div>
                                @elseif ($problems->isNotEmpty())
                                    <flux:badge size="sm" color="amber" inset="top bottom">{{ trans_choice(':count issue|:count issues', $problems->count()) }}</flux:badge>
                                @else
                                    <flux:badge size="sm" color="zinc" inset="top bottom">{{ __('Looks fine') }}</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="whitespace-nowrap">
                                @if ($certificate->last_emailed_at)
                                    @php($mail = $row['mail'])
                                    @if ($mail && $mail->created_at >= $certificate->last_emailed_at->copy()->subSeconds(5))
                                        <flux:badge size="sm" :color="$mail->failed() ? 'red' : 'green'" inset="top bottom">{{ $mail->failed() ? __('Failed') : __('Delivered to server') }}</flux:badge>
                                    @else
                                        <flux:badge size="sm" color="blue" inset="top bottom">{{ __('Sending…') }}</flux:badge>
                                    @endif
                                    <div class="mt-1 text-xs">{{ $certificate->last_emailed_at->timezone('Asia/Karachi')->format('j M, g:i a') }}@if ($certificate->email_count > 1) · {{ __(':count times', ['count' => $certificate->email_count]) }}@endif</div>
                                    <div class="text-xs">{{ $certificate->emailer?->name }}</div>
                                @else
                                    <span class="text-xs text-zinc-400">{{ __('Not yet') }}</span>
                                @endif
                                <div class="text-xs">
                                    @if ($certificate->downloaded_at)
                                        {{ __('Downloaded') }}
                                    @elseif ($certificate->released_at)
                                        {{ __('On dashboard') }}
                                    @endif
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="flex items-center justify-end gap-1">
                                    <flux:button size="sm" variant="ghost" icon="eye" :href="route('certificates.download', $certificate)" target="_blank" :tooltip="__('Preview')" />
                                    <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $certificate->id }})" :tooltip="__('Fix name, email or phone')" />
                                    <flux:button size="sm" :variant="$certificate->last_emailed_at ? 'ghost' : 'primary'" icon="paper-airplane"
                                        wire:click="email({{ $certificate->id }})" wire:loading.attr="disabled" wire:target="email({{ $certificate->id }})"
                                        wire:confirm="{{ $certificate->last_emailed_at ? __('Email it again to :email?', ['email' => $certificate->email]) : __('Email the certificate to :email?', ['email' => $certificate->email]) }}">
                                        {{ $certificate->last_emailed_at ? __('Resend') : __('Email') }}
                                    </flux:button>
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button size="sm" variant="ghost" icon="ellipsis-vertical" />
                                        <flux:menu>
                                            <flux:menu.item icon="check" wire:click="toggleChecked({{ $certificate->id }})">{{ $certificate->checked_at ? __('Undo “Checked”') : __('Mark as checked') }}</flux:menu.item>
                                            <flux:menu.item icon="eye" wire:click="toggleReleased({{ $certificate->id }})">{{ $certificate->released_at ? __('Hide from their dashboard') : __('Show on their dashboard') }}</flux:menu.item>
                                        </flux:menu>
                                    </flux:dropdown>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5" class="py-10 text-center">{{ __('Nobody matches.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        @endif
    @endif

    <flux:modal name="new-template" class="w-full max-w-md">
        <form wire:submit="createTemplate" class="flex flex-col gap-4">
            <flux:heading size="lg">{{ __('New certificate type') }}</flux:heading>
            <flux:input wire:model="newTitle" :label="__('Name')" :placeholder="__('e.g. Certificate of participation')" />
            <flux:radio.group wire:model="newAudience" :label="__('Who gets it')">
                <flux:radio :value="\App\Models\CertificateTemplate::DELEGATES" :label="__('Every verified delegate')" />
                <flux:radio :value="\App\Models\CertificateTemplate::AMBASSADORS" :label="__('Every campus ambassador')" />
            </flux:radio.group>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Add') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="edit-certificate" class="w-full max-w-md">
        <form wire:submit="saveEdit" class="flex flex-col gap-4">
            <div>
                <flux:heading size="lg">{{ __('Fix details') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Changes here are only for the certificate and its email. The registration stays as it is.') }}</flux:text>
            </div>
            <div>
                <flux:input wire:model="editName" :label="__('Name on certificate')" />
                @if ($editingId && ($editing = \App\Models\Certificate::find($editingId)) && $editing->original_name !== $editName)
                    <flux:text class="mt-1 text-xs">{{ __('Typed as “:name”.', ['name' => $editing->original_name]) }}
                        <flux:link as="button" type="button" wire:click="useOriginalName" class="text-xs">{{ __('Use that') }}</flux:link>
                    </flux:text>
                @endif
            </div>
            <flux:input wire:model="editEmail" type="email" :label="__('Email')" />
            <flux:input wire:model="editPhone" :label="__('Phone')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="release-ready" class="w-full max-w-md">
        <div class="flex flex-col gap-4">
            <flux:heading size="lg">{{ __('Release to dashboards?') }}</flux:heading>
            <flux:text>{{ __('Everyone with nothing left to check will see a “Download certificate” button on their dashboard. No emails are sent. People still flagged stay hidden until they’re fixed or marked as checked.') }}</flux:text>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button wire:click="releaseReady" variant="primary">{{ __('Release') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
