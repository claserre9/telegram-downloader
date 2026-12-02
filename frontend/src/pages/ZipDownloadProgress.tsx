import { useEffect, useState } from 'react';
import { api, Unauthorized, type ZipProgress } from '../api';

export interface ZipJob {
  id: string;
  /** Names of the selected media, in archive order, to show which one is downloading. */
  names: string[];
}

const POLL_MS = 1000;
/** How long to wait for the server to start the download before giving up following it. */
const START_TIMEOUT_MS = 30_000;
/** Without any update for this long, the server probably stopped (restart, crash). */
const STALE_SECONDS = 120;

/** Follows one ZIP download: the browser saves the file, this shows what the server is doing. */
export function ZipDownloadProgress({ job, onDismiss }: { job: ZipJob; onDismiss: () => void }) {
  const [progress, setProgress] = useState<ZipProgress | null>(null);
  const [lost, setLost] = useState(false);

  useEffect(() => {
    let stopped = false;
    let timer: number | undefined;
    const startedAt = Date.now();

    const poll = async () => {
      try {
        const state = await api.zipProgress(job.id);
        if (stopped) {
          return;
        }
        setProgress(state);
        if (state.status !== 'running') {
          return;
        }
      } catch (error) {
        if (stopped || error instanceof Unauthorized) {
          return;
        }
        // Not found yet: the browser may not have sent the download request.
        if (Date.now() - startedAt > START_TIMEOUT_MS) {
          setLost(true);
          return;
        }
      }
      timer = window.setTimeout(() => void poll(), POLL_MS);
    };
    timer = window.setTimeout(() => void poll(), POLL_MS / 2);

    return () => {
      stopped = true;
      window.clearTimeout(timer);
    };
  }, [job.id]);

  const total = progress?.total ?? job.names.length;
  const finished = progress !== null && progress.status !== 'running';
  const stale = progress?.status === 'running' && Date.now() / 1000 - progress.updatedAt > STALE_SECONDS;

  let percent = 0;
  let message: string;
  let detail = '';
  if (lost) {
    message = 'Could not follow this download. Check the downloads of your browser.';
  } else if (progress === null) {
    message = `Starting the ZIP download of ${total} media…`;
  } else if (progress.status === 'running') {
    const current = progress.current;
    percent = ((progress.completed + (current ? current.percent / 100 : 0)) / Math.max(1, total)) * 100;
    message = current
      ? `Downloading media ${current.index} of ${total} from Telegram`
      : `Adding media to the ZIP file (${progress.completed} of ${total} done)`;
    detail = current ? `${job.names[current.index - 1] ?? ''} — ${current.percent.toFixed(0)} %` : '';
    if (stale) {
      detail = 'No news from the server for two minutes: the download may have stopped.';
    }
  } else if (progress.status === 'done') {
    percent = 100;
    const saved = progress.total - progress.failed;
    message = `ZIP ready: ${saved} of ${progress.total} media. Your browser finishes saving the file.`;
    if (progress.failed > 0) {
      detail = `${progress.failed} could not be downloaded: see errors.txt in the archive.`;
    }
  } else if (progress.status === 'cancelled') {
    message = 'Download cancelled.';
  } else {
    message = `Download failed${progress.error ? `: ${progress.error}` : '.'}`;
  }

  const failedState = lost || progress?.status === 'failed' || progress?.status === 'cancelled';

  return (
    <div className={`zip-progress${failedState ? ' zip-progress-error' : ''}`}>
      <div className="zip-progress-text">
        <span>{message}</span>
        {detail && <span className="muted">{detail}</span>}
      </div>
      {!failedState && (
        <progress max={100} value={progress === null ? undefined : percent} aria-label="ZIP download progress">
          {percent.toFixed(0)} %
        </progress>
      )}
      {(finished || lost) && (
        <button type="button" className="link-button" onClick={onDismiss}>
          Dismiss
        </button>
      )}
    </div>
  );
}
