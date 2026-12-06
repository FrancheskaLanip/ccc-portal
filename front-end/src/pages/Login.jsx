import { api, ensureCsrf, xsrfHeaders } from "../csrf";
import { useEffect, useState } from "react";
import { Link, useNavigate } from "react-router-dom";

// ONE login page for every role. After login, the server says where to go ("home"):
// each role opens its own dashboard (the same rule as the Blade version, from LoginGate on the server).
export default function Login() {
  const navigate = useNavigate();

  const [login, setLogin] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState("");

  // Already logged in? Go straight to your own dashboard instead of showing the form.
  useEffect(() => {
    api("/me")
      .then((me) => {
        if (me && me.home) {
          localStorage.setItem("token", "session");
          localStorage.setItem("user", JSON.stringify(me));
          navigate(me.home, { replace: true });
        }
      })
      .catch(() => {});
  }, [navigate]);

  async function handleSubmit(e) {
    e.preventDefault();
    setError("");

    try {
      await ensureCsrf();
      const res = await fetch("/api/login", {
        method: "POST",
        credentials: "same-origin",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
          ...xsrfHeaders(),
        },
        body: JSON.stringify({ login, password }),
      });
      const data = await res.json();

      if (!res.ok) {
        // Wrong student number, email or password: always the same message from the server
        setError(data.errors?.login?.[0] || data.message || "Login failed.");
        return;
      }

      localStorage.setItem("token", "session");
      localStorage.setItem("user", JSON.stringify(data));
      navigate(data.home, { replace: true }); // the user's own dashboard, e.g. /student/dashboard
    } catch (err) {
      setError("Cannot reach the server. Make sure Laravel is running.");
    }
  }

  return (
    <div className="auth-wrap">
      <div className="auth-card">
        <div className="auth-side">
          <img src="/logo.png" alt="Calauan Community College logo" className="login-logo" />
          <h2>Calauan Community College</h2>
          <p>
            Student Information and Campus Services Portal. Sign in to
            continue to your account.
          </p>
        </div>

        <form className="auth-form" onSubmit={handleSubmit}>
          <h1>Login</h1>
          <p className="sub">Enter your credentials below.</p>

          {error && <div className="alert">{error}</div>}

          <div className="field">
            <label>Student number or email</label>
            <input
              value={login}
              onChange={(e) => setLogin(e.target.value)}
              placeholder="CCC-2026-0001 or name@email.com"
            />
          </div>

          <div className="field">
            <label>Password</label>
            <input
              type="password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              placeholder="Your password"
            />
          </div>

          <button type="submit">Login</button>
          <Link to="/forgot-password" className="back-link">Forgot password?</Link>
        </form>
      </div>
    </div>
  );
}