import { useEffect, useRef, useState } from 'react';
import type { MediaItem } from '../api';

interface Props {
  /** The previewable media of the page, in table order, to move between them. */
  items: MediaItem[];
  index: number;
  onNavigate: (index: number) => void;
  onClose: () => void;
}

/** Shows a photo or plays a video or audio file in a modal dialog, before the user decides to download it. */
export function MediaPreviewDialog({ items, index, onNavigate, onClose }: Props) {
  const dialog = useRef<HTMLDialogElement>(null);
  const item = items[index];
  // Tied to a media rather than reset when it changes: a cached image can load before any reset.
  const [failedId, setFailedId] = useState<number | null>(null);
  const [loadedId, setLoadedId] = useState<number | null>(null);
  const failed = item !== undefined && failedId === item.id;
  const loading = item !== undefined && loadedId !== item.id;

  useEffect(() => {
    const element = dialog.current;
    if (element !== null && !element.open) {
      // A modal <dialog> keeps the focus inside and closes with Escape.
      element.showModal();
    }
  }, []);

  const hasPrevious = index > 0;
  const hasNext = index < items.length - 1;

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      // Arrow keys move between media, except while seeking in a video or song.
      if (event.target instanceof HTMLMediaElement) {
        return;
      }
      if (event.key === 'ArrowLeft' && hasPrevious) {
        onNavigate(index - 1);
      } else if (event.key === 'ArrowRight' && hasNext) {
        onNavigate(index + 1);
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [index, hasPrevious, hasNext, onNavigate]);

  if (item === undefined || item.previewUrl === null) {
    return null;
  }

  return (
    <dialog
      ref={dialog}
      className="preview-dialog"
      aria-labelledby="preview-title"
      onClose={onClose}
      // A click on the backdrop (the dialog itself, outside its content) closes it.
      onClick={(event) => {
        if (event.target === dialog.current) {
          dialog.current.close();
        }
      }}
    >
      <div className="preview-content">
        <div className="preview-header">
          <div className="preview-title">
            <h2 id="preview-title">{item.name}</h2>
            <span className="muted">
              {item.date} · {item.size} · {index + 1} of {items.length}
            </span>
          </div>
          <div className="preview-actions">
            <a className="button" href={item.downloadUrl}>
              Download
            </a>
            <button type="button" className="preview-close" aria-label="Close preview" onClick={() => dialog.current?.close()}>
              ×
            </button>
          </div>
        </div>

        <div className="preview-stage">
          {hasPrevious && (
            <button type="button" className="preview-nav preview-previous" aria-label="Previous media" onClick={() => onNavigate(index - 1)}>
              ‹
            </button>
          )}

          {failed ? (
            <div className="preview-message">
              <p>
                {item.preview === 'video'
                  ? 'Your browser cannot play this video (its format is not supported).'
                  : item.preview === 'audio'
                    ? 'Your browser cannot play this audio file (its format is not supported).'
                    : 'This image could not be loaded.'}
              </p>
              <a className="button" href={item.downloadUrl}>
                Download it instead
              </a>
            </div>
          ) : item.preview === 'audio' ? (
            <div className="preview-audio">
              {item.thumbnailUrl ? (
                <img className="preview-audio-cover" src={item.thumbnailUrl} alt="" />
              ) : (
                <span className="preview-audio-cover preview-audio-icon" aria-hidden="true">
                  ♪
                </span>
              )}
              <p className="preview-audio-name">{item.name}</p>
              {/* key: a new element per media, so the previous song stops. */}
              <audio
                key={item.id}
                src={item.previewUrl}
                controls
                autoPlay
                preload="metadata"
                onError={() => setFailedId(item.id)}
              />
            </div>
          ) : item.preview === 'video' ? (
            // key: a new element per media, so the previous video stops.
            <video
              key={item.id}
              className="preview-media"
              src={item.previewUrl}
              poster={item.thumbnailUrl ?? undefined}
              controls
              autoPlay
              playsInline
              preload="metadata"
              onError={() => setFailedId(item.id)}
            />
          ) : (
            <>
              {loading && (
                <p className="preview-loading" role="status">
                  Loading from Telegram…
                </p>
              )}
              <img
                key={item.id}
                className="preview-media"
                src={item.previewUrl}
                alt={item.name}
                style={loading && item.placeholder ? { backgroundImage: `url("${item.placeholder}")` } : undefined}
                onLoad={() => setLoadedId(item.id)}
                onError={() => setFailedId(item.id)}
              />
            </>
          )}

          {hasNext && (
            <button type="button" className="preview-nav preview-next" aria-label="Next media" onClick={() => onNavigate(index + 1)}>
              ›
            </button>
          )}
        </div>
      </div>
    </dialog>
  );
}
