import { useEffect, useState } from "react";
import { useSearchParams } from "react-router-dom";
import { api, errorText } from "../csrf";

const EMPTY = { school_year: "", semester: "2nd", opens_on: "", closes_on: "" };
const TONE = { Open: "good", Closed: "warn" };

// "2026-12-20T00:00:00.000000Z" -> "2026-12-20" (for the date inputs)
const day = (d) => (d ? d.slice(0, 10) : "");

// "2026-12-20" -> "Dec 20, 2026"
const shortDate = (d) =>
  new Date(day(d) + "T00:00:00").toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" });

// ENROLLMENT PERIODS (registrar/admin): when each term's enrollment opens and closes.
// Students can only send a request while their term's period is open.
export default function EnrollmentPeriods() {
  // /enrollment-periods (list), ?new=1 (add), ?edit=5 (edit)
  const [params, setParams] = useSearchParams();
  const editId = params.get("edit");
  const isNew = params.get("new") === "1";
  const showForm = isNew || Boolean(editId);

  const [periods, setPeriods] = useState([]);
  const [form, setForm] = useState(null);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  async function load() {
    try {
      setPeriods((await api("/enrollment-periods")) || []);
    } catch (err) {
      setError(errorText(err));
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    load();
  }, []);

  // Fill the form when the add or edit page opens
  useEffect(() => {
    if (isNew) {
      setForm({ ...EMPTY });
    } else if (editId) {
      const p = periods.find((x) => String(x.id) === String(editId));
      setForm(
        p
          ? { school_year: p.school_year, semester: p.semester, opens_on: day(p.opens_on), closes_on: day(p.closes_on) }
          : null,
      );
    } else {
      setForm(null);
    }
  }, [isNew, editId, periods]);

  function clearNotices() {
    setMessage("");
    setError("");
  }

  function openAdd() {
    clearNotices();
    setParams({ new: 1 });
  }

  function openEdit(p) {
    clearNotices();
    setParams({ edit: p.id });
  }

  function back() {
    clearNotices();
    setParams({});
  }

  function change(e) {
    setForm({ ...form, [e.target.name]: e.target.value });
  }

  async function save(e) {
    e.preventDefault();
    clearNotices();
    setBusy(true);

    try {
      if (editId) {
        await api("/enrollment-periods/" + editId, { method: "PUT", body: form });
        setMessage("Enrollment period updated.");
      } else {
        await api("/enrollment-periods", { method: "POST", body: form });
        setMessage("Enrollment period added.");
      }
      await load();
      setParams({}); // back to the list
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  }

  async function remove(p) {
    if (!window.confirm("Delete this enrollment period?")) return;
    clearNotices();
    try {
      await api("/enrollment-periods/" + p.id, { method: "DELETE" });
      setMessage("Enrollment period deleted.");
      await load();
    } catch (err) {
      setError(errorText(err));
    }
  }

  // ---------- Page 2: the add / edit form ----------
  if (showForm) {
    return (
      <div>
        <div className="page-head">
          <h1>{editId ? "Edit enrollment period" : "Add enrollment period"}</h1>
          <button className="light" onClick={back}>
            Back to Enrollment Periods
          </button>
        </div>

        {error && <div className="alert">{error}</div>}

        {!form ? (
          <p>{loading ? "Loading..." : "Enrollment period not found."}</p>
        ) : (
          <form className="form-panel" onSubmit={save}>
            <div className="field">
              <label>School year</label>
              <input
                name="school_year"
                value={form.school_year}
                onChange={change}
                placeholder="2026-2027"
                pattern="\d{4}-\d{4}"
                required
              />
            </div>

            <div className="field">
              <label>Semester</label>
              <select name="semester" value={form.semester} onChange={change} required>
                <option value="1st">1st</option>
                <option value="2nd">2nd</option>
                <option value="Summer">Summer</option>
              </select>
            </div>

            <div className="field">
              <label>Opens on</label>
              <input type="date" name="opens_on" value={form.opens_on} onChange={change} required />
            </div>

            <div className="field">
              <label>Closes on</label>
              <input type="date" name="closes_on" value={form.closes_on} onChange={change} required />
            </div>

            <div className="actions">
              <button type="submit" disabled={busy}>
                {busy ? "Saving..." : "Save"}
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
        <h1>Enrollment Periods</h1>
        <button onClick={openAdd}>Add enrollment period</button>
      </div>

      <p className="muted">Students can only enroll between these dates (both days included, Philippine time).</p>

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
                <th>Opens on</th>
                <th>Closes on</th>
                <th>State</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              {periods.length === 0 && (
                <tr>
                  <td colSpan="5">No enrollment periods yet.</td>
                </tr>
              )}
              {periods.map((p) => (
                <tr key={p.id}>
                  <td>{p.term}</td>
                  <td>{shortDate(p.opens_on)}</td>
                  <td>{shortDate(p.closes_on)}</td>
                  <td>
                    <span className={"badge" + (TONE[p.state] ? " " + TONE[p.state] : "")}>{p.state}</span>
                  </td>
                  <td>
                    <div className="row-actions">
                      <button className="small light" onClick={() => openEdit(p)}>
                        Edit
                      </button>
                      <button className="small danger" onClick={() => remove(p)}>
                        Delete
                      </button>
                    </div>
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