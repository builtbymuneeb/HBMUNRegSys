{{-- The certificates staff have released to this person, as a delegate or a campus ambassador. --}}
@php($myCertificates = \App\Models\Certificate::ownedBy($user)->released()->with('template')->orderBy('id')->get())

@if ($myCertificates->isNotEmpty())
    <section id="certificates" class="flex scroll-mt-20 flex-col gap-2" data-test="my-certificates">
        <h2 class="px-1 text-[15px] font-semibold text-zinc-900 dark:text-white">{{ trans_choice('Your certificate|Your certificates', $myCertificates->count()) }}</h2>
        @foreach ($myCertificates as $certificate)
            <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white dark:border-white/8 dark:bg-zinc-900/70">
                <a href="{{ route('certificates.download', [$certificate, 'png']) }}" download class="block bg-zinc-100 dark:bg-zinc-950">
                    <img src="{{ route('certificates.download', [$certificate, 'preview']) }}" alt="{{ $certificate->template->title }} · {{ $certificate->name }}"
                        class="block w-full" style="aspect-ratio: 2000 / 1414; object-fit: cover" loading="lazy" decoding="async" />
                </a>
                <div class="flex flex-wrap items-center gap-2 p-3">
                    <div class="min-w-0 flex-1">
                        <div class="truncate text-sm font-semibold text-zinc-900 dark:text-white">{{ $certificate->template->title }}</div>
                        <div class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ __('Image for stories, PDF for printing') }}</div>
                    </div>
                    <flux:button size="sm" variant="primary" icon="photo" :href="route('certificates.download', [$certificate, 'png'])" download data-test="certificate-png">{{ __('Image (PNG)') }}</flux:button>
                    <flux:button size="sm" icon="document-arrow-down" :href="route('certificates.download', [$certificate, 'pdf'])" download data-test="certificate-pdf">{{ __('PDF') }}</flux:button>
                </div>
            </div>
        @endforeach
    </section>
@endif
