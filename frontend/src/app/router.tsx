import type { ComponentType } from 'react';
import { createBrowserRouter, Navigate, RouterProvider, type RouteObject } from 'react-router';
import { AppShell } from './layout/AppShell';
import { GuestOnly } from './routes/GuestOnly';
import { NotFoundPage } from './routes/NotFoundPage';
import { RequireAuth } from './routes/RequireAuth';
import { RequireRole } from './routes/RequireRole';

/** Loads a page module only when its route is first visited (smaller first download). */
const page = <K extends string>(load: () => Promise<Record<K, ComponentType>>, name: K) => ({
  lazy: async () => ({ Component: (await load())[name] }),
});

/**
 * Every route lives under /app (PHP serves the build there; Vite dev too).
 * Paths below are relative to that basename: '/login' is /app/login.
 */
export const routes: RouteObject[] = [
  // Signed-out screens (spec 5.2). Emailed links work signed in or out.
  {
    element: <GuestOnly />,
    children: [
      { path: 'login', ...page(() => import('@/features/auth/pages/LoginPage'), 'LoginPage') },
      {
        path: 'register',
        ...page(() => import('@/features/auth/pages/RegisterPage'), 'RegisterPage'),
      },
      {
        path: 'forgot-password',
        ...page(() => import('@/features/auth/pages/ForgotPasswordPage'), 'ForgotPasswordPage'),
      },
    ],
  },
  {
    path: 'verify-email',
    ...page(() => import('@/features/auth/pages/VerifyEmailPage'), 'VerifyEmailPage'),
  },
  {
    path: 'reset-password',
    ...page(() => import('@/features/auth/pages/ResetPasswordPage'), 'ResetPasswordPage'),
  },
  { path: 'logout', ...page(() => import('@/features/auth/pages/LogoutPage'), 'LogoutPage') },
  {
    path: 'accept-invite',
    ...page(() => import('@/features/auth/pages/AcceptInvitePage'), 'AcceptInvitePage'),
  },

  // Signed in.
  {
    element: <RequireAuth />,
    children: [
      {
        path: 'complete-profile',
        ...page(() => import('@/features/auth/pages/CompleteProfilePage'), 'CompleteProfilePage'),
      },
      {
        element: <AppShell />,
        children: [
          {
            index: true,
            ...page(() => import('@/features/overview/OverviewPage'), 'OverviewPage'),
          },
          {
            path: 'projects',
            ...page(() => import('@/features/projects/ProjectsPage'), 'ProjectsPage'),
          },
          {
            // The project workspace: one URL per tab (spec 5.3).
            path: 'projects/:projectId',
            ...page(
              () => import('@/features/projects/workspace/ProjectWorkspace'),
              'ProjectWorkspace',
            ),
            children: [
              { index: true, element: <Navigate to="sources" replace /> },
              {
                path: 'sources',
                ...page(() => import('@/features/sources/SourcesTab'), 'SourcesTab'),
              },
              {
                path: 'search',
                ...page(() => import('@/features/research/SearchTab'), 'SearchTab'),
              },
              {
                path: 'themes',
                ...page(() => import('@/features/research/ThemesTab'), 'ThemesTab'),
              },
              {
                path: 'methods',
                ...page(() => import('@/features/research/MethodsTab'), 'MethodsTab'),
              },
              {
                path: 'synthesis',
                ...page(() => import('@/features/research/SynthesisTab'), 'SynthesisTab'),
              },
              {
                path: 'find',
                ...page(() => import('@/features/discover/FindSourcesTab'), 'FindSourcesTab'),
              },
              {
                path: 'citations',
                ...page(() => import('@/features/research/CitationsTab'), 'CitationsTab'),
              },
              {
                path: 'export',
                ...page(() => import('@/features/export/ExportTab'), 'ExportTab'),
              },
              {
                path: 'sharing',
                ...page(() => import('@/features/sharing/SharingTab'), 'SharingTab'),
              },
              // R5 replaces this with the real tab.
              ...['gaps'].map((tab) => ({
                path: tab,
                ...page(
                  () => import('@/features/projects/workspace/ComingSoonTab'),
                  'ComingSoonTab',
                ),
              })),
              { path: '*', element: <Navigate to="sources" replace /> },
            ],
          },
          // R2-R5 replace these placeholders with the real screens.
          {
            path: 'find-sources',
            ...page(() => import('@/features/discover/FindSourcesPage'), 'FindSourcesPage'),
          },
          {
            path: 'shared',
            ...page(() => import('@/features/sharing/SharedPage'), 'SharedPage'),
          },
          {
            // The link in a project invitation email (F18).
            path: 'invitations/accept',
            ...page(
              () => import('@/features/sharing/AcceptInvitationPage'),
              'AcceptInvitationPage',
            ),
          },
          {
            path: 'notifications',
            ...page(
              () => import('@/features/notifications/NotificationsPage'),
              'NotificationsPage',
            ),
          },
          {
            // Settings (spec 5.4): one URL per section.
            path: 'settings',
            ...page(() => import('@/features/settings/SettingsLayout'), 'SettingsLayout'),
            children: [
              { index: true, element: <Navigate to="profile" replace /> },
              {
                path: 'profile',
                ...page(() => import('@/features/settings/ProfilePage'), 'ProfilePage'),
              },
              {
                path: 'security',
                ...page(() => import('@/features/settings/SecurityPage'), 'SecurityPage'),
              },
              {
                path: 'preferences',
                ...page(() => import('@/features/settings/PreferencesPage'), 'PreferencesPage'),
              },
              {
                path: 'notifications',
                ...page(() => import('@/features/settings/NotificationsPage'), 'NotificationsPage'),
              },
              { path: 'data', ...page(() => import('@/features/settings/DataPage'), 'DataPage') },
              { path: '*', element: <Navigate to="profile" replace /> },
            ],
          },
          {
            // Admin console (spec 5.4, F12): users, stats, audit log.
            path: 'admin',
            element: <RequireRole roles={['admin', 'super_admin']} />,
            children: [
              {
                ...page(() => import('@/features/admin/AdminLayout'), 'AdminLayout'),
                children: [
                  { index: true, element: <Navigate to="users" replace /> },
                  {
                    path: 'users',
                    ...page(
                      () => import('@/features/admin/users/AdminUsersPage'),
                      'AdminUsersPage',
                    ),
                  },
                  {
                    path: 'users/:userId',
                    ...page(
                      () => import('@/features/admin/users/AdminUserDetailPage'),
                      'AdminUserDetailPage',
                    ),
                  },
                  {
                    path: 'admins',
                    element: <RequireRole roles={['super_admin']} />,
                    children: [
                      {
                        index: true,
                        ...page(() => import('@/features/admin/admins/AdminsPage'), 'AdminsPage'),
                      },
                    ],
                  },
                  {
                    path: 'settings',
                    element: <RequireRole roles={['super_admin']} />,
                    children: [
                      {
                        index: true,
                        ...page(
                          () => import('@/features/admin/settings/AdminSettingsPage'),
                          'AdminSettingsPage',
                        ),
                      },
                    ],
                  },
                  {
                    path: 'stats',
                    ...page(
                      () => import('@/features/admin/stats/AdminStatsPage'),
                      'AdminStatsPage',
                    ),
                  },
                  {
                    path: 'audit-log',
                    ...page(() => import('@/features/admin/audit/AuditLogPage'), 'AuditLogPage'),
                  },
                  { path: '*', element: <Navigate to="users" replace /> },
                ],
              },
            ],
          },
        ],
      },
    ],
  },

  { path: '*', element: <NotFoundPage /> },
];

const router = createBrowserRouter(routes, { basename: '/app' });

export function AppRouter() {
  return <RouterProvider router={router} />;
}
