import { useEffect, useState } from "react";
import { NavLink, Navigate, Outlet, useLocation, useNavigate } from "react-router-dom";
import { api, xsrfHeaders } from "../csrf";

// Small line icons (no extra package needed)
function Icon({ name }) {
  const paths = {
    dashboard: (
      <>
        <rect x="3" y="3" width="7" height="7" rx="1" />
        <rect x="14" y="3" width="7" height="7" rx="1" />
        <rect x="14" y="14" width="7" height="7" rx="1" />
        <rect x="3" y="14" width="7" height="7" rx="1" />
      </>
    ),
    students: (
      <>
        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
        <circle cx="9" cy="7" r="4" />
        <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
        <path d="M16 3.13a4 4 0 0 1 0 7.75" />
      </>
    ),
    programs: (
      <>
        <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z" />
        <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z" />
      </>
    ),
    users: (
      <>
        <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
        <circle cx="9" cy="7" r="4" />
        <path d="M16 11l2 2 4-4" />
      </>
    ),
    password: (
      <>
        <rect x="3" y="11" width="18" height="11" rx="2" />
        <path d="M7 11V7a5 5 0 0 1 10 0v4" />
      </>
    ),
    subjects: (
      <>
        <path d="M8 6h13" />
        <path d="M8 12h13" />
        <path d="M8 18h13" />
        <path d="M3 6h.01" />
        <path d="M3 12h.01" />
        <path d="M3 18h.01" />
      </>
    ),
    calendar: (
      <>
        <rect x="3" y="4" width="18" height="18" rx="2" />
        <path d="M16 2v4" />
        <path d="M8 2v4" />
        <path d="M3 10h18" />
      </>
    ),
    clipboard: (
      <>
        <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2" />
        <rect x="8" y="2" width="8" height="4" rx="1" />
        <path d="M9 14l2 2 4-4" />
      </>
    ),
    bell: (
      <>
        <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9" />
        <path d="M13.73 21a2 2 0 0 1-3.46 0" />
      </>
    ),
    chevron: <path d="M6 9l6 6 6-6" />,
    menu: (
      <>
        <path d="M3 6h18" />
        <path d="M3 12h18" />
        <path d="M3 18h18" />
      </>
    ),
  };
  return (
    <svg
      viewBox="0 0 24 24"
      width="20"
      height="20"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.8"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      {paths[name]}
    </svg>
  );
}

// The Dashboard link has no fixed "to": each user gets their OWN dashboard (user.home, sent by the server)
const DASH = { label: "Dashboard", icon: "dashboard" };
const STUDENTS = { to: "/students", label: "Students", icon: "students" };
const PROGRAMS = { to: "/programs", label: "Programs", icon: "programs" };
const USERS = { to: "/users", label: "Users", icon: "users" };
const SUBJECTS = { to: "/subjects", label: "Subjects", icon: "subjects" };
const SECTIONS = { to: "/class-sections", label: "Class Sections", icon: "calendar" };
const PERIODS = { to: "/enrollment-periods", label: "Enrollment Periods", icon: "calendar" };
const ENROLLMENTS = { to: "/enrollments", label: "Enrollments", icon: "clipboard" };
const CLASSES = { to: "/my-classes", label: "My Classes", icon: "calendar" };
const MY_SCHEDULE = { to: "/my-schedule", label: "My Schedule", icon: "calendar" };
const MY_GRADES = { to: "/my-grades", label: "My Grades", icon: "subjects" };
const MY_ENROLLMENT = { to: "/my-enrollment", label: "My Enrollment", icon: "clipboard" };
const APPROVALS = { to: "/approvals", label: "Approvals", icon: "clipboard" };
const ANNOUNCEMENTS = { to: "/announcements", label: "Announcements", icon: "bell" };
const PASSWORD = { to: "/password/change", label: "Change password", icon: "password" };

// Groups: one sidebar item that opens to show its pages (routes stay the same)
const SCHEDULING = { label: "Scheduling", icon: "calendar", children: [PROGRAMS, SUBJECTS, SECTIONS] };
const ENROLLMENT = { label: "Enrollment", icon: "clipboard", children: [PERIODS, ENROLLMENTS, APPROVALS] };

// Each role's menu (the Dashboard link is added in front of it, pointing to user.home)
const MENU = {
  student: [MY_SCHEDULE, MY_GRADES, MY_ENROLLMENT, ANNOUNCEMENTS],
  faculty: [CLASSES, ANNOUNCEMENTS],
  dean: [APPROVALS, ANNOUNCEMENTS],
  president: [APPROVALS, ANNOUNCEMENTS],
  registrar: [STUDENTS, SCHEDULING, ENROLLMENT, ANNOUNCEMENTS],
  admin: [STUDENTS, SCHEDULING, ENROLLMENT, USERS, ANNOUNCEMENTS],
};

export default function Layout() {
  const navigate = useNavigate();
  const { pathname } = useLocation();
  const [openGroup, setOpenGroup] = useState(null); // which sidebar group is expanded
  const [open, setOpen] = useState(() => window.innerWidth > 900); // sidebar: open on desktop, closed on phones
  const user = JSON.parse(localStorage.getItem("user") || "null");

  // On small screens, close the sidebar after choosing a page
  useEffect(() => {
    if (window.innerWidth <= 900) setOpen(false);
  }, [pathname]);

  // Make sure the login session on the server is still valid
  useEffect(() => {
    if (!user) return;
    api("/me")
      .then((me) => {
        if (!me || !me.role) {
          // The session on the server has ended: back to the one login page
          localStorage.clear();
          navigate("/login");
        } else {
          localStorage.setItem("user", JSON.stringify(me));
        }
      })
      .catch(() => {});
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Not logged in: go to the one login page
  if (!user) {
    return <Navigate to="/login" replace />;
  }

  // A user saved before this change has no "home" yet: log in again once to get it
  if (!user.home) {
    localStorage.clear();
    return <Navigate to="/login" replace />;
  }

  // Same rule as the back-end: each role can only open its own pages.
  // Any other page (including another role's dashboard) sends the user back to their OWN dashboard.
  const menu = [{ ...DASH, to: user.home }, ...(MENU[user.role] || [])];
  const pages = menu.flatMap((m) => m.children || [m]); // groups -> their pages
  const allowed = [...pages.map((m) => m.to), PASSWORD.to];
  if (!allowed.includes(pathname)) {
    return <Navigate to={user.home} replace />;
  }

  async function logout() {
    try {
      await fetch("/api/logout", {
        method: "POST",
        credentials: "same-origin",
        headers: {
          Accept: "application/json",
          ...xsrfHeaders(),
        },
      });
    } catch (err) {
      // ignore: the local session is cleared below anyway
    }
    localStorage.clear();
    navigate("/login"); // after logout: the one login page
  }

  const link = (item) => (
    <NavLink
      key={item.to}
      to={item.to}
      className={({ isActive }) => "side-link" + (isActive ? " active" : "")}
    >
      <Icon name={item.icon} />
      <span>{item.label}</span>
    </NavLink>
  );

    // A group stays open while you are on one of its pages
  const group = (g) => {
    const active = g.children.some((c) => c.to === pathname);
    const isOpen = active || openGroup === g.label;
    return (
      <div key={g.label} className="side-group">
        <button
          type="button"
          className={"side-link side-toggle" + (active ? " has-active" : "")}
          aria-expanded={isOpen}
          onClick={() => setOpenGroup(openGroup === g.label ? null : g.label)}
        >
          <Icon name={g.icon} />
          <span>{g.label}</span>
          <span className={"chevron" + (isOpen ? " up" : "")}>
            <Icon name="chevron" />
          </span>
        </button>
        {isOpen && <div className="side-sub">{g.children.map(link)}</div>}
      </div>
    );
  };
  return (
    <div className={"shell" + (open ? " nav-open" : "")}>
      <header className="topbar">
        <button className="menu-btn" aria-label="Toggle menu" onClick={() => setOpen((o) => !o)}>
          <Icon name="menu" />
        </button>
        <div className="topbar-brand">
          <img src="/logo.png" alt="" />
          <span>
            CCC <b>Portal</b>
          </span>
        </div>
        <span className="topbar-user">{user.name}</span>
      </header>

      <div className={"scrim" + (open ? " show" : "")} onClick={() => setOpen(false)} />

      <aside className={"sidebar" + (open ? " open" : "")}>
        <nav className="side-nav">
          <p className="side-label">Menu</p>
          {menu.map((m) => (m.children ? group(m) : link(m)))}

          <p className="side-label">Account</p>
          {link(PASSWORD)}
        </nav>

        <div className="side-user">
          <div className="avatar">{(user.name || "?").charAt(0).toUpperCase()}</div>
          <div>
            <strong>{user.name}</strong>
            <small>{user.role}</small>
          </div>
          <button className="side-logout" onClick={logout}>
            Logout
          </button>
        </div>
      </aside>

      <div className="main">
        <main className="container">
          <Outlet />
        </main>
      </div>
    </div>
  );
}