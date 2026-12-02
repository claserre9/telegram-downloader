import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { api, type MediaItem, type MediaType } from '../api';
import { Layout, useApiError } from '../Layout';
import { MediaTypeSelect } from './HomePage';

const MEDIA_TYPES: MediaType[] = ['', 'photo', 'video', 'document', 'audio'];
const ICONS: Record<string, string> = { audio: '♪', video: '▶', photo: '🖼' };

export function MediaPage() {
  const apiError = useApiError();
  const [searchParams, setSearchParams] = useSearchParams();
  const chat = (searchParams.get('chat') ?? '').trim();
  const requestedType = searchParams.get('type') ?? '';
  const type = (MEDIA_TYPES as string[]).includes(requestedType) ? (requestedType as MediaType) : '';

  const [items, setItems] = useState<MediaItem[]>([]);
  const [nextOffset, setNextOffset] = useState<number | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const [loaded, setLoaded] = useState(false);
  // Ignores the answer of a request made for another chat or type.
  const latestRequest = useRef(0);

  /** Loads the first page (no offset) or appends the next older page. */
  const load = useCallback(
    async (offset?: number) => {
      if (chat === '') {
        return;
      }
      const requestId = ++latestRequest.current;
      setLoading(true);
      try {
        const page = await api.media(chat, type, offset);
        if (requestId !== latestRequest.current) {
          return;
        }
        setItems((previous) => (offset === undefined ? page.items : [...previous, ...page.items]));
        setNextOffset(page.nextOffset);
        setError(page.error);
        setLoaded(true);
      } catch (failure) {
        if (requestId === latestRequest.current) {
          setError(apiError(failure));
        }
      } finally {
        if (requestId === latestRequest.current) {
          setLoading(false);
        }
      }
    },
    [chat, type, apiError],
  );

  useEffect(() => {
    setItems([]);
    setNextOffset(null);
    setError('');
    setLoaded(false);
    void load();
  }, [load]);

  const changeType = (newType: MediaType) => {
    const params = new URLSearchParams({ chat });
    if (newType !== '') {
      params.set('type', newType);
    }
    setSearchParams(params);
  };

  return (
    <Layout title="Media">
      <section className="card">
        <p className="muted">
          <Link to="/">Back</Link>
        </p>

        {error && (
          <p className="error" role="alert">
            {error}
          </p>
        )}

        {chat === '' ? (
          <p className="muted">No chat selected.</p>
        ) : (
          <>
            <div className="media-toolbar">
              <h2>Media in {chat}</h2>
              <MediaTypeSelect value={type} onChange={changeType} />
            </div>

            {!loaded ? (
              loading && (
                <p className="muted" role="status">
                  Loading media…
                </p>
              )
            ) : items.length === 0 ? (
              <p className="muted">
                {nextOffset !== null ? 'No photos or files in these messages.' : 'No photos or files found.'}
              </p>
            ) : (
              <MediaTable items={items} />
            )}

            {loaded && nextOffset !== null && (
              <p>
                <button type="button" className="link-button" disabled={loading} onClick={() => void load(nextOffset)}>
                  {loading ? 'Loading…' : 'Older messages'}
                </button>
              </p>
            )}
          </>
        )}
      </section>
    </Layout>
  );
}

function MediaTable({ items }: { items: MediaItem[] }) {
  return (
    <table className="media-table">
      <thead>
        <tr>
          <th scope="col" className="media-preview-col">
            Preview
          </th>
          <th scope="col">Date</th>
          <th scope="col">Type</th>
          <th scope="col">Name</th>
          <th scope="col">Size</th>
          <th scope="col">Action</th>
        </tr>
      </thead>
      <tbody>
        {items.map((item) => (
          <tr key={item.id}>
            <td data-label="Preview" className="media-preview">
              {item.thumbnailUrl ? (
                // Downloads are plain links: the browser streams the file instead of holding it in memory.
                <a href={item.downloadUrl} tabIndex={-1}>
                  <img
                    className="media-thumb"
                    src={item.thumbnailUrl}
                    alt=""
                    width={96}
                    height={72}
                    loading="lazy"
                    decoding="async"
                    style={item.placeholder ? { backgroundImage: `url("${item.placeholder}")` } : undefined}
                  />
                </a>
              ) : (
                <span className={`media-thumb media-thumb-icon media-thumb-${item.type}`} aria-hidden="true">
                  {ICONS[item.type] ?? '📄'}
                </span>
              )}
            </td>
            <td data-label="Date">{item.date}</td>
            <td data-label="Type">{item.type}</td>
            <td data-label="Name">{item.name}</td>
            <td data-label="Size">{item.size}</td>
            <td data-label="Action">
              <a href={item.downloadUrl}>Download</a>
            </td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}
