(() => {
    const neutral = ['border-slate-300', 'bg-white', 'focus:border-purple-700'];
    const complete = ['border-emerald-500', 'bg-emerald-50', 'text-emerald-900', 'focus:border-emerald-600'];
    const invalid = ['border-red-400', 'bg-red-50'];

    const initCodeInputs = () => {
        document.querySelectorAll('[data-code-input]:not([data-code-ready])').forEach(wrapper => {
            wrapper.dataset.codeReady = 'true';

            const field = wrapper.querySelector('[data-code-value]');
            const group = wrapper.querySelector('[data-code-boxes]');
            const boxes = [...wrapper.querySelectorAll('[data-code-box]')];
            const length = boxes.length;

            const wasAutofocused = document.activeElement === field || field.autofocus;
            field.type = 'hidden';
            field.removeAttribute('required');
            group.classList.remove('hidden');
            group.classList.add('flex');

            const sync = () => {
                const value = boxes.map(box => box.value).join('');
                field.value = value;
                const isComplete = value.length === length;

                boxes.forEach(box => {
                    box.classList.remove(...neutral, ...complete, ...invalid);
                    box.classList.add(...(isComplete ? complete : neutral));
                });
            };

            const fill = (start, digits) => {
                digits.split('').slice(0, length - start).forEach((digit, offset) => {
                    boxes[start + offset].value = digit;
                });
                sync();
                boxes[Math.min(start + digits.length, length - 1)].focus();
            };

            boxes.forEach((box, index) => {
                box.addEventListener('input', () => {
                    const digits = box.value.replace(/\D/g, '');
                    box.value = '';
                    if (digits) {
                        fill(index, digits);
                    } else {
                        sync();
                    }
                });

                box.addEventListener('keydown', event => {
                    if (event.key === 'Backspace' && !box.value && index > 0) {
                        boxes[index - 1].value = '';
                        boxes[index - 1].focus();
                        sync();
                        event.preventDefault();
                    } else if (event.key === 'ArrowLeft' && index > 0) {
                        boxes[index - 1].focus();
                        event.preventDefault();
                    } else if (event.key === 'ArrowRight' && index < length - 1) {
                        boxes[index + 1].focus();
                        event.preventDefault();
                    }
                });

                box.addEventListener('paste', event => {
                    const digits = (event.clipboardData?.getData('text') || '').replace(/\D/g, '');
                    if (!digits) return;
                    event.preventDefault();
                    fill(index, digits);
                });

                box.addEventListener('focus', () => box.select());
            });

            field.closest('form')?.addEventListener('submit', event => {
                if (field.value.length !== length) {
                    event.preventDefault();
                    boxes.find(box => !box.value)?.focus();
                }
            });

            if (wasAutofocused) boxes[0].focus();
        });
    };

    document.addEventListener('DOMContentLoaded', initCodeInputs);
    initCodeInputs();
})();
