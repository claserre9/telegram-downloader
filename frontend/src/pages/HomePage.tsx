import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { api, type DialogDirectory, type MediaType } from '../api';
import { Layout, useApiError } from '../Layout';

const pageLink = (page: number, query: string): string => {
  const params = new URLSearchParams();
  if (page > 1) {
    params.set('page', String(page));
  }
  if (query !== '') {
    params.set('q', query);
  }
  const search = params.toString();
  return search === '' ? '/' : `/?${search}`;
};

const TYPE_LABELS: Record<string, string> = {
  user: 'Private',
  bot: 'Bot',
  chat: 'Group',
  group: 'Group',
  supergroup: 'Group',
  channel: 'Channel',
};

const typeLabel = (type: string): string => TYPE_LABELS[type] ?? type;

/** Up to two letters from the conversation's name, as Telegram shows when there is no photo. */
const initials = (name: string): string => {
  const words = name.match(/[\p{L}\p{N}]+/gu) ?? [];
  const letters = words.slice(0, 2).map((word) => [...word][0].toUpperCase());
  return letters.join('') || '#';
};

const AVATAR_COLORS = ['#e17076', '#eda86c', '#a695e7', '#7bc862', '#6ec9cb', '#65aadd', '#ee7aae'];

/** The same colour for a conversation on every visit. */
const avatarColor = (id: string): string => {
  let hash = 0;
  for (const char of id) {
    hash = (hash * 31 + char.charCodeAt(0)) | 0;
  }
  return AVATAR_COLORS[Math.abs(hash) % AVATAR_COLORS.length];
};

export function HomePage() {
  const navigate = useNavigate();
  const apiError = useApiError();
  const [searchParams] = useSearchParams();
  const query = (searchParams.get('q') ?? '').trim();
  const page = Math.max(1, Number.parseInt(searchParams.get('page') ?? '1', 10) || 1);

  const [directory, setDirectory] = useState<DialogDirectory | null>(null);
  const [requestError, setRequestError] = useState('');
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState(query);
  const latestRequest = useRef(0);

  useEffect(() => setSearch(query), [query]);

  const load = useCallback(
    async (refresh = false) => {
      const requestId = ++latestRequest.current;
      setLoading(true);
      try {
        const result = await api.dialogs(query, page, refresh);
        if (requestId === latestRequest.current) {
          setDirectory(result);
          setRequestError('');
        }
      } catch (error) {
        if (requestId === latestRequest.current) {
          setRequestError(apiError(error));
        }
      } finally {
        if (requestId === latestRequest.current) {
          setLoading(false);
        }
      }
    },
    [query, page, apiError],
  );

  useEffect(() => {
    void load();
  }, [load]);

  const submitSearch = (event: FormEvent) => {
    event.preventDefault();
    navigate(pageLink(1, search.trim()));
  };

  const logout = async () => {
    try {
      await api.logout();
    } finally {
      navigate('/login', { replace: true });
    }
  };

  const error = requestError || directory?.error || '';
  const total = directory?.total ?? 0;

  return (
    <Layout title="Telegram Media Downloader">
      <div className="home-layout">
        <section className="card conversation-card" aria-labelledby="conversations-heading">
          <div className="section-heading">
            <div>
              <p className="eyebrow">YOUR LIBRARY</p>
              <h2 id="conversations-heading">Conversations</h2>
            </div>
            <button type="button" className="link-button" onClick={() => void logout()}>
              Logout
            </button>
          </div>
          <p className="muted">Browse media from your chats, channels and groups.</p>
          {error && (
            <p className="error" role="alert">
              {error}
            </p>
          )}
          <form className="directory-search" onSubmit={submitSearch}>
            <label>
              Search conversations
              <input
                type="search"
                name="q"
                value={search}
                placeholder="Name or username"
                onChange={(event) => setSearch(event.target.value)}
              />
            </label>
            <button type="submit">Search</button>
          </form>
          <div className="directory-actions">
            {query ? <Link to="/">Clear search</Link> : <span className="muted">Search by name or username</span>}
            <button type="button" className="link-button" disabled={loading} onClick={() => void load(true)}>
              {loading ? 'Loading…' : 'Refresh list'}
            </button>
          </div>

          {directory === null ? (
            !error && (
              <p className="muted" role="status">
                Loading conversations…
              </p>
            )
          ) : total > 0 ? (
            <>
              <p className="directory-summary">
                <span>
                  <strong>{total}</strong> {total === 1 ? 'conversation' : 'conversations'}
                </span>
                <span className="muted">
                  Page {directory.page} of {directory.pages}
                </span>
              </p>
              <ul className="dialog-list">
                {directory.items.map((dialog) => (
                  <li key={dialog.id}>
                    <Link className="dialog-row" to={`/media?chat=${encodeURIComponent(dialog.id)}`}>
                      <span className="dialog-avatar" style={{ background: avatarColor(dialog.id) }} aria-hidden="true">
                        {initials(dialog.name)}
                      </span>
                      <span className="dialog-text">
                        <span className="dialog-name">{dialog.name}</span>
                        {dialog.username !== '' && <span className="dialog-username">@{dialog.username}</span>}
                      </span>
                      <span className={`dialog-type dialog-type-${dialog.type}`}>{typeLabel(dialog.type)}</span>
                      <span className="dialog-chevron" aria-hidden="true">
                        ›
                      </span>
                    </Link>
                  </li>
                ))}
              </ul>
              <nav className="pagination" aria-label="Conversation pages">
                {directory.page > 1 ? <Link to={pageLink(directory.page - 1, query)}>Previous</Link> : <span />}
                {directory.page < directory.pages && <Link to={pageLink(directory.page + 1, query)}>Next</Link>}
              </nav>
            </>
          ) : error ? (
            <div className="empty-state">
              <h3>Conversation list unavailable</h3>
              <p className="muted">You can try refreshing or use the manual form.</p>
            </div>
          ) : query ? (
            <div className="empty-state">
              <h3>No matching conversations</h3>
              <p className="muted">Try a different name or username.</p>
              <Link to="/">Clear search</Link>
            </div>
          ) : (
            <div className="empty-state">
              <h3>No conversations found</h3>
              <p className="muted">Refresh the list or open a conversation manually.</p>
            </div>
          )}
        </section>

        <ManualAccess />
      </div>
    </Layout>
  );
}

function ManualAccess() {
  const navigate = useNavigate();
  const [chat, setChat] = useState('');
  const [type, setType] = useState<MediaType>('');

  const open = (event: FormEvent) => {
    event.preventDefault();
    const params = new URLSearchParams({ chat: chat.trim() });
    if (type !== '') {
      params.set('type', type);
    }
    navigate(`/media?${params.toString()}`);
  };

  return (
    <aside className="card manual-card" aria-labelledby="manual-heading">
      <p className="eyebrow">DIRECT ACCESS</p>
      <h2 id="manual-heading">Open a conversation</h2>
      <p className="muted">You can also enter a public username, chat ID or phone number.</p>
      <form className="stacked-form" onSubmit={open}>
        <label>
          Chat, channel or group
          <input
            type="text"
            name="chat"
            required
            placeholder="@channel or chat id"
            value={chat}
            onChange={(event) => setChat(event.target.value)}
          />
        </label>
        <MediaTypeSelect value={type} onChange={setType} />
        <button type="submit">Browse</button>
      </form>
    </aside>
  );
}

export function MediaTypeSelect({ value, onChange }: { value: MediaType; onChange: (type: MediaType) => void }) {
  return (
    <label>
      Type
      <select name="type" value={value} onChange={(event) => onChange(event.target.value as MediaType)}>
        <option value="">All</option>
        <option value="photo">Photos</option>
        <option value="video">Videos</option>
        <option value="document">Documents</option>
        <option value="audio">Audio</option>
      </select>
    </label>
  );
}
