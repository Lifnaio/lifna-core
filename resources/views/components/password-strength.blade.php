@props([
    'for' => 'password',
])

<div data-password-strength data-password-strength-for="{{ $for }}" class="mt-2 space-y-2 text-xs">
    <div class="flex items-center gap-2">
        <div class="flex flex-1 gap-1" aria-hidden="true">
            @for ($i = 0; $i < 4; $i++)
                <span data-password-strength-bar class="h-1.5 flex-1 rounded-full bg-subtle-active transition-colors"></span>
            @endfor
        </div>
        <span data-password-strength-label class="min-w-16 text-right font-semibold text-fg-muted">Required</span>
    </div>

    <ul class="grid grid-cols-2 gap-x-3 gap-y-1 text-fg-muted">
        <li data-password-strength-rule="length" class="flex items-center gap-1.5">
            <iconify-icon icon="lucide:circle" class="text-[10px]"></iconify-icon>
            <span>12 or more characters</span>
        </li>
        <li data-password-strength-rule="case" class="flex items-center gap-1.5">
            <iconify-icon icon="lucide:circle" class="text-[10px]"></iconify-icon>
            <span>Upper and lower case</span>
        </li>
        <li data-password-strength-rule="number" class="flex items-center gap-1.5">
            <iconify-icon icon="lucide:circle" class="text-[10px]"></iconify-icon>
            <span>A number</span>
        </li>
        <li data-password-strength-rule="symbol" class="flex items-center gap-1.5">
            <iconify-icon icon="lucide:circle" class="text-[10px]"></iconify-icon>
            <span>A symbol</span>
        </li>
    </ul>
</div>

@once
    <script>
        (() => {
            const rules = {
                length: value => value.length >= 12,
                case: value => /[a-z]/.test(value) && /[A-Z]/.test(value),
                number: value => /\d/.test(value),
                symbol: value => /[^A-Za-z0-9]/.test(value),
            };

            const states = [{
                    label: 'Required',
                    text: 'text-fg-muted',
                    bar: 'bg-subtle-active'
                },
                {
                    label: 'Weak',
                    text: 'text-danger-fg',
                    bar: 'bg-danger-solid'
                },
                {
                    label: 'Fair',
                    text: 'text-warning-fg',
                    bar: 'bg-warning-solid'
                },
                {
                    label: 'Good',
                    text: 'text-info-fg',
                    bar: 'bg-info-solid'
                },
                {
                    label: 'Strong',
                    text: 'text-success-fg',
                    bar: 'bg-success-solid'
                },
            ];

            const setClasses = (element, add, remove) => {
                element.classList.remove(...remove);
                element.classList.add(...add);
            };

            const initPasswordStrength = () => {
                document.querySelectorAll('[data-password-strength]:not([data-password-strength-ready])').forEach(meter => {
                    const input = document.getElementById(meter.dataset.passwordStrengthFor);
                    if (!input) return;

                    meter.dataset.passwordStrengthReady = 'true';

                    const bars = [...meter.querySelectorAll('[data-password-strength-bar]')];
                    const label = meter.querySelector('[data-password-strength-label]');
                    const ruleItems = Object.fromEntries(
                        [...meter.querySelectorAll('[data-password-strength-rule]')].map(item => [item.dataset.passwordStrengthRule, item])
                    );

                    const update = () => {
                        const value = input.value;
                        const passed = Object.entries(rules).filter(([key, test]) => {
                            const isPassing = test(value);
                            const item = ruleItems[key];
                            const icon = item?.querySelector('iconify-icon');

                            if (item && icon) {
                                item.classList.toggle('text-success-fg', isPassing);
                                item.classList.toggle('text-fg-muted', !isPassing);
                                icon.setAttribute('icon', isPassing ? 'lucide:check-circle' : 'lucide:circle');
                            }

                            return isPassing;
                        }).length;

                        const state = states[value.length === 0 ? 0 : Math.max(1, passed)];
                        setClasses(label, [state.text], states.map(item => item.text));
                        label.textContent = state.label;

                        bars.forEach((bar, index) => {
                            setClasses(bar, [index < passed ? state.bar : 'bg-subtle-active'], states.map(item => item.bar));
                        });
                    };

                    input.addEventListener('input', update);
                    update();
                });
            };

            document.addEventListener('DOMContentLoaded', initPasswordStrength);
            initPasswordStrength();
        })
        ();
    </script>
@endonce
