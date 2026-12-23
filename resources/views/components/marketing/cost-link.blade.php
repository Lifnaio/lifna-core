@props(['provider' => null])
{{-- Points to the calculator once prices are published, and to the plans until then. --}}
@php($published = app(\App\Services\Billing\PlanCatalogue::class)->pricesConfirmed())
<p class="mt-6 text-[15px]"><a href="{{ route('pricing', $published && $provider ? ['provider' => $provider] : []) }}#{{ $published ? 'calculator' : 'plans' }}"
        class="text-fg underline decoration-line-strong underline-offset-4 hover:decoration-fg">{{ $published ? 'Work out what your sites would cost' : 'How the plans work' }}</a>
</p>
