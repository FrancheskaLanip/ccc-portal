import { BrowserRouter, Routes, Route, Navigate } from "react-router-dom";
import Layout from "./components/Layout";
import Login from "./pages/Login";
import ForgotPassword from "./pages/ForgotPassword";
import ResetPassword from "./pages/ResetPassword";
import Dashboard from "./pages/Dashboard";
import Students from "./pages/Students";
import Programs from "./pages/Programs";
import Users from "./pages/Users";
import Subjects from "./pages/Subjects";
import ClassSections from "./pages/ClassSections";
import Enrollments from "./pages/Enrollments";
import Announcements from "./pages/Announcements";
import MyClasses from "./pages/MyClasses";
import ChangePassword from "./pages/ChangePassword";
import SelfEnrollment from "./pages/SelfEnrollment";
import MySchedule from "./pages/MySchedule";
import MyGrades from "./pages/MyGrades";
import Approvals from "./pages/Approvals";
import EnrollmentPeriods from "./pages/EnrollmentPeriods";

export default function App() {
  return (
    <BrowserRouter>
      <Routes>
        {/* The home page goes straight to the ONE login page (the same page for every role) */}
        <Route path="/" element={<Navigate to="/login" replace />} />
        <Route path="/login" element={<Login />} />
        <Route path="/forgot-password" element={<ForgotPassword />} />
        <Route path="/reset-password" element={<ResetPassword />} />

        <Route element={<Layout />}>
          {/* One dashboard URL per role. Layout lets each user open only their OWN one;
              any other dashboard (and the old /dashboard) sends them back to their own. */}
          <Route path="/dashboard" element={<Dashboard />} />
          <Route path="/student/dashboard" element={<Dashboard />} />
          <Route path="/faculty/dashboard" element={<Dashboard />} />
          <Route path="/registrar/dashboard" element={<Dashboard />} />
          <Route path="/dean/dashboard" element={<Dashboard />} />
          <Route path="/president/dashboard" element={<Dashboard />} />
          <Route path="/admin/dashboard" element={<Dashboard />} />
          <Route path="/students" element={<Students />} />
          <Route path="/programs" element={<Programs />} />
          <Route path="/users" element={<Users />} />
          <Route path="/subjects" element={<Subjects />} />
          <Route path="/class-sections" element={<ClassSections />} />
          <Route path="/enrollments" element={<Enrollments />} />
          <Route path="/announcements" element={<Announcements />} />
          <Route path="/my-classes" element={<MyClasses />} />
          <Route path="/my-schedule" element={<MySchedule />} />
          <Route path="/my-grades" element={<MyGrades />} />
          <Route path="/my-enrollment" element={<SelfEnrollment />} />
          <Route path="/approvals" element={<Approvals />} />
          <Route path="/enrollment-periods" element={<EnrollmentPeriods />} />
          <Route path="/password/change" element={<ChangePassword />} />
        </Route>

        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </BrowserRouter>
  );
}