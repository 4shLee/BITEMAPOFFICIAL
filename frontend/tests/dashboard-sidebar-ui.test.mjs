import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const sidebarSource = fs.readFileSync(new URL('../src/app/components/Layout/Sidebar.tsx', import.meta.url), 'utf8');
const dashboardSource = fs.readFileSync(new URL('../src/app/pages/Dashboard.tsx', import.meta.url), 'utf8');
const alertBannerSource = fs.readFileSync(new URL('../src/app/components/ui/AlertBanner.tsx', import.meta.url), 'utf8');
const miniMapSource = fs.readFileSync(new URL('../src/app/components/Gis/DigosMiniMap.tsx', import.meta.url), 'utf8');
const controllerSource = fs.readFileSync(new URL('../../backend/app/Http/Controllers/Api/BitemapApiController.php', import.meta.url), 'utf8');

test('Sidebar compacts nav padding, keeps Incidents single-line, and embeds Role Access Active in user profile footer', () => {
  assert.ok(sidebarSource.includes("label: 'Incidents'"), 'Sidebar must rename Incident Management to Incidents');
  assert.ok(!sidebarSource.includes("label: 'Incident Management'"), 'Sidebar must not wrap Incident Management');
  assert.ok(sidebarSource.includes('py-2 text-sm font-semibold whitespace-nowrap'), 'NavItem must stay compact and single-line');
  assert.ok(!sidebarSource.includes('GIS-Based Anti-Rabies Vaccination Monitoring'), 'Tall standalone BITEMAP System box must be removed');
  assert.ok(sidebarSource.includes('Role Access Active'), 'Role Access Active badge must remain in profile footer');
});

test('Dashboard replaces solid teal hero banner with typographic header and actionable warning banner', () => {
  assert.ok(alertBannerSource.includes('actionLabel') && alertBannerSource.includes('actionTo'), 'AlertBanner must support clickable action link');
  assert.ok(dashboardSource.includes('actionLabel="Restock / View →"'), 'Inventory banner must show Restock / View action');
  assert.ok(dashboardSource.includes('actionTo="/inventory"'), 'Inventory banner action must link to /inventory');
  assert.ok(!dashboardSource.includes('from-emerald-700 to-teal-600 px-6 py-4 text-white'), 'Solid teal hero banner must be removed from clinic/nurse dashboard');
  assert.ok(dashboardSource.includes('Updated {lastUpdated}'), 'Updated timestamp badge must be present');
});

test('Dashboard KPI cards and compliance metrics maintain clear scopes and valid links', () => {
  assert.ok(dashboardSource.includes('accentBorder="amber"'), 'Pending Follow-ups card must have amber left accent');
  assert.ok(dashboardSource.includes('actionLabel="Review due →"'), 'Pending Follow-ups card must include Review due action');
  assert.ok(dashboardSource.includes('to="/gis-map"'), 'High-Risk Barangays card must link to /gis-map');
  assert.ok(!dashboardSource.includes('to="/gis"'), 'Broken /gis route link must be removed');
  assert.ok(dashboardSource.includes('scopeLabel="All-Time"'), 'KPI cards must clarify All-Time scope');
  assert.ok(controllerSource.includes("'caseCompletionRate' => \$caseCompletionRate"), 'Backend stats must expose caseCompletionRate');
  assert.ok(controllerSource.includes("'totalDoses' => \$totalTracked"), 'Backend stats must expose totalDoses');
});

test('Dashboard charts and bottom row use balanced layout, gridlines, sharper bars, and GIS mini-map', () => {
  assert.ok(dashboardSource.includes('stroke="#E2E8F0"'), 'BarChart gridlines must use #E2E8F0');
  assert.ok(dashboardSource.includes('radius={[4, 4, 0, 0]}'), 'BarChart bars must use sharp top corners');
  assert.ok(dashboardSource.includes('grid-cols-1 lg:grid-cols-2 gap-4'), 'Bottom row must span full width cleanly with 2 columns');
  assert.ok(dashboardSource.includes('<DigosMiniMap'), 'GIS Overview must include DigosMiniMap thumbnail');
  assert.ok(miniMapSource.includes('loadDigosBoundaries'), 'DigosMiniMap must render real Digos barangay boundaries');
});

test('Recent Incidents rows are clickable, show View chevron, and prioritize Cat III badges', () => {
  assert.ok(dashboardSource.includes('navigate(`/incidents/${incident.id}`)'), 'Recent Incidents rows must navigate to incident detail');
  assert.ok(dashboardSource.includes('hover:bg-slate-50'), 'Recent Incidents rows must include hover:bg-slate-50');
  assert.ok(dashboardSource.includes('bg-rose-100 text-rose-800 border-rose-300 font-bold'), 'Cat III badges must use high-contrast priority styling');
});

test('System Admin Dashboard uses concise scannable labels, clean headings, and single-line status pills', () => {
  assert.ok(!dashboardSource.includes('from-emerald-800 to-teal-700 px-6 py-4 text-white'), 'Solid green Platform Administration banner must be removed');
  assert.ok(!dashboardSource.includes('Platform Administration'), 'Redundant Platform Administration heading must be removed');
  assert.ok(dashboardSource.includes('<Header title="System Dashboard"'), 'Header title must be simplified to System Dashboard');
  const systemAdminSection = dashboardSource.slice(dashboardSource.indexOf('function SystemAdminDashboard('));
  assert.ok(!systemAdminSection.includes('Updated {lastUpdated}'), 'System Dashboard must not render redundant Updated pill above KPI row');
  assert.ok(dashboardSource.includes('title="Pending Requests"'), 'KPI card must use concise Pending Requests label');
  assert.ok(dashboardSource.includes('helper="All accounts"'), 'Total Users card must use concise label');
  assert.ok(dashboardSource.includes('helper="Currently active"'), 'Active Users card must use concise label');
  assert.ok(dashboardSource.includes('helper="Awaiting review"'), 'Pending Requests card must use concise label');
  assert.ok(dashboardSource.includes('helper="Unread alerts"'), 'System Notifications card must use concise label');
  assert.ok(dashboardSource.includes('title="Recent Activity"') && dashboardSource.includes('helper="Latest audit entries."'), 'Recent Activity panel must use concise copy');
  assert.ok(dashboardSource.includes('<SystemPanel title="Users by Role">'), 'Users by Role panel must omit unnecessary subtitle');
  assert.ok(dashboardSource.includes('xl:grid-cols-5 items-stretch'), 'System KPI row must stretch cards to equal height');
  assert.ok(dashboardSource.includes('alertAccent={failedLoginAttempts > 0}'), 'Failed / Suspicious Logins card must accent when > 0');
  assert.ok(dashboardSource.includes('function getAuditActionVariant'), 'Audit activity table must use semantic action badges');
  assert.ok(dashboardSource.includes('function formatCompactTimestamp'), 'Audit activity table must format compact single-line timestamps');
  assert.ok(dashboardSource.includes("role.count > 0 ? `${Math.round((role.count / maxRoleCount) * 100)}%` : '0%'"), 'Role distribution bars must be strictly proportional');
  assert.ok(dashboardSource.includes('shrink-0 whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-bold'), 'System Status pills must stay single-line');
  assert.ok(dashboardSource.includes('hover:bg-slate-50 hover:text-emerald-800'), 'Quick Actions must use hover:bg-slate-50');
});
