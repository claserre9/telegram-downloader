import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { api, newProgressId, zipDownloadUrl, type MediaItem, type MediaType } from '../api';
import { Layout, useApiError } from '../Layout';
import { MediaPreviewDialog } from './MediaPreviewDialog';
import { ZipDownloadProgress, type ZipJob } from './ZipDownloadProgress';

const MEDIA_TYPES: MediaType[] = ['', 'photo', 'video', 'document', 'audio'];
/** Same limit as ZipDownload::MAX_FILES on the server. */
const MAX_ZIP_FILES = 100;
const ICONS: Record<string, string> = { audio: '♪', video: '▶', photo: '🖼' };
const TABS: { type: MediaType; label: string }[] = [
  { type: '', label: 'All' },
  { type: 'photo', label: 'Photos' },
  { type: 'video', label: 'Videos' },
  { type: 'document', label: 'Documents' },
  { type: 'audio', label: 'Audio' },
];

type View = 'grid' | 'list';
const VIEW_KEY = 'mediaView';

const savedView = (): View => {
  try {
    return localStorage.getItem(VIEW_KEY) === 'list' ? 'list' : 'grid';
  } catch {
    return 'grid';
  }
};

interface MonthGroup {
  key: string;
  label: string;
  items: MediaItem[];
}

const monthFormat = new Intl.DateTimeFormat('en-US', { month: 'long', year: 'numeric' });

/** Consecutive media of the same month, newest first like the messages. Dates are "YYYY-MM-DD HH:MM:SS". */
const groupByMonth = (items: MediaItem[]): MonthGroup[] => {
  const groups: MonthGroup[] = [];
  for (const item of items) {
    const key = item.date.slice(0, 7);
    let group = groups.at(-1);
    if (group === undefined || group.key !== key) {
      const [year, month] = key.split('-').map(Number);
      const label = year > 1970 && month >= 1 ? monthFormat.format(new Date(year, month - 1, 1)) : 'Unknown date';
      group = { key, label, items: [] };
      groups.push(group);
    }
    group.items.push(item);
  }
  return groups;
};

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
  const [selected, setSelected] = useState<ReadonlySet<number>>(new Set());
  const [zipJobs, setZipJobs] = useState<ZipJob[]>([]);
  /** Message ID of the media shown in the preview dialog. */
  const [previewId, setPreviewId] = useState<number | null>(null);
  const [view, setView] = useState<View>(savedView);
  const previewable = items.filter((item) => item.previewUrl !== null);
  const previewIndex = previewable.findIndex((item) => item.id === previewId);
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
    setSelected(new Set());
    setPreviewId(null);
    void load();
  }, [load]);

  const changeView = (newView: View) => {
    setView(newView);
    try {
      localStorage.setItem(VIEW_KEY, newView);
    } catch {
      // Private browsing: the choice lasts until the page is reloaded.
    }
  };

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
              <ViewToggle value={view} onChange={changeView} />
            </div>
            <MediaTabs value={type} onChange={changeType} />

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
              <>
                <SelectionBar
                  chat={chat}
                  items={items}
                  selected={selected}
                  onChange={setSelected}
                  onDownload={(job) => {
                    setZipJobs((jobs) => [job, ...jobs]);
                    setSelected(new Set());
                  }}
                />
                {zipJobs.length > 0 && (
                  <div className="zip-progress-list" aria-live="polite">
                    {zipJobs.map((job) => (
                      <ZipDownloadProgress
                        key={job.id}
                        job={job}
                        onDismiss={() => setZipJobs((jobs) => jobs.filter((other) => other.id !== job.id))}
                      />
                    ))}
                  </div>
                )}
                {view === 'grid' ? (
                  <MediaGrid items={items} selected={selected} onChange={setSelected} onPreview={setPreviewId} />
                ) : (
                  <MediaTable items={items} selected={selected} onChange={setSelected} onPreview={setPreviewId} />
                )}
              </>
            )}

            {loaded && nextOffset !== null && (
              <p className="load-more">
                <button type="button" className="secondary-button" disabled={loading} onClick={() => void load(nextOffset)}>
                  {loading ? 'Loading…' : 'Older messages'}
                </button>
              </p>
            )}
          </>
        )}
      </section>

      {previewIndex >= 0 && (
        <MediaPreviewDialog
          items={previewable}
          index={previewIndex}
          onNavigate={(index) => setPreviewId(previewable[index]?.id ?? null)}
          onClose={() => setPreviewId(null)}
        />
      )}
    </Layout>
  );
}

interface SelectionProps {
  items: MediaItem[];
  selected: ReadonlySet<number>;
  onChange: (selected: ReadonlySet<number>) => void;
}

const toggled = (selected: ReadonlySet<number>, id: number): ReadonlySet<number> => {
  const next = new Set(selected);
  if (next.has(id)) {
    next.delete(id);
  } else {
    next.add(id);
  }
  return next;
};

/** Selects every media of a group, or unselects them all when they already are. */
const toggledGroup = (selected: ReadonlySet<number>, items: MediaItem[]): ReadonlySet<number> => {
  const next = new Set(selected);
  const all = items.every((item) => next.has(item.id));
  for (const item of items) {
    if (all) {
      next.delete(item.id);
    } else {
      next.add(item.id);
    }
  }
  return next;
};

function MediaTabs({ value, onChange }: { value: MediaType; onChange: (type: MediaType) => void }) {
  return (
    <div className="media-tabs" role="group" aria-label="Media type">
      {TABS.map((tab) => (
        <button
          key={tab.type}
          type="button"
          className="media-tab"
          aria-pressed={tab.type === value}
          onClick={() => onChange(tab.type)}
        >
          {tab.label}
        </button>
      ))}
    </div>
  );
}

function ViewToggle({ value, onChange }: { value: View; onChange: (view: View) => void }) {
  return (
    <div className="view-toggle" role="group" aria-label="Layout">
      <button type="button" aria-pressed={value === 'grid'} onClick={() => onChange('grid')}>
        <span aria-hidden="true">▦</span> Grid
      </button>
      <button type="button" aria-pressed={value === 'list'} onClick={() => onChange('list')}>
        <span aria-hidden="true">☰</span> List
      </button>
    </div>
  );
}

function MonthHeading({ group, selected, onChange }: { group: MonthGroup } & Omit<SelectionProps, 'items'>) {
  const all = group.items.every((item) => selected.has(item.id));
  return (
    <div className="media-month">
      <h3>{group.label}</h3>
      <span className="muted">{group.items.length}</span>
      <button type="button" className="link-button" onClick={() => onChange(toggledGroup(selected, group.items))}>
        {all ? 'Unselect month' : 'Select month'}
      </button>
    </div>
  );
}

/** Square thumbnails, like Telegram's shared media. While media are selected, a click selects instead of opening. */
function MediaGrid({ items, selected, onChange, onPreview }: SelectionProps & { onPreview: (id: number) => void }) {
  const selecting = selected.size > 0;
  return (
    <div className="media-grid">
      {groupByMonth(items).map((group) => (
        <section key={group.key} aria-label={group.label}>
          <MonthHeading group={group} selected={selected} onChange={onChange} />
          <ul className="media-tiles">
            {group.items.map((item) => (
              <MediaTile
                key={item.id}
                item={item}
                isSelected={selected.has(item.id)}
                selecting={selecting}
                onToggle={() => onChange(toggled(selected, item.id))}
                onPreview={onPreview}
              />
            ))}
          </ul>
        </section>
      ))}
    </div>
  );
}

function MediaTile({
  item,
  isSelected,
  selecting,
  onToggle,
  onPreview,
}: {
  item: MediaItem;
  isSelected: boolean;
  selecting: boolean;
  onToggle: () => void;
  onPreview: (id: number) => void;
}) {
  const visual = item.thumbnailUrl ? (
    <img
      src={item.thumbnailUrl}
      alt=""
      loading="lazy"
      decoding="async"
      style={item.placeholder ? { backgroundImage: `url("${item.placeholder}")` } : undefined}
    />
  ) : (
    <span className="media-tile-file">
      <span className="media-tile-icon" aria-hidden="true">
        {ICONS[item.type] ?? '📄'}
      </span>
      <span className="media-tile-name">{item.name}</span>
    </span>
  );
  const verb = item.preview === 'video' ? 'Watch' : 'View';

  let body;
  if (selecting) {
    body = (
      <button
        type="button"
        className="media-tile-body"
        aria-pressed={isSelected}
        aria-label={`Select ${item.name}`}
        onClick={onToggle}
      >
        {visual}
      </button>
    );
  } else if (item.previewUrl !== null) {
    body = (
      <button
        type="button"
        className="media-tile-body"
        aria-label={`${verb} ${item.name}`}
        onClick={() => onPreview(item.id)}
      >
        {visual}
      </button>
    );
  } else {
    // A plain link: the browser streams the file instead of holding it in memory.
    body = (
      <a className="media-tile-body" href={item.downloadUrl} aria-label={`Download ${item.name}`}>
        {visual}
      </a>
    );
  }

  return (
    <li className={`media-tile${isSelected ? ' selected' : ''}${selecting ? ' selecting' : ''}`} title={item.name}>
      {body}
      <label className="media-tile-check">
        <input type="checkbox" aria-label={`Select ${item.name}`} checked={isSelected} onChange={onToggle} />
      </label>
      <a className="media-tile-download" href={item.downloadUrl} aria-label={`Download ${item.name}`} title="Download">
        <span aria-hidden="true">⤓</span>
      </a>
      {item.preview === 'video' && (
        <span className="media-tile-badge media-tile-video" aria-hidden="true">
          ▶
        </span>
      )}
      <span className="media-tile-badge media-tile-size">{item.size}</span>
    </li>
  );
}

/** Number of selected media and the button that downloads them as one ZIP file. */
function SelectionBar({
  chat,
  items,
  selected,
  onChange,
  onDownload,
}: SelectionProps & { chat: string; onDownload: (job: ZipJob) => void }) {
  // Newest first, like the table.
  const chosen = items.filter((item) => selected.has(item.id));
  const ids = chosen.map((item) => item.id);
  const tooMany = ids.length > MAX_ZIP_FILES;
  // Chosen before the click, so the link already carries it when the browser follows it.
  const [progressId, setProgressId] = useState(newProgressId);

  return (
    <div className="selection-bar" role="region" aria-label="Selection">
      <span role="status">
        {ids.length === 0 ? 'Select media to download several at once.' : `${ids.length} selected`}
      </span>
      {ids.length < items.length && (
        <button type="button" className="link-button" onClick={() => onChange(new Set(items.map((item) => item.id)))}>
          Select all
        </button>
      )}
      {ids.length > 0 && (
        <>
          <button type="button" className="link-button" onClick={() => onChange(new Set())}>
            Clear selection
          </button>
          {tooMany ? (
            <span className="error-text">At most {MAX_ZIP_FILES} media per ZIP file.</span>
          ) : (
            // A plain link: the browser streams the archive to disk instead of holding it in memory.
            <a
              className="button"
              href={zipDownloadUrl(chat, ids, progressId)}
              onClick={() => {
                onDownload({ id: progressId, names: chosen.map((item) => item.name) });
                setProgressId(newProgressId());
              }}
            >
              Download selected as ZIP
            </a>
          )}
        </>
      )}
    </div>
  );
}

function MediaTable({ items, selected, onChange, onPreview }: SelectionProps & { onPreview: (id: number) => void }) {
  const selectedCount = items.filter((item) => selected.has(item.id)).length;
  const allSelected = items.length > 0 && selectedCount === items.length;

  const toggle = (id: number) => onChange(toggled(selected, id));

  return (
    <table className="media-table">
      <thead>
        <tr>
          <th scope="col" className="media-select-col">
            <input
              type="checkbox"
              aria-label={allSelected ? 'Unselect all media' : 'Select all media'}
              checked={allSelected}
              ref={(checkbox) => {
                if (checkbox !== null) {
                  checkbox.indeterminate = selectedCount > 0 && !allSelected;
                }
              }}
              onChange={() => onChange(allSelected ? new Set() : new Set(items.map((item) => item.id)))}
            />
          </th>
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
      {groupByMonth(items).map((group) => (
        <tbody key={group.key}>
          <tr className="media-month-row">
            <th colSpan={7} scope="colgroup">
              <MonthHeading group={group} selected={selected} onChange={onChange} />
            </th>
          </tr>
          {group.items.map((item) => (
            <tr key={item.id} className={selected.has(item.id) ? 'selected' : undefined}>
              <td data-label="Select" className="media-select">
                <input
                  type="checkbox"
                  aria-label={`Select ${item.name}`}
                  checked={selected.has(item.id)}
                  onChange={() => toggle(item.id)}
                />
              </td>
              <td data-label="Preview" className="media-preview">
                <MediaThumb item={item} onPreview={onPreview} />
              </td>
              <td data-label="Date">{item.date}</td>
              <td data-label="Type">{item.type}</td>
              <td data-label="Name">{item.name}</td>
              <td data-label="Size">{item.size}</td>
              <td data-label="Action">
                <span className="media-actions">
                  {item.previewUrl !== null && (
                    <button type="button" className="link-button" onClick={() => onPreview(item.id)}>
                      {item.preview === 'video' ? 'Watch' : 'View'}
                    </button>
                  )}
                  <a href={item.downloadUrl}>Download</a>
                </span>
              </td>
            </tr>
          ))}
        </tbody>
      ))}
    </table>
  );
}

/** The thumbnail opens the preview of photos and videos; other media are downloaded, as before. */
function MediaThumb({ item, onPreview }: { item: MediaItem; onPreview: (id: number) => void }) {
  const image = item.thumbnailUrl ? (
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
  ) : (
    <span className={`media-thumb media-thumb-icon media-thumb-${item.type}`} aria-hidden="true">
      {ICONS[item.type] ?? '📄'}
    </span>
  );

  if (item.previewUrl !== null) {
    return (
      <button
        type="button"
        className="media-thumb-button"
        aria-label={`${item.preview === 'video' ? 'Watch' : 'View'} ${item.name}`}
        onClick={() => onPreview(item.id)}
      >
        {image}
        {item.preview === 'video' && (
          <span className="media-thumb-play" aria-hidden="true">
            ▶
          </span>
        )}
      </button>
    );
  }

  // Downloads are plain links: the browser streams the file instead of holding it in memory.
  return item.thumbnailUrl ? (
    <a href={item.downloadUrl} tabIndex={-1}>
      {image}
    </a>
  ) : (
    image
  );
}
