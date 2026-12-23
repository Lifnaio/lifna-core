import './bootstrap';

// Simple Alpine.js-like interactions without a framework dependency
document.addEventListener('DOMContentLoaded', () => {
    // Mobile menu toggle
    const menuToggle = document.getElementById('mobile-menu-toggle');
    const mobileMenu = document.getElementById('mobile-menu');
    if (menuToggle && mobileMenu) {
        menuToggle.addEventListener('click', () => {
            mobileMenu.classList.toggle('hidden');
        });
    }

    // Dismissible alerts
    document.querySelectorAll('[data-dismiss="alert"]').forEach(btn => {
        btn.addEventListener('click', () => {
            btn.closest('[role="alert"]')?.remove();
        });
    });

    // Confirm dialogs
    document.querySelectorAll('[data-confirm]').forEach(el => {
        el.addEventListener('click', (e) => {
            const msg = el.dataset.confirm || 'Are you sure?';
            if (!confirm(msg)) {
                e.preventDefault();
                e.stopPropagation();
            }
        });
    });

    // Slug generation
    const nameInputs = document.querySelectorAll('[data-slug-source]');
    nameInputs.forEach(input => {
        const target = document.querySelector('[data-slug-target]');
        if (target) {
            input.addEventListener('input', () => {
                target.value = input.value
                    .toLowerCase()
                    .replace(/[^a-z0-9\s-]/g, '')
                    .replace(/\s+/g, '-')
                    .replace(/-+/g, '-')
                    .replace(/^-|-$/g, '')
                    .substring(0, 63);
            });
        }
    });

    // Copy to clipboard
    document.querySelectorAll('[data-clipboard]').forEach(btn => {
        btn.addEventListener('click', () => {
            const text = btn.dataset.clipboard;
            navigator.clipboard.writeText(text).then(() => {
                const original = btn.textContent;
                btn.textContent = 'Copied!';
                setTimeout(() => btn.textContent = original, 2000);
            });
        });
    });

    // Usage progress bars
    document.querySelectorAll('[data-usage-bar]').forEach(bar => {
        const pct = parseFloat(bar.dataset.usageBar) || 0;
        if (pct >= 100) bar.classList.add('bg-danger-solid');
        else if (pct >= 80) bar.classList.add('bg-warning-solid');
        else bar.classList.add('bg-accent-solid');
    });
});
