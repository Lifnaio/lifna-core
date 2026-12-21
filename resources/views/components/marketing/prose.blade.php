@props(['paragraphs', 'link' => null])
<div {{ $attributes->class(['mt-4 max-w-2xl space-y-4 text-[15px] leading-relaxed text-fg-muted']) }}>
    @foreach ($paragraphs as $paragraph)
        <p>{{ $paragraph }}</p>
    @endforeach
    @if ($link)
        <p><a href="{{ $link[1] }}" class="text-fg underline decoration-line-strong underline-offset-4 hover:decoration-fg">{{ $link[0] }}</a></p>
    @endif
</div>
