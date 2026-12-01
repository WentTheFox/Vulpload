import '../sass/app.scss';
import { Passkeys, UserCancelledError } from '@laravel/passkeys';
import { initTheme } from './lib/theme';

initTheme();

// "Sign in with a passkey" on the login page: shown only where the browser supports it
const box = document.getElementById('passkey-login');
const button = document.getElementById('passkey-login-button');
if (box && button && Passkeys.isSupported()) {
  const error = document.getElementById('passkey-login-error');
  box.classList.remove('d-none');

  const signIn = async (run: () => Promise<{ redirect?: string } | undefined>) => {
    if (error) error.textContent = '';
    try {
      const response = await run();
      if (response) window.location.href = response.redirect || box.dataset.redirect || '/';
    } catch (e) {
      if (error && !(e instanceof UserCancelledError)) error.textContent = box.dataset.labelFailed ?? '';
    }
  };

  button.addEventListener('click', () => signIn(() => Passkeys.verify({ remember: true })));

  // Offers the saved passkeys in the email field's autofill, too
  Passkeys.isAutofillSupported().then((supported) => {
    if (supported) signIn(() => Passkeys.autofill({ remember: true }));
  });
}
