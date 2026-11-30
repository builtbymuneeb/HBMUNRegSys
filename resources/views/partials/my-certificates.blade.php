{{-- The certificates staff have released to this person, as a delegate or a campus ambassador. --}}
@php($myCertificates = \App\Models\Certificate::ownedBy($user)->released()->with('template')->orderBy('id')->get())

@if ($myCertificates->isNotEmpty())
    <section id="certificates" class="flex scroll-mt-20 flex-col gap-2" data-test="my-certificates">
        <h2 class="px-1 text-[15px] font-semibold text-zinc-900 dark:text-white">{{ trans_choice('Your certificate|Your certificates', $myCertificates->count()) }}</h2>
        <div class="hb-list">
            @foreach ($myCertificates as $certificate)
                <a href="{{ route('certificates.download', $certificate) }}" class="hb-row hover:bg-zinc-50 dark:hover:bg-white/4" download>
                    <span class="hb-icon-tile"><flux:icon.academic-cap class="size-5" /></span>
                    <div class="min-w-0 flex-1">
                        <div class="truncate font-semibold text-zinc-900 dark:text-white">{{ $certificate->template->title }}</div>
                        <div class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $certificate->name }} · PDF</div>
                    </div>
                    <span class="text-sm font-semibold text-accent">{{ __('Download') }}</span>
                    <flux:icon.arrow-down-tray variant="micro" class="text-zinc-400" />
                </a>
            @endforeach
        </div>
    </section>
@endif
