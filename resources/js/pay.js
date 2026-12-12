/*
 * The card form on the pay pages (§8).
 *
 * Stripe's Payment Element: the card is typed into an iframe Stripe
 * serves, so no card data ever reaches this server (SAQ-A). The page
 * carried the mount point and its data attributes for a long time and no
 * script ever mounted anything in it — a guest sent here to pay found an
 * empty box, and the booking expired.
 *
 * Stripe.js must be loaded from Stripe (their terms, and their PCI
 * scope), so it is fetched on this page only, and only when there is a
 * payment to make. The content security policy admits it only where
 * Stripe is the configured gateway.
 */
const STRIPE_JS = 'https://js.stripe.com/v3/';

const loadStripe = () =>
    new Promise((resolve, reject) => {
        if (window.Stripe) {
            resolve(window.Stripe);

            return;
        }

        const script = document.createElement('script');

        script.src = STRIPE_JS;
        script.async = true;
        script.onload = () => (window.Stripe ? resolve(window.Stripe) : reject(new Error('Stripe.js did not initialise')));
        script.onerror = () => reject(new Error('Stripe.js could not be loaded'));
        document.head.appendChild(script);
    });

export default function initPay() {
    const mount = document.getElementById('payment-element');
    const form = document.querySelector('[data-stripe-form]');

    if (!mount || !form) {
        return;
    }

    const { clientSecret, publishableKey, returnUrl } = mount.dataset;
    const button = form.querySelector('button[type="submit"]');
    const errorBox = form.querySelector('[data-stripe-error]');

    const fail = (message) => {
        if (errorBox) {
            errorBox.textContent = message;
            errorBox.hidden = false;
        }

        if (button) {
            button.disabled = false;
        }
    };

    if (!clientSecret || !publishableKey) {
        // Nothing to pay with: say so rather than show an empty box.
        fail(form.dataset.unavailable || 'Online payment is not available right now. Please contact the hotel.');

        if (button) {
            button.disabled = true;
        }

        return;
    }

    loadStripe()
        .then((Stripe) => {
            const stripe = Stripe(publishableKey);
            const elements = stripe.elements({ clientSecret });
            const element = elements.create('payment');

            element.mount(mount);
            element.on('ready', () => {
                if (button) {
                    button.disabled = false;
                }
            });

            form.addEventListener('submit', async (event) => {
                event.preventDefault();

                if (button) {
                    button.disabled = true;
                }

                if (errorBox) {
                    errorBox.hidden = true;
                }

                // On success Stripe sends the browser to return_url itself.
                // The booking is confirmed by Stripe's webhook, never by
                // arriving there.
                const { error } = await stripe.confirmPayment({
                    elements,
                    confirmParams: { return_url: returnUrl },
                });

                if (error) {
                    fail(error.message || 'The payment could not be completed.');
                }
            });
        })
        .catch((error) => fail(error.message));
}
