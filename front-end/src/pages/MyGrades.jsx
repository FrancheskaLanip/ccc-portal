import { useEffect, useState } from "react";
import { api, errorText } from "../csrf";

// Badge color for the remarks (set by a database trigger: <= 3.00 Passed, > 3.00 Failed)
const TONE = { Passed: "good", Failed: "warn", Dropped: "warn" };

// MY GRADES (student): my grade and remarks per subject.
// Enrolled and dropped rows (GET /api/my-grades, sorted by term and subject).
export default function MyGrades() {
  const [rows, setRows] = useState([]);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    api("/my-grades")
      .then((data) => setRows(data || []))
      .catch((err) => setError(errorText(err)))
      .finally(() => setLoading(false));
  }, []);

  return (
    <div>
      <div className="page-head">
        <h1>My Grades</h1>
      </div>

      {error && <div className="alert">{error}</div>}

      {loading ? (
        <p>Loading...</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Term</th>
                <th>Subject</th>
                <th>Units</th>
                <th>Grade</th>
                <th>Remarks</th>
              </tr>
            </thead>
            <tbody>
              {rows.length === 0 && (
                <tr>
                  <td colSpan="5">You have no grades yet.</td>
                </tr>
              )}
              {rows.map((en) => {
                const c = en.class_section;
                const remarks = en.grade?.remarks;
                return (
                  <tr key={en.id}>
                    <td>
                      {c.school_year} {c.semester}
                    </td>
                    <td>
                      {c.subject.code} - {c.subject.title}
                    </td>
                    <td>{c.subject.units}</td>
                    <td>{en.grade?.grade ?? "-"}</td>
                    <td>
                      {remarks ? (
                        <span className={"badge" + (TONE[remarks] ? " " + TONE[remarks] : "")}>{remarks}</span>
                      ) : (
                        <span className="muted">No grade yet</span>
                      )}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}