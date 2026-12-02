import { FormEvent, useState } from "react";
import { ArrowLeft, ArrowRight, CheckCircle2, Code2, Eye, EyeOff, LoaderCircle, LockKeyhole, Sparkles } from "lucide-react";
import { apiRequest, setCsrfToken } from "./api";

export type AuthUser = {
  id: string;
  email: string;
  fullName: string;
  username: string;
};

type AuthResponse = {
  authenticated: boolean;
  emailConfirmationRequired?: boolean;
  csrfToken: string;
  message?: string;
  user: AuthUser | null;
};

type AuthMode = "login" | "register" | "forgot" | "reset";

type AuthPageProps = {
  csrfToken: string;
  resetTokenHash: string;
  resetAccessToken: string;
  resetRefreshToken: string;
  initialError?: string;
  onAuthenticated: (user: AuthUser, csrfToken: string) => Promise<void>;
  onCsrfToken: (token: string) => void;
};

function PasswordInput({
  label,
  name,
  value,
  onChange,
  autoComplete,
  minLength,
}: {
  label: string;
  name: string;
  value: string;
  onChange: (value: string) => void;
  autoComplete: string;
  minLength?: number;
}) {
  const [visible, setVisible] = useState(false);
  return (
    <label className="auth-field">
      <span>{label}</span>
      <span className="auth-password-wrap">
        <input
          required
          name={name}
          type={visible ? "text" : "password"}
          minLength={minLength}
          maxLength={72}
          value={value}
          onChange={(event) => onChange(event.target.value)}
          autoComplete={autoComplete}
        />
        <button type="button" className="auth-password-toggle" onClick={() => setVisible((current) => !current)} aria-label={visible ? "Hide password" : "Show password"}>
          {visible ? <EyeOff size={16} /> : <Eye size={16} />}
        </button>
      </span>
    </label>
  );
}

export default function AuthPage({ csrfToken, resetTokenHash, resetAccessToken, resetRefreshToken, initialError = "", onAuthenticated, onCsrfToken }: AuthPageProps) {
  const hasResetCredential = Boolean(resetTokenHash || (resetAccessToken && resetRefreshToken));
  const [mode, setMode] = useState<AuthMode>(hasResetCredential ? "reset" : "login");
  const [fullName, setFullName] = useState("");
  const [username, setUsername] = useState("");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [rememberMe, setRememberMe] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(initialError);
  const [notice, setNotice] = useState("");

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError("");
    setNotice("");
    if (csrfToken) setCsrfToken(csrfToken);

    if ((mode === "register" || mode === "reset") && password !== confirmPassword) {
      setError("Passwords do not match.");
      return;
    }

    setBusy(true);
    try {
      let result: AuthResponse;
      if (mode === "register") {
        result = await apiRequest<AuthResponse>("/api/auth/register.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ fullName, username, email, password, confirmPassword }),
        });
        onCsrfToken(result.csrfToken);
        setCsrfToken(result.csrfToken);
        if (result.authenticated && result.user) {
          await onAuthenticated(result.user, result.csrfToken);
        } else {
          setNotice("Your account is ready. Check your email to confirm it, then sign in.");
          setMode("login");
          setPassword("");
          setConfirmPassword("");
        }
      } else if (mode === "login") {
        result = await apiRequest<AuthResponse>("/api/auth/login.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ email, password, rememberMe }),
        });
        onCsrfToken(result.csrfToken);
        setCsrfToken(result.csrfToken);
        if (!result.user) throw new Error("Could not load your account.");
        await onAuthenticated(result.user, result.csrfToken);
      } else if (mode === "forgot") {
        const response = await apiRequest<{ message: string }>("/api/auth/forgot-password.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ email }),
        });
        setNotice(response.message);
      } else {
        result = await apiRequest<AuthResponse>("/api/auth/reset-password.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ tokenHash: resetTokenHash, accessToken: resetAccessToken, refreshToken: resetRefreshToken, password, confirmPassword }),
        });
        onCsrfToken(result.csrfToken);
        setCsrfToken(result.csrfToken);
        if (!result.user) throw new Error("Could not load your account.");
        window.history.replaceState({}, "", window.location.pathname);
        await onAuthenticated(result.user, result.csrfToken);
      }
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "The request could not be completed.");
    } finally {
      setBusy(false);
    }
  }

  function changeMode(next: AuthMode) {
    setMode(next);
    setError("");
    setNotice("");
    setPassword("");
    setConfirmPassword("");
  }

  const title = mode === "register"
    ? "Create your account"
    : mode === "forgot"
      ? "Reset your password"
      : mode === "reset"
        ? "Choose a new password"
        : "Welcome back";

  return (
    <main className="auth-page">
      <section className="auth-card" aria-labelledby="auth-title">
        <div className="auth-showcase">
          <div className="auth-brand">
            <span className="brand-mark"><Code2 size={20} /></span>
            <span className="brand-home-copy"><span className="brand-name">codequest<span>ai</span></span><small>DEVELOPER TRAINING</small></span>
          </div>
          <div className="auth-showcase-copy">
            <span className="eyebrow"><Sparkles size={13} /> YOUR NEXT LEVEL STARTS HERE</span>
            <h2>Practice that turns into progress.</h2>
            <p>Your challenges, XP, and learning streak follow you wherever you sign in.</p>
            <div className="auth-proof"><CheckCircle2 size={15} /> Progress saved securely to your account</div>
          </div>
          <div className="auth-code-card"><span><i /> challenge.py</span><code>solve(challenge)<br /><b>+ earn experience</b></code></div>
        </div>
        <div className="auth-form-panel">
          <div className="auth-heading">
            {mode === "reset" && <button className="auth-back" type="button" onClick={() => changeMode("login")}><ArrowLeft size={14} /> Back to sign in</button>}
            <span className="eyebrow">{mode === "register" ? "START YOUR JOURNEY" : mode === "forgot" || mode === "reset" ? "ACCOUNT RECOVERY" : "CODEQUEST AI"}</span>
            <h1 id="auth-title">{title}</h1>
            <p>{mode === "register"
              ? "Build your coding habit with a personal progress profile."
              : mode === "forgot"
                ? "Enter the email linked to your account and we'll send a recovery link."
                : mode === "reset"
                  ? "Use a strong password you haven't used here before."
                  : "Sign in to pick up where you left off."}</p>
          </div>
          {error && <div className="auth-alert auth-error" role="alert">{error}</div>}
          {notice && <div className="auth-alert auth-success" role="status">{notice}</div>}
          {mode === "reset" && !hasResetCredential && <div className="auth-alert auth-error" role="alert">This reset link is invalid or expired. Request a new one below.</div>}
          <form className="auth-form" onSubmit={submit}>
            {mode === "register" && <>
              <label className="auth-field"><span>Full name</span><input required maxLength={120} value={fullName} onChange={(event) => setFullName(event.target.value)} autoComplete="name" /></label>
              <label className="auth-field"><span>Username</span><input required minLength={3} maxLength={30} pattern="[A-Za-z0-9_]+" value={username} onChange={(event) => setUsername(event.target.value)} autoComplete="username" /><small>3–30 letters, numbers, or underscores</small></label>
            </>}
            {(mode === "login" || mode === "register" || mode === "forgot") && (
              <label className="auth-field"><span>Email address</span><input required type="email" maxLength={254} value={email} onChange={(event) => setEmail(event.target.value)} autoComplete="email" /></label>
            )}
            {(mode === "login" || mode === "register" || mode === "reset") && (
              <PasswordInput
                label={mode === "reset" ? "New password" : "Password"}
                name="password"
                value={password}
                onChange={setPassword}
                autoComplete={mode === "login" ? "current-password" : "new-password"}
                minLength={mode === "login" ? undefined : 12}
              />
            )}
            {(mode === "register" || mode === "reset") && <>
              <PasswordInput label="Confirm password" name="confirm-password" value={confirmPassword} onChange={setConfirmPassword} autoComplete="new-password" minLength={12} />
              <small className="auth-password-hint">Use 12–72 characters.</small>
            </>}
            {mode === "login" && <div className="auth-options">
              <label className="auth-checkbox"><input type="checkbox" checked={rememberMe} onChange={(event) => setRememberMe(event.target.checked)} /><span>Remember me</span></label>
              <button type="button" className="auth-link" onClick={() => changeMode("forgot")}>Forgot password?</button>
            </div>}
            <button className="button button-primary auth-submit" type="submit" disabled={busy || (mode === "reset" && !hasResetCredential)}>
              {busy ? <LoaderCircle className="spin" size={16} /> : mode === "forgot" ? <LockKeyhole size={15} /> : null}
              {busy ? "Please wait..." : mode === "login" ? "Sign in" : mode === "register" ? "Create account" : mode === "forgot" ? "Send reset link" : "Update password"}
              {!busy && mode !== "forgot" && <ArrowRight size={15} />}
            </button>
          </form>
          <div className="auth-switch">
            {mode === "login" ? <>New to CodeQuest? <button onClick={() => changeMode("register")}>Create an account</button></>
              : mode === "register" ? <>Already have an account? <button onClick={() => changeMode("login")}>Sign in</button></>
                : mode === "forgot" || mode === "reset" ? <button onClick={() => changeMode("login")}>Back to sign in</button>
                  : null}
          </div>
        </div>
      </section>
    </main>
  );
}
