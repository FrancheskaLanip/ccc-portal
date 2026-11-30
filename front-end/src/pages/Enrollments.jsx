import { useEffect, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { api, errorText } from "../csrf";

// The term of a class section, e.g. "2026-2027|2nd"
const termOf = (c) => c.school_year + "|" + c.semester;

// ENROLLMENTS (registrar): enroll one student in several subjects of ONE term at once
// (official right away), and drop or re-enroll a subject.
export default function Enrollments() {
  // /enrollments (list), /enrollments?new=1 (enroll form)
  const [params, setParams] = useSearchParams();
  const showForm = params.get("new") === "1";

  const [enrollments, setEnrollments] = useState([]);
  const [students, setStudents] = useState([]);
  const [sections, setSections] = useState([]);
  const [form, setForm] = useState({ student_id: "", term: "", class_section_ids: [] });
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  async function load() {
    try {
      const [e, s, c] = await Promise.all([api("/enrollments"), api("/students"), api("/class-sections")]);
      setEnrollments(e || []);
      setStudents(s || []);
      setSections(c || []);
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
    setForm({ student_id: "", term: "", class_section_ids: [] });
    setParams({ new: 1 });
  }

  function back() {
    clearNotices();
    setParams({});
  }

  function change(e) {
    setForm({ ...form, [e.target.name]: e.target.value });
  }

  // Changing the term clears the ticked subjects (they must all be in one term)
  function changeTerm(e) {
    setForm({ ...form, term: e.target.value, class_section_ids: [] });
  }

  function toggle(id) {
    const ids = form.class_section_ids.includes(id)
      ? form.class_section_ids.filter((x) => x !== id)
      : [...form.class_section_ids, id];
    setForm({ ...form, class_section_ids: ids });
  }

  // Enroll a student in the ticked subjects
  async function enroll(e) {
    e.preventDefault();
    clearNotices();
    setBusy(true);

    try {
      await api("/enrollments", {
        method: "POST",
        body: { student_id: form.student_id, class_section_ids: form.class_section_ids },
      });
      setMessage("Student enrolled.");
      await load();
      setParams({}); // back to the list
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  }

  // Drop a student, or re-enroll a dropped one
  async function setStatus(en, status) {
    if (!window.confirm("Are you sure?")) return;
    clearNotices();
    try {
      await api("/enrollments/" + en.id, { method: "PUT", body: { status } });
      setMessage(status === "dropped" ? "Subject dropped." : "Subject re-enrolled.");
      await load();
    } catch (err) {
      setError(errorText(err));
    }
  }

  // ---------- Page 2: the enroll form ----------
  if (showForm) {
    const terms = [...new Set(sections.map(termOf))];
    const termSections = sections.filter((c) => termOf(c) === form.term);
    const student = students.find((s) => String(s.id) === String(form.student_id));
    const units = termSections
      .filter((c) => form.class_section_ids.includes(c.id))
      .reduce((sum, c) => sum + (c.subject?.units || 0), 0);

    return (
      <div>
        <div className="page-head">
          <h1>Enroll a student</h1>
          <button className="light" onClick={back}>
            Back to Enrollments
          </button>
        </div>

        {error && <div className="alert">{error}</div>}

        <form className="form-panel" onSubmit={enroll}>
          <div className="field">
            <label>Student</label>
            <select name="student_id" value={form.student_id} onChange={change} required>
              <option value="">Choose a student</option>
              {students.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.student_number} - {s.last_name}, {s.first_name}
                </option>
              ))}
            </select>
          </div>

          <div className="field">
            <label>Term</label>
            <select name="term" value={form.term} onChange={changeTerm} required>
              <option value="">Choose a term</option>
              {terms.map((t) => (
                <option key={t} value={t}>
                  {t.replace("|", " ")}
                </option>
              ))}
            </select>
          </div>

          {form.term && (
            <div className="field">
              <label>
                Subjects ({units}
                {student ? " / " + student.max_units : ""} units)
              </label>
              {termSections.map((c) => (
                <label key={c.id} style={{ display: "block", fontWeight: "normal" }}>
                  <input
                    type="checkbox"
                    checked={form.class_section_ids.includes(c.id)}
                    onChange={() => toggle(c.id)}
                  />{" "}
                  {c.subject.code}-{c.section_name} {c.subject.title} ({c.subject.units} units) {c.schedule}{" "}
                  {c.enrolled_count}/{c.max_students} seats
                </label>
              ))}
            </div>
          )}

          <div className="actions">
            <button type="submit" disabled={busy || form.class_section_ids.length === 0}>
              {busy ? "Enrolling..." : "Enroll"}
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
        <h1>Enrollments</h1>
        <button onClick={openForm}>Enroll a student</button>
      </div>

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
                <th>Subject</th>
                <th>Section</th>
                <th>Term</th>
                <th>Schedule</th>
                <th>Faculty</th>
                <th>Status</th>
                <th>Grade</th>
                <th>Remarks</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              {enrollments.length === 0 && (
                <tr>
                  <td colSpan="10">No enrollments yet.</td>
                </tr>
              )}
              {enrollments.map((en) => (
                <tr key={en.id}>
                  <td>
                    {en.student.student_number} - {en.student.last_name}
                  </td>
                  <td>{en.class_section.subject.code}</td>
                  <td>{en.class_section.section_name}</td>
                  <td>
                    {en.class_section.school_year} {en.class_section.semester}
                  </td>
                  <td>{en.class_section.schedule}</td>
                  <td>{en.class_section.faculty.name}</td>
                  <td>
                    <span className={"badge " + (en.status === "enrolled" ? "good" : "warn")}>{en.status}</span>
                  </td>
                  <td>{en.grade?.grade ?? "-"}</td>
                  <td>{en.grade?.remarks ?? "-"}</td>
                  <td>
                    {en.status === "enrolled" && (
                      <button className="small danger" onClick={() => setStatus(en, "dropped")}>
                        Drop
                      </button>
                    )}
                    {en.status === "dropped" && (
                      <button className="small light" onClick={() => setStatus(en, "enrolled")}>
                        Re-enroll
                      </button>
                    )}
                    {/* Part of a student's term request: it is handled on the Approvals page */}
                    {en.status === "pending" && <Link to="/approvals">Approvals</Link>}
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