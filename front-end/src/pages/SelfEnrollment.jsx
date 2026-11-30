import { useEffect, useState } from "react";
import { useSearchParams } from "react-router-dom";
import { api, errorText } from "../csrf";

// Status badge color for each step of the approval flow
const TONE = { enrolled: "good", rejected: "warn" };

// "2026-12-20" -> "December 20, 2026"
const longDate = (d) =>
  new Date(d.slice(0, 10) + "T00:00:00").toLocaleDateString("en-US", {
    month: "long",
    day: "numeric",
    year: "numeric",
  });

// The message shown when no enrollment period is open
const closedText = (next) =>
  "Enrollment is not yet open." + (next ? ` Enrollment for ${next.term} opens on ${longDate(next.opens_on)}.` : "");

// MY ENROLLMENT (student, 2nd semester onward)
// One request = the subjects of ONE term, up to my maximum units, only while that term's enrollment
// period is open (the term is fixed: it is the open one). A sent request cannot be changed.
// Flow: pending -> dean_recommended -> approved -> enrolled (or rejected with a remark)
export default function SelfEnrollment() {
  // /my-enrollment (list), /my-enrollment?new=1 (request form)
  const [params, setParams] = useSearchParams();
  const showForm = params.get("new") === "1";

  const [requests, setRequests] = useState([]);
  const [sections, setSections] = useState([]);
  const [maxUnits, setMaxUnits] = useState(23);
  const [openPeriod, setOpenPeriod] = useState(null);
  const [nextPeriod, setNextPeriod] = useState(null);
  const [chosen, setChosen] = useState([]);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  async function load() {
    try {
      const [r, s] = await Promise.all([api("/self-enrollments"), api("/self-enrollments/sections")]);
      setRequests(r || []);
      setSections(s?.sections || []);
      setMaxUnits(s?.max_units ?? 23);
      setOpenPeriod(s?.open_period || null);
      setNextPeriod(s?.next_period || null);
    } catch (err) {
      setError(errorText(err));
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    load();
  }, []);

  function clearNotices() {
    setMessage("");
    setError("");
  }

  function openForm() {
    clearNotices();
    setChosen([]);
    setParams({ new: 1 });
  }

  function back() {
    clearNotices();
    setParams({});
  }

  function toggle(id) {
    setChosen(chosen.includes(id) ? chosen.filter((x) => x !== id) : [...chosen, id]);
  }

  // Send ONE request with the ticked subjects (status pending)
  async function submit(e) {
    e.preventDefault();
    if (!window.confirm("Send this request? You cannot change it after.")) return;
    clearNotices();
    setBusy(true);
    try {
      await api("/self-enrollments", {
        method: "POST",
        body: { class_section_ids: chosen },
      });
      setMessage("Request sent. Wait for the dean.");
      await load();
      setParams({}); // back to the list
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  }

  // ---------- Page 2: the request form ----------
  if (showForm) {
    const units = sections.filter((c) => chosen.includes(c.id)).reduce((sum, c) => sum + c.subject.units, 0);
    const over = units > maxUnits;

    return (
      <div>
        <div className="page-head">
          <h1>Enroll for {openPeriod ? openPeriod.term : "a term"}</h1>
          <button className="light" onClick={back}>
            Back to My Enrollment
          </button>
        </div>

        {error && <div className="alert">{error}</div>}

        {loading ? (
          <p>Loading...</p>
        ) : !openPeriod ? (
          <div className="alert">{closedText(nextPeriod)}</div>
        ) : sections.length === 0 ? (
          <p className="muted">There are no class sections you can choose for {openPeriod.term}.</p>
        ) : (
          <form className="form-panel" onSubmit={submit}>
            <p className="muted">Enrollment is open until {longDate(openPeriod.closes_on)}.</p>

            <div className="field">
              <label>
                Subjects:{" "}
                <span className={over ? "badge warn" : "badge good"}>
                  {units} / {maxUnits} units
                </span>
              </label>
              {sections.map((c) => (
                <label key={c.id} style={{ display: "block", fontWeight: "normal" }}>
                  <input type="checkbox" checked={chosen.includes(c.id)} onChange={() => toggle(c.id)} />{" "}
                  {c.subject.code}-{c.section_name} {c.subject.title} ({c.subject.units} units) {c.schedule}{" "}
                  {c.faculty?.name}
                </label>
              ))}
              {over && <p className="muted">You are over your maximum. Untick a subject.</p>}
            </div>

            <div className="actions">
              <button type="submit" disabled={busy || chosen.length === 0 || over}>
                {busy ? "Sending..." : "Send request"}
              </button>
              <button type="button" className="light" onClick={back}>
                Cancel
              </button>
            </div>
          </form>
        )}
      </div>
    );
  }

  // ---------- Page 1: the list ----------
  return (
    <div>
      <div className="page-head">
        <h1>My Enrollment</h1>
        {openPeriod && <button onClick={openForm}>Enroll for {openPeriod.term}</button>}
      </div>

      <p className="muted">
        Your request goes to the Dean, then the President, then the Registrar. Only an "Enrolled" request is official
        and appears in My Schedule. Maximum: {maxUnits} units per term.
      </p>

      {!loading &&
        (openPeriod ? (
          <p className="muted">
            Enrollment for {openPeriod.term} is open until {longDate(openPeriod.closes_on)}.
          </p>
        ) : (
          <div className="alert">{closedText(nextPeriod)}</div>
        ))}

      {message && <div className="success">{message}</div>}
      {error && <div className="alert">{error}</div>}

      {loading ? (
        <p>Loading...</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Term</th>
                <th>Subjects</th>
                <th>Units</th>
                <th>Status</th>
                <th>Remarks</th>
              </tr>
            </thead>
            <tbody>
              {requests.length === 0 && (
                <tr>
                  <td colSpan="5">You have no requests yet.</td>
                </tr>
              )}
              {requests.map((r) => (
                <tr key={r.id}>
                  <td>{r.term}</td>
                  <td>
                    {r.enrollments.map((e) => (
                      <div key={e.id}>
                        {e.class_section.subject.code}-{e.class_section.section_name} ({e.class_section.schedule})
                        {e.status === "dropped" && " - dropped"}
                      </div>
                    ))}
                  </td>
                  <td>{r.total_units}</td>
                  <td>
                    <span className={"badge" + (TONE[r.status] ? " " + TONE[r.status] : "")}>{r.status_label}</span>
                  </td>
                  {/* React escapes text, so a remark cannot run a script (XSS protection) */}
                  <td>{r.remarks || "-"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}