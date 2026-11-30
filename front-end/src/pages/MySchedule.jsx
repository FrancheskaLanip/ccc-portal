import { useEffect, useState } from "react";
import { api, errorText } from "../csrf";

// "08:00:00" -> "08:00"
const hhmm = (t) => (t ? t.slice(0, 5) : "");

// MY SCHEDULE (student): where and when my classes are.
// Only official 'enrolled' rows (GET /api/my-schedule, sorted by term, day and time).
export default function MySchedule() {
  const [rows, setRows] = useState([]);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    api("/my-schedule")
      .then((data) => setRows(data || []))
      .catch((err) => setError(errorText(err)))
      .finally(() => setLoading(false));
  }, []);

  return (
    <div>
      <div className="page-head">
        <h1>My Schedule</h1>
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
                <th>Day</th>
                <th>Time</th>
                <th>Subject</th>
                <th>Section</th>
                <th>Room</th>
                <th>Faculty</th>
              </tr>
            </thead>
            <tbody>
              {rows.length === 0 && (
                <tr>
                  <td colSpan="7">You have no official classes yet.</td>
                </tr>
              )}
              {rows.map((en) => {
                const c = en.class_section;
                return (
                  <tr key={en.id}>
                    <td>
                      {c.school_year} {c.semester}
                    </td>
                    <td>{c.day || "TBA"}</td>
                    <td>{c.start_time ? hhmm(c.start_time) + "-" + hhmm(c.end_time) : "TBA"}</td>
                    <td>
                      {c.subject.code} - {c.subject.title}
                    </td>
                    <td>{c.section_name}</td>
                    <td>{c.room || "TBA"}</td>
                    <td>{c.faculty?.name}</td>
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