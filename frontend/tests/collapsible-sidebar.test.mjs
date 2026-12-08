import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const sidebarSource = fs.readFileSync(new URL('../src/app/components/Layout/Sidebar.tsx', import.meta.url), 'utf8');
const mainLayoutSource = fs.readFileSync(new URL('../src/app/components/Layout/MainLayout.tsx', import.meta.url), 'utf8');

test('Sidebar provides desktop collapse/expand toggle using Lucide Menu icon and hides logo when collapsed', () => {
  assert.match(sidebarSource, /import\s*\{[^}]*\bMenu\b[^}]*\}\s*from\s*'lucide-react'/);
  assert.match(sidebarSource, /<Menu size=\{20\} strokeWidth=\{ICON_STROKE_WIDTH\} \/>/);
  assert.doesNotMatch(sidebarSource, /PanelLeftClose|PanelLeftOpen/);
  assert.match(sidebarSource, /aria-label=\{isCollapsed \? 'Expand sidebar' : 'Collapse sidebar'\}/);
  assert.match(sidebarSource, /aria-expanded=\{!isCollapsed\}/);

  const headerSection = sidebarSource.slice(
    sidebarSource.indexOf('<aside'),
    sidebarSource.indexOf('<nav')
  );
  const collapsedBranch = headerSection.slice(
    headerSection.indexOf('{isCollapsed ? ('),
    headerSection.indexOf(') : (')
  );
  assert.match(collapsedBranch, /flex items-center justify-center[\s\S]*?\{toggleButton\}/);
  assert.doesNotMatch(collapsedBranch, /BITEMAP|AppIcon/);
});

test('Sidebar supports expanded (w-64) and collapsed (w-[76px]) states with tooltips and compact profile footer', () => {
  assert.match(sidebarSource, /isCollapsed \? 'w-\[76px\]' : 'w-64'/);
  assert.match(sidebarSource, /transition-\[width\] duration-200 ease-in-out/);
  assert.match(sidebarSource, /<Tooltip>/);
  assert.match(sidebarSource, /<TooltipContent[\s\S]*?side="right"/);
  assert.match(sidebarSource, /!isCollapsed && <span className="truncate">\{label\}<\/span>/);
  assert.match(sidebarSource, /!isCollapsed && \(\s*<p[^>]*>[\s\S]*?Menu[\s\S]*?<\/p>/);
  assert.match(sidebarSource, /left-\[calc\(100%\+10px\)\] w-56/);
  assert.match(sidebarSource, /Role Access Active/);
});

test('MainLayout manages collapsible sidebar state with localStorage persistence and responsive margin transition', () => {
  assert.match(mainLayoutSource, /SIDEBAR_COLLAPSED_STORAGE_KEY = 'bitemap_sidebar_collapsed'/);
  assert.match(mainLayoutSource, /window\.localStorage\.getItem\(SIDEBAR_COLLAPSED_STORAGE_KEY\) === 'true'/);
  assert.match(mainLayoutSource, /window\.localStorage\.setItem\(SIDEBAR_COLLAPSED_STORAGE_KEY, String\(isSidebarCollapsed\)\)/);
  assert.match(mainLayoutSource, /isCollapsed=\{isSidebarCollapsed\}/);
  assert.match(mainLayoutSource, /transition-\[margin\] duration-200 ease-in-out/);
  assert.match(mainLayoutSource, /isSidebarCollapsed \? 'md:ml-\[76px\]' : 'md:ml-64'/);
});
