import { useEffect, useState } from "react";
import { useSearchParams } from "react-router-dom";
import { api, errorText } from "../csrf";

// What each role's queue holds, and what "approve" means for it
const STEPS = {
  dean: { queue: "Pending requests", approve: "Recommend" },
  president: { queue: "Recommended by the Dean", approve: "Approve" },
  registrar: { queue: "Approved by the President", approve: "Record as enrolled" },
  admin: { queue: "Approved by the President", approve: "Record as enrolled" },
};

// APPROVALS: dean -> president -> registrar. Each role only sees its own step.
// One row = one student's request for one term; it is approved or rejected as a whole.
export default function Approvals() {
  // /approvals (list), /approvals?edit=ID (decision form)
  const [params, setParams] = useSearchParams();
  const editId = Number(params.get("edit")) || null;

  const user = JSON.parse(localStorage.getItem("user") || "{}");
  const step = STEPS[user.role] || STEPS.registrar;

  const [queue, setQueue] = useState([]);
  const [remarks, setRemarks] = useState("");
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  async function load() {
    try {
      setQueue((await api("/approvals")) || []);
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

  function open(row) {
    clearNotices();
    setRemarks("");
    setParams({ edit: row.id });
  }

  function back() {
    clearNotices();
    setParams({});
  }

  // Approve or reject (a rejection needs a remark)
  async function decide(action) {
    if (action === "reject" && !window.confirm("Reject this whole request?")) return;
    clearNotices();
    setBusy(true);
    try {
      await api("/approvals/" + editId, { method: "PATCH", body: { action, remarks } });
      setMessage(action === "approve" ? "Request approved." : "Request rejected.");
      await load();
      setParams({}); // back to the list
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  }

  const current = editId ? queue.find((r) => r.id === editId) : null;

  // ---------- Page 2: the decision form ----------
  if (editId) {
    if (loading) return <p>Loading...</p>;
    if (!current) {
      return (
        <div>
          <div className="alert">This request is not in your queue.</div>
          <button className="light" onClick={back}>
            Back to Approvals
          </button>
        </div>
      );
    }

    const s = current.student;
    return (
      <div>
        <div className="page-head">
          <h1>Decide on a request</h1>
          <button className="light" onClick={back}>
            Back to Approvals
          </button>
        </div>

        {error && <div className="alert">{error}</div>}

        <section className="dash-panel">
          <dl className="info-list">
            <div>
              <dt>Student</dt>
              <dd>
                {s.student_number} - {s.last_name}, {s.first_name} ({s.program?.code} {s.year_level})
              </dd>
            </div>
            <div>
              <dt>Term</dt>
              <dd>{current.term}</dd>
            </div>
            <div>
              <dt>Units</dt>
              <dd>
                {current.total_units} of {s.max_units} maximum
              </dd>
            </div>
            {current.dean && (
              <div>
                <dt>Recommended by</dt>
                <dd>{current.dean.name}</dd>
              </div>
            )}
            {current.president && (
              <div>
                <dt>Approved by</dt>
                <dd>{current.president.name}</dd>
              </div>
            )}
            <div>
              <dt>Remarks so far</dt>
              <dd>{current.remarks || "-"}</dd>
            </div>
          </dl>
        </section>

        <div className="table-wrap" style={{ marginTop: 18 }}>
          <table>
            <thead>
              <tr>
                <th>Subject</th>
                <th>Units</th>
                <th>Section</th>
                <th>Schedule</th>
                <th>Faculty</th>
              </tr>
            </thead>
            <tbody>
              {current.enrollments.map((e) => (
                <tr key={e.id}>
                  <td>
                    {e.class_section.subject.code} - {e.class_section.subject.title}
                  </td>
                  <td>{e.class_section.subject.units}</td>
                  <td>{e.class_section.section_name}</td>
                  <td>{e.class_section.schedule}</td>
                  <td>{e.class_section.faculty?.name}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        <form className="form-panel" style={{ marginTop: 18 }} onSubmit={(e) => e.preventDefault()}>
          <div className="field">
            <label>Remarks (required when rejecting)</label>
            <textarea value={remarks} onChange={(e) => setRemarks(e.target.value)} rows={3} maxLength={500} />
          </div>

          <div className="actions">
            <button type="button" disabled={busy} onClick={() => decide("approve")}>
              {step.approve}
            </button>
            <button type="button" className="danger" disabled={busy} onClick={() => decide("reject")}>
              Reject
            </button>
            <button type="button" className="light" onClick={back}>
              Cancel
            </button>
          </div>
        </form>
      </div>
    );
  }

  // ---------- Page 1: the list ----------
  return (
    <div>
      <div className="page-head">
        <h1>Approvals</h1>
      </div>
      <p className="muted">{step.queue}</p>

      {message && <div className="success">{message}</div>}
      {error && <div className="alert">{error}</div>}

      {loading ? (
        <p>Loading...</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Student</th>
                <th>Program</th>
                <th>Term</th>
                <th>Subjects</th>
                <th>Units</th>
                <th>Remarks</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              {queue.length === 0 && (
                <tr>
                  <td colSpan="7">Nothing is waiting for you.</td>
                </tr>
              )}
              {queue.map((row) => (
                <tr key={row.id}>
                  <td>
                    {row.student.student_number} - {row.student.last_name}
                  </td>
                  <td>
                    {row.student.program?.code} {row.student.year_level}
                  </td>
                  <td>{row.term}</td>
                  <td>{row.enrollments.map((e) => e.class_section.subject.code).join(", ")}</td>
                  <td>{row.total_units}</td>
                  <td>{row.remarks || "-"}</td>
                  <td>
                    <button className="small light" onClick={() => open(row)}>
                      Open
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}