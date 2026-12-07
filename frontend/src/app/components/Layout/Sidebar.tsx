import {
  AlertCircle,
  Bell,
  ChevronUp,
  ClipboardList,
  FileText,
  LayoutDashboard,
  LogOut,
  Map,
  Package,
  Settings,
  Syringe,
  UserCog,
  Users,
  type LucideIcon,
} from 'lucide-react';
import { AppIcon, ICON_STROKE_WIDTH } from '../ui/AppIcon';
import { useEffect, useRef, useState } from 'react';
import { NavLink, useNavigate } from 'react-router';
import { toast } from 'sonner';
import { canAccessPath, getRoleLabel, getStoredUser, getUserDisplayName, getUserInitial, isSystemAdminRole } from '../../../lib/auth/roleAccess';

const mainNav = [
  { path: '/dashboard',    icon: LayoutDashboard, label: 'Dashboard' },
  { path: '/incidents',    icon: AlertCircle,     label: 'Incidents' },
  { path: '/patients',     icon: Users,           label: 'Patient Registry' },
  { path: '/pep-schedule', icon: Syringe,         label: 'PEP Schedule' },
  { path: '/inventory',    icon: Package,         label: 'Inventory' },
  { path: '/gis-map',      icon: Map,             label: 'GIS Map' },
  { path: '/reports',      icon: FileText,        label: 'Reports' },
];

const systemNav = [
  { path: '/notifications', icon: Bell,     label: 'Notifications' },
  { path: '/audit-logs',    icon: ClipboardList, label: 'Audit Logs' },
  { path: '/users',         icon: UserCog,  label: 'User Management' },
  { path: '/settings',      icon: Settings, label: 'System Settings' },
];

function NavItem({ path, icon: Icon, label }: { path: string; icon: LucideIcon; label: string }) {
  return (
    <NavLink
      to={path}
      className={({ isActive }) =>
        `group relative flex items-center gap-3 rounded-xl px-4 py-2 text-sm font-semibold whitespace-nowrap transition-all duration-150 ${
          isActive
            ? 'bg-sidebar-accent text-white shadow-sm shadow-black/15'
            : 'text-white/90 hover:bg-sidebar-hover hover:text-white'
        }`
      }
    >
      {({ isActive }) => (
        <>
          {isActive && (
            <span className="absolute left-1.5 top-1/2 h-5 w-1 -translate-y-1/2 rounded-full bg-sidebar-mint" />
          )}
          <Icon
            size={20}
            strokeWidth={ICON_STROKE_WIDTH}
            className={`h-5 w-5 shrink-0 transition-colors duration-150 ${
              isActive ? 'text-sidebar-mint' : 'text-sidebar-muted group-hover:text-sidebar-mint'
            }`}
          />
          <span className="truncate">{label}</span>
        </>
      )}
    </NavLink>
  );
}

export function Sidebar() {
  const navigate = useNavigate();
  const currentUser = getStoredUser();
  const displayName = getUserDisplayName(currentUser);
  const userInitial = getUserInitial(currentUser);
  const [isUserMenuOpen, setIsUserMenuOpen] = useState(false);
  const userMenuRef = useRef<HTMLDivElement | null>(null);
  const visibleMainNav = mainNav.filter((item) => canAccessPath(currentUser?.role, item.path));
  const visibleSystemNav = systemNav
    .filter((item) => canAccessPath(currentUser?.role, item.path))
    .map((item) => {
      if (item.path === '/notifications' && isSystemAdminRole(currentUser?.role)) {
        return { ...item, label: 'System Notifications' };
      }
      if (item.path === '/settings' && !isSystemAdminRole(currentUser?.role)) {
        return { ...item, label: 'Clinic Settings' };
      }
      return item;
    });

  const handleLogout = () => {
    localStorage.removeItem('bitemap_access_token');
    localStorage.removeItem('bitemap_user');
    toast.success('Logged out successfully');
    navigate('/login', { replace: true });
  };

  useEffect(() => {
    if (!isUserMenuOpen) return;

    const handlePointerDown = (event: MouseEvent) => {
      if (userMenuRef.current && !userMenuRef.current.contains(event.target as Node)) {
        setIsUserMenuOpen(false);
      }
    };

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setIsUserMenuOpen(false);
      }
    };

    document.addEventListener('mousedown', handlePointerDown);
    document.addEventListener('keydown', handleKeyDown);

    return () => {
      document.removeEventListener('mousedown', handlePointerDown);
      document.removeEventListener('keydown', handleKeyDown);
    };
  }, [isUserMenuOpen]);

  return (
    <aside
      className="fixed left-0 top-0 z-20 flex h-screen w-64 flex-col border-r border-sidebar-border bg-sidebar text-sidebar-foreground"
    >
      <div className="border-b border-sidebar-border px-5 py-4">
        <div className="flex items-center gap-3">
          <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-sidebar-mint/25 bg-sidebar-primary shadow-sm shadow-black/20">
            <AppIcon name="incidents" preset="sidebar" className="text-sidebar-mint" />
          </div>
          <div className="min-w-0">
            <p className="text-lg font-extrabold leading-tight tracking-tight text-white">BITEMAP</p>
            <p className="mt-0.5 text-xs font-medium leading-tight text-sidebar-muted">Bite Incident Tracking</p>
          </div>
        </div>
      </div>

      <nav className="flex-1 space-y-5 overflow-y-auto px-3.5 py-4">
        {visibleMainNav.length > 0 && (
          <div>
            <p className="mb-2 px-3.5 text-[11px] font-semibold uppercase tracking-[0.12em] text-sidebar-muted/85">
              Menu
            </p>
            <ul className="space-y-1">
              {visibleMainNav.map(item => (
                <li key={item.path}><NavItem {...item} /></li>
              ))}
            </ul>
          </div>
        )}

        {visibleSystemNav.length > 0 && (
          <div>
            <p className="mb-2 px-3.5 text-[11px] font-semibold uppercase tracking-[0.12em] text-sidebar-muted/85">
              General
            </p>
            <ul className="space-y-1">
              {visibleSystemNav.map(item => (
                <li key={item.path}><NavItem {...item} /></li>
              ))}
            </ul>
          </div>
        )}
      </nav>

      <div ref={userMenuRef} className="relative border-t border-sidebar-border px-3.5 pb-3.5 pt-3">
        {isUserMenuOpen && (
          <div className="absolute bottom-[80px] left-3.5 right-3.5 z-30 rounded-2xl border border-border bg-card p-2 shadow-xl shadow-slate-900/15">
            <div className="border-b border-border px-3 py-2">
              <p className="truncate text-sm font-semibold text-foreground">{displayName}</p>
              <p className="truncate text-xs text-muted-foreground">{getRoleLabel(currentUser?.role)}</p>
            </div>
            <button
              type="button"
              onClick={handleLogout}
              className="mt-1 flex w-full items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-semibold text-destructive transition-colors hover:bg-destructive-bg"
            >
              <AppIcon name="logout" preset="button" />
              <span>Logout</span>
            </button>
          </div>
        )}

        <button
          type="button"
          onClick={() => setIsUserMenuOpen((value) => !value)}
          aria-expanded={isUserMenuOpen}
          className="flex w-full items-center gap-3 rounded-xl px-2.5 py-2 text-left transition-colors duration-150 hover:bg-sidebar-hover"
        >
          <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-sidebar-mint/25 bg-sidebar-primary text-sm font-bold text-white shadow-sm shadow-black/20">
            {userInitial}
          </div>
          <div className="min-w-0 flex-1">
            <p className="truncate text-sm font-semibold text-white">{displayName}</p>
            <p className="truncate text-xs text-sidebar-muted">{getRoleLabel(currentUser?.role)}</p>
            <span className="mt-1.5 inline-flex items-center gap-1.5 rounded-full border border-sidebar-mint/25 bg-sidebar-hover px-2 py-0.5 text-[11px] font-semibold text-sidebar-muted">
              <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-sidebar-mint" />
              Role Access Active
            </span>
          </div>
          <ChevronUp size={16} strokeWidth={ICON_STROKE_WIDTH} className={'shrink-0 text-sidebar-muted transition-transform duration-150 ' + (isUserMenuOpen ? 'rotate-180' : '')} />
        </button>
      </div>
    </aside>
  );
}
