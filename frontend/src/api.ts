/** Client of the PHP JSON API (src/WebController.php). */

export class Unauthorized extends Error {
  constructor() {
    super('Not logged in.');
  }
}

export type LoginState =
  | { status: 'logged_in' }
  | { status: 'qr'; qrImage?: string; expiresIn?: number; error?: string }
  | { status: 'password'; error?: string }
  | { status: 'reconnecting' };

export interface Dialog {
  id: string;
  name: string;
  type: string;
  username: string;
}

export interface DialogDirectory {
  query: string;
  error: string;
  items: Dialog[];
  total: number;
  page: number;
  pages: number;
}

export type MediaType = '' | 'photo' | 'video' | 'document' | 'audio';

export interface MediaItem {
  id: number;
  thumbnailUrl: string | null;
  placeholder: string | null;
  date: string;
  type: string;
  name: string;
  size: string;
  downloadUrl: string;
  /** Photos, videos and audio the browser can show or play before they are downloaded. */
  preview: 'image' | 'video' | 'audio' | null;
  previewUrl: string | null;
}

const PREVIEW_VERBS = { image: 'View', video: 'Watch', audio: 'Listen' } as const;

/** The action of the preview: View a photo, Watch a video, Listen to audio. */
export const previewVerb = (item: MediaItem): string => (item.preview === null ? 'Download' : PREVIEW_VERBS[item.preview]);

export interface MediaPage {
  chat: string;
  type: MediaType;
  error: string;
  items: MediaItem[];
  nextOffset: number | null;
}

export interface ZipProgress {
  status: 'running' | 'done' | 'cancelled' | 'failed';
  total: number;
  completed: number;
  failed: number;
  /** The media being downloaded from Telegram: its position (from 1) in the selection. */
  current: { index: number; percent: number } | null;
  error: string;
  /** Unix time of the server's last update. */
  updatedAt: number;
}

async function request<T>(path: string, body?: unknown): Promise<T> {
  const response = await fetch(path, {
    method: body === undefined ? 'GET' : 'POST',
    credentials: 'same-origin',
    // State-changing requests must be JSON: the server rejects anything else.
    headers: body === undefined ? { Accept: 'application/json' } : { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  if (response.status === 401) {
    throw new Unauthorized();
  }

  let data: unknown = null;
  try {
    data = await response.json();
  } catch {
    // Not JSON: a PHP error page or a proxy failure.
  }
  if (data === null || typeof data !== 'object') {
    throw new Error(`The server answered with an unexpected response (HTTP ${response.status}).`);
  }
  // Some errors (a wrong 2FA password) are part of the answer: the caller reads them.
  if (!response.ok && !('status' in data)) {
    const error = 'error' in data && typeof data.error === 'string' ? data.error : `HTTP ${response.status}`;
    throw new Error(error);
  }

  return data as T;
}

const query = (params: Record<string, string | number | undefined>): string => {
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== '') {
      search.set(key, String(value));
    }
  }
  const text = search.toString();
  return text === '' ? '' : `?${text}`;
};

export const api = {
  loginState: () => request<LoginState>('/api/login'),
  submitPassword: (password: string) => request<LoginState>('/api/login/password', { password }),
  logout: () => request<{ status: 'logged_out' }>('/api/logout', {}),
  dialogs: (q: string, page: number, refresh = false) =>
    request<DialogDirectory>(`/api/dialogs${query({ q, page: page > 1 ? page : undefined, refresh: refresh ? 1 : undefined })}`),
  media: (chat: string, type: MediaType, offset?: number) =>
    request<MediaPage>(`/api/media${query({ chat, type, offset })}`),
  zipProgress: (id: string) => request<ZipProgress>(`/api/zip-progress${query({ id })}`),
};

export const errorMessage = (error: unknown): string =>
  error instanceof Error ? error.message : 'Unexpected error.';

/** A random ID for a ZIP download, so the page can follow its progress (32 hexadecimal characters). */
export const newProgressId = (): string =>
  Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');

/** Builds the link of a ZIP download; the browser saves the archive itself. */
export const zipDownloadUrl = (chat: string, ids: number[], progressId: string): string =>
  `/download-zip?${new URLSearchParams({ chat, ids: ids.join(','), progress: progressId }).toString()}`;
