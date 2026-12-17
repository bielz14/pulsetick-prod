import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useState } from 'react';
import { getMyHolds, reserveSeats } from './api/booking';
import { fetchHallLayout } from './api/core';
import { httpStatus, responseError } from './api/http';
import { AuthScreen } from './components/AuthScreen';
import { HallMap } from './components/HallMap';
import { WaitingRoom } from './components/WaitingRoom';
import { logoutSession, useAuthUserId } from './hooks/useAuth';
import { useSocket } from './hooks/useSocket';
import { KeyedStore } from './lib/keyedStore';
import { ID_PATTERN, RESERVE_403_ERRORS } from './types';

/** booking-node MAX_SEATS_PER_RESERVATION default. */
const MAX_SEATS = 6;

function readConcertId(): string | null {
  const id = new URLSearchParams(window.location.search).get('concert');
  return id && ID_PATTERN.test(id) ? id : null;
}

export function App() {
  const [concertId] = useState(readConcertId);
  const userId = useAuthUserId();
  const queryClient = useQueryClient();

  // Account switch / logout (also from another tab, or a dead refresh token):
  // drop everything cached for the previous user.
  useEffect(() => {
    queryClient.clear();
  }, [userId, queryClient]);

  if (!concertId) return <p style={{ padding: 16 }}>Укажите концерт: ?concert=&lt;id&gt;</p>;

  // Product decision: no anonymous queue — joining the line requires an account.
  if (!userId) return <AuthScreen reason="Чтобы встать в очередь на продажу билетов, войдите в аккаунт." />;

  // key: a different user gets a fresh tree (queue state, selection, holds).
  return <ConcertFlow key={userId} concertId={concertId} userId={userId} />;
}

function ConcertFlow({ concertId, userId }: { concertId: string; userId: string }) {
  const [admitted, setAdmitted] = useState(false);

  return (
    <>
      <header style={{ display: 'flex', justifyContent: 'flex-end', padding: '8px 16px' }}>
        <button type="button" onClick={logoutSession}>
          Выйти
        </button>
      </header>
      {admitted ? (
        <Hall concertId={concertId} />
      ) : (
        <WaitingRoom concertId={concertId} userId={userId} onAdmitted={() => setAdmitted(true)} />
      )}
    </>
  );
}

function reserveErrorText(error: unknown): string {
  const status = httpStatus(error);
  if (status === 409) return 'Часть мест уже заняли, выберите другие.';
  if (status === 403) {
    const text = responseError(error);
    if (text === RESERVE_403_ERRORS.seatLimit) return 'Достигнут лимит мест на один вход в зал.';
    if (text === RESERVE_403_ERRORS.notAdmitted) return 'Время на выбор мест истекло.';
    return 'Бронирование недоступно.';
  }
  return 'Бронирование временно недоступно.';
}

function Hall({ concertId }: { concertId: string }) {
  const { seats, connection } = useSocket(concertId);
  const [selected, setSelected] = useState<readonly string[]>([]);
  const [ownHolds] = useState(() => new KeyedStore<true>());

  const layout = useQuery({
    queryKey: ['hall-layout', concertId],
    queryFn: ({ signal }) => fetchHallLayout(concertId, signal),
    staleTime: Infinity, // static plan; live statuses come over the socket
  });

  const reserve = useMutation({
    // userId is not sent: booking-node takes it from the access token.
    mutationFn: (seatIds: readonly string[]) => reserveSeats({ concertId, seatIds: [...seatIds] }),
    onSuccess: (res) => ownHolds.setMany(res.seatIds.map((id) => [id, true] as const)),
  });

  // "My" seats after a reload: the socket carries no userId, so ask booking-node.
  const myHolds = useQuery({
    queryKey: ['my-holds', concertId],
    queryFn: ({ signal }) => getMyHolds(concertId, signal),
    staleTime: 0,
    refetchOnWindowFocus: false,
  });
  useEffect(() => {
    if (myHolds.data) ownHolds.setMany(myHolds.data.map((hold) => [hold.seatId, true] as const));
  }, [myHolds.data, ownHolds]);

  const onSelectionChange = useCallback((ids: readonly string[]) => setSelected(ids), []);

  if (layout.isPending) return <p style={{ padding: 16 }}>Загружаем схему зала…</p>;
  if (layout.isError) return <p style={{ padding: 16 }}>Не удалось загрузить схему зала.</p>;

  return (
    <main style={{ padding: 16 }}>
      <HallMap
        layout={layout.data}
        seats={seats}
        connection={connection}
        ownHolds={ownHolds}
        maxSelectable={MAX_SEATS}
        onSelectionChange={onSelectionChange}
      />
      <button
        type="button"
        disabled={selected.length === 0 || reserve.isPending}
        onClick={() => reserve.mutate(selected)}
      >
        Забронировать ({selected.length})
      </button>
      {reserve.isSuccess && <p>Места забронированы до {new Date(reserve.data.expiresAt).toLocaleTimeString()}</p>}
      {reserve.isError && <p role="alert">{reserveErrorText(reserve.error)}</p>}
    </main>
  );
}
