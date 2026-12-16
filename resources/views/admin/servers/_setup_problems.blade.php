@if ($setupProblems !== [])
    <x-alert tone="warning" title="Fix these settings before adding a Pod or approving an order" class="mb-4" data-setup-problems>
        <ul class="mt-1 list-disc space-y-1 pl-5">
            @foreach ($setupProblems as $problem)
                <li>{{ $problem }}</li>
            @endforeach
        </ul>
    </x-alert>
@endif
