import { useCallback, useEffect, type ReactNode } from 'react';
import { useNavigate } from 'react-router';
import { Unauthorized, errorMessage } from './api';

export function Layout({ title, children }: { title: string; children: ReactNode }) {
  useEffect(() => {
    document.title = title;
  }, [title]);

  return (
    <>
      <header>
        <h1>{title}</h1>
      </header>
      <main>{children}</main>
    </>
  );
}

/** Turns an API failure into a message, sending the browser to the login page when the session ended. */
export function useApiError(): (error: unknown) => string {
  const navigate = useNavigate();

  return useCallback(
    (error: unknown) => {
      if (error instanceof Unauthorized) {
        navigate('/login', { replace: true });
        return '';
      }
      return errorMessage(error);
    },
    [navigate],
  );
}
