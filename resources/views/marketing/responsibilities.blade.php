@php
    $commitments = app(\App\Services\Legal\ServiceCommitments::class);
    $rows = $commitments->responsibilities();
    $description =
        'What Lifna is responsible for, what you are responsible for, and the service levels we work to: support hours, reply times, backups and maintenance.';
@endphp
<x-marketing.page current="marketing.responsibilities" crumb="What we do, what you do" title="What Lifna Does and What You Do | Lifna Cloud" :description="$description">
    <x-marketing.hero eyebrow="Responsibilities and service levels" title="What we do. What you do."
        lead="Lifna sets up your server and does the hosting work around your Drupal sites. The sites themselves are yours. This page is part of the terms you agree to.">
        <x-slot:actions>
            <x-lifna::button size="lg" href="#service-levels">See the service levels</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('terms')">Read the terms</x-lifna::button>
        </x-slot:actions>
    </x-marketing.hero>

    <x-marketing.section :n="1" id="who-does-what" title="Who does what">
        <x-marketing.compare-table :cols="['', 'Lifna', 'You']" :rows="array_map(fn(array $row): array => [$row['area'], $row['lifna'], $row['you']], $rows)" />
        <p class="mt-6 max-w-2xl text-sm leading-relaxed text-fg-muted">Hetzner runs the hardware, network and data centre your server is in.
            <x-lifna::link :href="route('marketing.how-it-works') . '#responsibilities'">See all three side by side</x-lifna::link>
        </p>
    </x-marketing.section>

    <x-marketing.section :n="2" id="service-levels" title="Service levels (SLA)" alt
        intro="Reply times are targets that we work to. We don’t pay credits if we miss one.">
        <dl class="mt-8 border-b border-line">
            @foreach ($commitments->serviceLevels() as $level)
                <div class="grid gap-x-8 gap-y-1 border-t border-line py-5 md:grid-cols-[14rem_1fr]">
                    <dt class="text-[15px] font-semibold">{{ $level['title'] }}</dt>
                    <dd class="max-w-2xl">
                        <p class="text-[15px]">{{ $level['promise'] }}</p>
                        <p class="mt-1 text-sm leading-relaxed text-fg-muted">{{ $level['detail'] }}</p>
                    </dd>
                </div>
            @endforeach
        </dl>
    </x-marketing.section>

    <x-marketing.section :n="3" id="not-included" title="What Lifna doesn’t do">
        <x-marketing.features :items="[
            [
                'title' => 'Write or fix your code',
                'text' => 'We help with Lifna itself. Building features and fixing bugs in your site is for you or your developer.',
            ],
            ['title' => 'Plan major Drupal upgrades', 'text' => 'Lifna prepares security updates. Moving to a new major version of Drupal is your project.'],
            ['title' => 'Back up everything', 'text' => 'Backups hold the database and public files. Keep your own copy of private files.'],
            ['title' => 'Answer at night', 'text' => 'Support is in working hours. If a site fails at 3 am, we see your message the next working morning.'],
        ]" />
    </x-marketing.section>
</x-marketing.page>
