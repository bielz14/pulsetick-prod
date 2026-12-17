import type { IsoDateTime } from '../../types';
import { useQueue } from './useQueue';
import './WaitingRoom.css';

export interface WaitingRoomProps {
  concertId: string;
  /** Logged-in user (= token `sub`); scopes the persisted queue token. */
  userId: string;
  /** Fired once the user may pick seats; `until` is the admission deadline. */
  onAdmitted: (until: IsoDateTime) => void;
}

function formatEta(sec: number): string {
  if (sec < 60) return 'меньше минуты';
  const min = Math.round(sec / 60);
  if (min < 60) return `≈ ${min} мин`;
  return `≈ ${Math.floor(min / 60)} ч ${min % 60} мин`;
}

const nf = new Intl.NumberFormat('ru-RU');

/**
 * Electronic waiting room screen. Resumes the user's place across reloads
 * (queue token in localStorage) and survives network failures with
 * exponential backoff; see useQueue.
 */
export function WaitingRoom({ concertId, userId, onAdmitted }: WaitingRoomProps) {
  const { phase, retrying, fatalError, rejoin } = useQueue(concertId, userId, onAdmitted);

  return (
    <section className="waiting-room" aria-live="polite">
      <h1 className="waiting-room__title">Вы в очереди</h1>

      {phase.kind === 'joining' && <p>Встаём в очередь…</p>}

      {phase.kind === 'waiting' && (
        <>
          <p className="waiting-room__position">
            Ваш номер: <strong>{nf.format(phase.position)}</strong> из {nf.format(phase.total)}
          </p>
          <progress
            className="waiting-room__progress"
            max={Math.max(1, phase.initialPosition)}
            value={Math.max(0, phase.initialPosition - phase.position)}
          />
          <p className="waiting-room__eta">
            Ожидание: {phase.etaSec === null ? 'рассчитываем…' : formatEta(phase.etaSec)}
          </p>
          <p className="waiting-room__hint">
            Не закрывайте вкладку. Перезагрузка страницы не сбросит ваше место в очереди.
          </p>
        </>
      )}

      {phase.kind === 'admitted' && <p>Ваша очередь подошла! Открываем схему зала…</p>}

      {phase.kind === 'left' && (
        <div className="waiting-room__left">
          <p>
            {phase.reason === 'admission_expired'
              ? 'Время на выбор мест истекло.'
              : 'Ваше место в очереди потеряно.'}
          </p>
          <button type="button" onClick={rejoin}>
            Встать в очередь заново
          </button>
        </div>
      )}

      {fatalError ? (
        <p className="waiting-room__error" role="alert">
          Не удалось встать в очередь. Обновите страницу или попробуйте позже.
        </p>
      ) : (
        retrying && (
          <p className="waiting-room__warn" role="status">
            Связь с сервером нестабильна, повторяем запрос…
          </p>
        )
      )}
    </section>
  );
}
