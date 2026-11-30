import { useEffect, useState } from "react";
import { useSearchParams } from "react-router-dom";
import { api, errorText } from "../csrf";

// Status text and badge color for each step of the approval flow
const LABEL = {
  pending: "Pending",
  dean_recommended: "Dean recommended",
  approved: "Approved",
  enrolled: "Enrolled",
  rejected: "Rejected",
  dropped: "Dropped",
};
const TONE = { enrolled: "good", rejected: "warn", dropped: "warn" };

// MY ENROLLMENT (student, 2nd semester onward)
// Flow: pending -> dean_recommended -> approved -> enrolled (or rejected with a remark)
export default function SelfEnrollment() {
  // /my-enrollment (list), /my-enrollment?new=1 (request form)
  const [params, setParams] = useSearchParams();
  const showForm = params.get("new") === "1";

  const [requests, setRequests] = useState([]);
  const [sections, setSections] = useState([]);
  const [sectionId, setSectionId] = useState("");
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  async function load() {
    try {
      const [r, s] = await Promise.all([api("/self-enrollments"), api("/self-enrollments/sections")]);
      setRequests(r || []);
      setSections(s || []);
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
    setSectionId("");
    setParams({ new: 1 });
  }

  function back() {
    clearNotices();
    setParams({});
  }

  // Send a request (status pending)
  async function submit(e) {
    e.preventDefault();
    clearNotices();
    setBusy(true);
    try {
      await api("/self-enrollments", { method: "POST", body: { class_section_id: sectionId } });
      setMessage("Request sent. Wait for the dean.");
      await load();
      setParams({}); // back to the list
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  }

  // Send a rejected request again
  async function resubmit(row) {
    if (!window.confirm("Send this request again?")) return;
    clearNotices();
    try {
      await api("/self-enrollments/" + row.id + "/resubmit", { method: "PATCH" });
      setMessage("Request sent again.");
      await load();
    } catch (err) {
      setError(errorText(err));
    }
  }

  // ---------- Page 2: the request form ----------
  if (showForm) {
    return (
      <div>
        <div className="page-head">
          <h1>Request a subject</h1>
          <button className="light" onClick={back}>
            Back to My Enrollment
          </button>
        </div>

        {error && <div className="alert">{error}</div>}

        <form className="form-panel" onSubmit={submit}>
          <div className="field">
            <label>Class section</label>
            <select value={sectionId} onChange={(e) => setSectionId(e.target.value)} required>
              <option value="">Choose a class section</option>
              {sections.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.subject.code}-{c.section_name} {c.subject.title} ({c.school_year} {c.semester}) {c.schedule}
                </option>
              ))}
            </select>
          </div>

          <div className="actions">
            <button type="submit" disabled={busy}>
              {busy ? "Sending..." : "Send request"}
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
        <h1>My Enrollment</h1>
        <button onClick={openForm}>Request a subject</button>
      </div>

      <p className="muted">
        Your request goes to the Dean, then the President, then the Registrar. Only "Enrolled" subjects are
        official and appear in My Subjects.
      </p>

      {message && <div className="success">{message}</div>}
      {error && <div className="alert">{error}</div>}

      {loading ? (
        <p>Loading...</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Subject</th>
                <th>Section</th>
                <th>Term</th>
                <th>Schedule</th>
                <th>Faculty</th>
                <th>Status</th>
                <th>Remarks</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              {requests.length === 0 && (
                <tr>
                  <td colSpan="8">You have no requests yet.</td>
                </tr>
              )}
              {requests.map((row) => (
                <tr key={row.id}>
                  <td>
                    {row.class_section.subject.code} - {row.class_section.subject.title}
                  </td>
                  <td>{row.class_section.section_name}</td>
                  <td>
                    {row.class_section.school_year} {row.class_section.semester}
                  </td>
                  <td>{row.class_section.schedule}</td>
                  <td>{row.class_section.faculty.name}</td>
                  <td>
                    <span className={"badge" + (TONE[row.status] ? " " + TONE[row.status] : "")}>
                      {LABEL[row.status] || row.status}
                    </span>
                  </td>
                  {/* React escapes text, so a remark cannot run a script (XSS protection) */}
                  <td>{row.remarks || "-"}</td>
                  <td>
                    {row.status === "rejected" ? (
                      <button className="small light" onClick={() => resubmit(row)}>
                        Resubmit
                      </button>
                    ) : (
                      "-"
                    )}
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