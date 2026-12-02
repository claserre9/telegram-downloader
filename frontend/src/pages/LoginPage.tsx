import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { useNavigate } from 'react-router';
import { api, errorMessage, type LoginState } from '../api';
import { Layout } from '../Layout';

/** How often the page asks whether the QR code was scanned, or retries a restored session. */
const POLL_MS = 5000;

export function LoginPage() {
  const navigate = useNavigate();
  const [state, setState] = useState<LoginState | null>(null);
  const [requestError, setRequestError] = useState('');
  const [password, setPassword] = useState('');
  const [submitting, setSubmitting] = useState(false);

  const load = useCallback(async () => {
    try {
      setState(await api.loginState());
      setRequestError('');
    } catch (error) {
      setRequestError(errorMessage(error));
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    if (state?.status === 'logged_in') {
      navigate('/', { replace: true });
    }
  }, [state, navigate]);

  // Keep polling while waiting for a scan or a reconnection, and after a failed request.
  // Never while the password form is shown: the user is typing.
  const waiting = requestError !== '' || state?.status === 'qr' || state?.status === 'reconnecting';
  useEffect(() => {
    if (!waiting) {
      return undefined;
    }
    const timer = window.setTimeout(() => void load(), POLL_MS);
    return () => window.clearTimeout(timer);
  }, [waiting, state, requestError, load]);

  const submitPassword = async (event: FormEvent) => {
    event.preventDefault();
    setSubmitting(true);
    try {
      setState(await api.submitPassword(password));
      setRequestError('');
    } catch (error) {
      setRequestError(errorMessage(error));
    } finally {
      setSubmitting(false);
    }
  };

  const startOver = async () => {
    try {
      await api.logout();
    } catch {
      // Nothing more to clean up: the login state below starts a new QR code either way.
    }
    setPassword('');
    setState(null);
    await load();
  };

  const error = requestError || (state !== null && 'error' in state ? state.error ?? '' : '');

  return (
    <Layout title="Login to Telegram">
      <section className="card">
        {error && (
          <p className="error" role="alert">
            {error}
          </p>
        )}

        {state?.status === 'password' ? (
          <>
            <p className="muted">
              Telegram accepted the QR code. Enter your two-step verification password to finish signing in.
            </p>
            <form className="stacked-form" onSubmit={submitPassword}>
              <label>
                Two-step verification password
                <input
                  type="password"
                  name="password"
                  required
                  autoComplete="current-password"
                  value={password}
                  onChange={(event) => setPassword(event.target.value)}
                />
              </label>
              <button type="submit" disabled={submitting}>
                {submitting ? 'Verifying…' : 'Verify password'}
              </button>
            </form>
            <p className="muted">
              <button type="button" className="link-button" onClick={() => void startOver()}>
                Cancel and start over
              </button>
            </p>
          </>
        ) : state?.status === 'reconnecting' ? (
          <>
            <p role="status">Reconnecting to your Telegram session… this page retries automatically.</p>
            <p className="muted">
              If it keeps failing,{' '}
              <button type="button" className="link-button" onClick={() => void startOver()}>
                log out and sign in with a new QR code
              </button>
              .
            </p>
          </>
        ) : state?.status === 'qr' && state.qrImage ? (
          <>
            <p>
              Open Telegram on your phone, go to <strong>Settings → Devices → Link Desktop Device</strong>, then scan
              this code.
            </p>
            <img className="qr-code" src={state.qrImage} width={320} height={320} alt="Telegram login QR code" />
            <p className="muted" role="status">
              This page updates automatically. The code renews in {state.expiresIn} seconds.
            </p>
          </>
        ) : (
          <p className="muted" role="status">
            Waiting for Telegram… this page updates automatically.
          </p>
        )}
      </section>
    </Layout>
  );
}
