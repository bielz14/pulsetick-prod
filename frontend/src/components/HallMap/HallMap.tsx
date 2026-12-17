import { memo, useEffect, useMemo, useRef, useState, type MouseEvent } from 'react';
import type { ConnectionState } from '../../hooks/useSocket';
import { KeyedStore } from '../../lib/keyedStore';
import type { SeatStateStore } from '../../lib/seatState';
import type { HallLayout } from '../../types';
import { Seat } from './Seat';
import { isSelectable } from './seatView';
import './HallMap.css';

export interface HallMapProps {
  layout: HallLayout;
  /** Live seat statuses from useSocket(). */
  seats: SeatStateStore;
  connection: ConnectionState;
  /** Seat ids the current user holds (filled from /reserve responses). */
  ownHolds: KeyedStore<true>;
  /** booking-node MAX_SEATS_PER_RESERVATION. */
  maxSelectable: number;
  onSelectionChange: (seatIds: readonly string[]) => void;
}

const LEGEND = [
  ['available', 'Свободно'],
  ['selected', 'Выбрано'],
  ['mine', 'Ваша бронь'],
  ['reserved', 'Забронировано'],
  ['sold', 'Продано'],
] as const;

const BANNER: Record<Exclude<ConnectionState, 'live'>, string> = {
  connecting: 'Загружаем статусы мест…',
  reconnecting: 'Соединение потеряно, переподключаемся…',
  offline: 'Нет сети. Статусы мест могут быть неактуальны.',
};

/**
 * SVG hall plan for 5000+ seats.
 *
 * Render cost model:
 *  - seat elements are created once per layout (useMemo) and reused, so a
 *    HallMap re-render (connection banner, counter) doesn't even reach Seat.memo;
 *  - live updates bypass HallMap entirely: useSocket writes to SeatStateStore
 *    and only the affected <Seat> components re-render;
 *  - one delegated click handler instead of 5000 closures.
 */
export const HallMap = memo(function HallMap({
  layout,
  seats,
  connection,
  ownHolds,
  maxSelectable,
  onSelectionChange,
}: HallMapProps) {
  const [selection] = useState(() => new KeyedStore<true>());
  const [selectedCount, setSelectedCount] = useState(0);

  const onChangeRef = useRef(onSelectionChange);
  useEffect(() => {
    onChangeRef.current = onSelectionChange;
  }, [onSelectionChange]);

  // Report selection changes (Map keeps insertion order = click order).
  useEffect(
    () =>
      selection.subscribeChanges(() => {
        const ids = Array.from(selection.keys());
        setSelectedCount(ids.length);
        onChangeRef.current(ids);
      }),
    [selection],
  );

  // Another hall or another concert's store invalidates the selection.
  useEffect(() => selection.clear(), [selection, layout, seats]);

  // A selected seat got taken (by anyone, including our own reservation) -> unselect it.
  useEffect(
    () =>
      seats.subscribeChanges((changed) => {
        const lost = changed.filter((id) => selection.get(id) && !isSelectable(seats.get(id)));
        if (lost.length > 0) selection.setMany(lost.map((id) => [id, undefined] as const));
      }),
    [seats, selection],
  );

  const seatElements = useMemo(
    () =>
      layout.seats.map((seat) => (
        <Seat key={seat.id} seat={seat} seats={seats} selection={selection} ownHolds={ownHolds} />
      )),
    [layout, seats, selection, ownHolds],
  );

  const handleClick = (e: MouseEvent<SVGSVGElement>): void => {
    if (!(e.target instanceof Element)) return;
    const seatId = e.target.closest<SVGElement>('[data-seat-id]')?.dataset.seatId;
    if (!seatId) return;

    if (selection.get(seatId)) {
      selection.set(seatId, undefined);
      return;
    }
    if (!isSelectable(seats.get(seatId))) return;
    if (selectedCount >= maxSelectable) return;
    selection.set(seatId, true);
  };

  const stale = connection !== 'live';

  return (
    <div className="hall-map">
      <div className="hall-map__toolbar">
        <ul className="hall-map__legend">
          {LEGEND.map(([view, label]) => (
            <li key={view}>
              <svg width="12" height="12" aria-hidden="true">
                <circle cx="6" cy="6" r="5" className={`seat seat--${view}`} />
              </svg>
              {label}
            </li>
          ))}
        </ul>
        <span className="hall-map__counter">
          Выбрано {selectedCount} из {maxSelectable}
        </span>
      </div>

      {connection !== 'live' && (
        <div className="hall-map__banner" role="status">
          {BANNER[connection]}
        </div>
      )}

      <svg
        className={stale ? 'hall-map__svg hall-map__svg--stale' : 'hall-map__svg'}
        viewBox={`0 0 ${layout.width} ${layout.height}`}
        role="group"
        aria-label="Схема зала"
        onClick={handleClick}
      >
        {seatElements}
      </svg>
    </div>
  );
});
