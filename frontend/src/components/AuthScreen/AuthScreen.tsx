import { useState, type FormEvent } from 'react';
import { authErrorCode, retryAfterSec } from '../../api/auth';
import { useLogin, useRegister } from '../../hooks/useAuth';
import './AuthScreen.css';

type Mode = 'login' | 'register';

/** auth.md §6: password 8–4096 chars, e-mail ≤ 180. */
const PASSWORD_MIN = 8;
const PASSWORD_MAX = 4096;
const EMAIL_MAX = 180;

function errorText(error: unknown): string {
  switch (authErrorCode(error)) {
    case 'invalid_credentials':
      return 'Неверный e-mail или пароль.';
    case 'email_taken':
      return 'Этот e-mail уже зарегистрирован. Войдите.';
    case 'too_many_attempts': {
      const sec = retryAfterSec(error);
      return `Слишком много попыток. Повторите через ${sec ?? 60} с.`;
    }
    case 'invalid_request':
      return 'Проверьте e-mail и пароль.';
    default:
      return 'Сервис временно недоступен. Попробуйте ещё раз.';
  }
}

export interface AuthScreenProps {
  /** Shown above the form, e.g. why login is needed. */
  reason?: string;
}

/** Login / registration. On success the session store switches the app to the logged-in view. */
export function AuthScreen({ reason }: AuthScreenProps) {
  const [mode, setMode] = useState<Mode>('login');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const loginMutation = useLogin();
  const registerMutation = useRegister();
  const active = mode === 'login' ? loginMutation : registerMutation;

  const onSubmit = (e: FormEvent<HTMLFormElement>): void => {
    e.preventDefault();
    active.mutate({ email: email.trim(), password });
  };

  const switchMode = (next: Mode): void => {
    setMode(next);
    loginMutation.reset();
    registerMutation.reset();
  };

  return (
    <section className="auth-screen">
      <h1 className="auth-screen__title">{mode === 'login' ? 'Вход' : 'Регистрация'}</h1>
      {reason && <p className="auth-screen__reason">{reason}</p>}

      <form className="auth-screen__form" onSubmit={onSubmit}>
        <label>
          E-mail
          <input
            type="email"
            autoComplete="email"
            required
            maxLength={EMAIL_MAX}
            value={email}
            onChange={(e) => setEmail(e.target.value)}
          />
        </label>
        <label>
          Пароль
          <input
            type="password"
            autoComplete={mode === 'login' ? 'current-password' : 'new-password'}
            required
            minLength={mode === 'register' ? PASSWORD_MIN : undefined}
            maxLength={PASSWORD_MAX}
            value={password}
            onChange={(e) => setPassword(e.target.value)}
          />
        </label>

        {active.isError && (
          <p className="auth-screen__error" role="alert">
            {errorText(active.error)}
          </p>
        )}

        <button type="submit" disabled={active.isPending}>
          {mode === 'login' ? 'Войти' : 'Зарегистрироваться'}
        </button>
      </form>

      <p className="auth-screen__switch">
        {mode === 'login' ? (
          <>
            Нет аккаунта?{' '}
            <button type="button" onClick={() => switchMode('register')}>
              Зарегистрироваться
            </button>
          </>
        ) : (
          <>
            Уже есть аккаунт?{' '}
            <button type="button" onClick={() => switchMode('login')}>
              Войти
            </button>
          </>
        )}
      </p>
    </section>
  );
}
