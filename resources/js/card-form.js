// Stripe only allows its script to be loaded from its own address, never bundled.
const STRIPE_JS = 'https://js.stripe.com/v3/';
const UNREACHABLE = 'We could not open the card form. Check your connection, turn off any ad blocker for this page, and try again.';

let loading;
function loadStripe(key) {
    loading ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = STRIPE_JS;
        script.onload = () => resolve(window.Stripe(key));
        script.onerror = () => {
            script.remove();
            loading = undefined;
            reject(new Error(UNREACHABLE));
        };
        document.head.append(script);
    });

    return loading;
}

async function startSetup(url) {
    const response = await fetch(url, {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
    }).catch(() => { throw new Error(UNREACHABLE); });
    const body = await response.json().catch(() => ({}));
    if (!response.ok || !body.secret) {
        throw new Error(body.message || UNREACHABLE);
    }

    return body.secret;
}

function appearance(section) {
    const styles = getComputedStyle(section);

    return {
        variables: {
            colorBackground: styles.backgroundColor,
            colorText: getComputedStyle(section.querySelector('h2')).color,
            fontFamily: styles.fontFamily,
            fontSizeBase: '14px',
            borderRadius: '6px',
        },
    };
}

function setUpCardForm(section) {
    const form = section.querySelector('form#card-form');
    const open = section.querySelector('[data-card-open]');
    const fields = section.querySelector('[data-card-fields]');
    const save = section.querySelector('[data-card-save]');
    const error = section.querySelector('[data-card-error]');
    let stripe;
    let elements;
    let opening = false;

    const showError = message => {
        error.textContent = message || '';
        error.classList.toggle('hidden', !message);
    };
    const toggle = shown => {
        form.classList.toggle('hidden', !shown);
        open.setAttribute('aria-expanded', String(shown));
    };

    open.addEventListener('click', async () => {
        toggle(form.classList.contains('hidden'));
        if (elements || opening || form.classList.contains('hidden')) {
            return;
        }
        opening = true;
        showError('');
        try {
            const [loaded, clientSecret] = await Promise.all([loadStripe(section.dataset.key), startSetup(section.dataset.start)]);
            stripe = loaded;
            elements = stripe.elements({ clientSecret, appearance: appearance(section) });
            const payment = elements.create('payment', { wallets: { applePay: 'never', googlePay: 'never', link: 'never' }, terms: { card: 'never' } });
            payment.on('ready', () => {
                fields.removeAttribute('aria-busy');
                save.disabled = false;
                payment.focus();
            });
            payment.on('loaderror', () => {
                elements = undefined;
                showError(UNREACHABLE);
            });
            payment.mount(fields);
        } catch (problem) {
            showError(problem.message);
        } finally {
            opening = false;
        }
    });

    section.querySelector('[data-card-cancel]').addEventListener('click', () => {
        toggle(false);
        open.focus();
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!elements || save.disabled) {
            return;
        }
        save.disabled = true;
        save.textContent = 'Saving…';
        showError('');
        const result = await stripe.confirmSetup({ elements, confirmParams: { return_url: section.dataset.saved }, redirect: 'if_required' })
            .catch(() => ({ error: { message: UNREACHABLE } }));
        if (result.error) {
            showError(result.error.message || 'Your card was not saved. Check the details and try again.');
            save.disabled = false;
            save.textContent = 'Save card';

            return;
        }
        window.location.assign(`${section.dataset.saved}?setup_intent=${encodeURIComponent(result.setupIntent.id)}`);
    });
}

document.querySelectorAll('[data-card-form]').forEach(setUpCardForm);
