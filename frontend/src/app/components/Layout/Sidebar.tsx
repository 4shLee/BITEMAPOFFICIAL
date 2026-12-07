import {
  LayoutDashboard,
  AlertCircle,
  Users,
  Package,
  Map,
  FileText,
  UserCog,
  Settings,
  Syringe,
  Bell,
  LogOut,
  ClipboardList,
  ChevronUp,
  type LucideIcon,
} from 'lucide-react';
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
        `group relative flex items-center gap-3 rounded-2xl px-4 py-2 text-sm font-semibold whitespace-nowrap transition-all ${
          isActive
            ? 'bg-sidebar-accent text-white shadow-sm shadow-black/20'
            : 'text-white/90 hover:bg-white/10 hover:text-white'
        }`
      }
    >
      {({ isActive }) => (
        <>
          {isActive && (
            <span className="absolute left-1 top-1/2 h-6 w-1 -translate-y-1/2 rounded-full bg-primary-light" />
          )}
          <Icon className={`h-[18px] w-[18px] shrink-0 ${isActive ? 'text-white' : 'text-white/80 group-hover:text-white'}`} />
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
      <div className="border-b border-sidebar-border px-5 pb-3.5 pt-3.5">
        <div className="flex items-center gap-3">
          <div
            className="flex h-10 w-10 shrink-0 items-center justify-center rounded-2xl shadow-sm shadow-black/25 ring-1 ring-white/15"
            style={{ background: 'linear-gradient(135deg, #078C55 0%, #05603A 100%)' }}
          >
            <AlertCircle className="w-5 h-5 text-white" />
          </div>
          <div>
            <p className="text-lg font-extrabold leading-tight text-white">BITEMAP</p>
            <p className="text-xs text-white/75 leading-tight mt-0.5">Bite Incident Tracking</p>
          </div>
        </div>
      </div>

      <nav className="flex-1 space-y-2.5 overflow-y-auto px-3 py-2.5">
        {visibleMainNav.length > 0 && (
          <div>
            <p className="text-xs font-semibold text-white/60 uppercase tracking-widest px-4 mb-1">
              Menu
            </p>
            <ul className="space-y-0.5">
              {visibleMainNav.map(item => (
                <li key={item.path}><NavItem {...item} /></li>
              ))}
            </ul>
          </div>
        )}

        {visibleSystemNav.length > 0 && (
          <div>
            <p className="text-xs font-semibold text-white/60 uppercase tracking-widest px-4 mb-1">
              General
            </p>
            <ul className="space-y-0.5">
              {visibleSystemNav.map(item => (
                <li key={item.path}><NavItem {...item} /></li>
              ))}
            </ul>
          </div>
        )}
      </nav>

      <div ref={userMenuRef} className="relative border-t border-sidebar-border px-3 pb-3 pt-2.5">
        {isUserMenuOpen && (
          <div className="absolute bottom-[76px] left-3 right-3 z-30 rounded-2xl border border-border bg-white p-2 shadow-xl shadow-slate-900/15">
            <div className="px-3 py-2 border-b border-border">
              <p className="text-sm font-semibold text-foreground truncate">{displayName}</p>
              <p className="text-xs text-muted-foreground truncate">{getRoleLabel(currentUser?.role)}</p>
            </div>
            <button
              type="button"
              onClick={handleLogout}
              className="mt-1 w-full flex items-center gap-2 rounded-xl px-3 py-2.5 text-sm font-semibold text-destructive hover:bg-destructive-bg transition-colors"
            >
              <LogOut className="w-4 h-4 shrink-0" />
              <span>Logout</span>
            </button>
          </div>
        )}

        <button
          type="button"
          onClick={() => setIsUserMenuOpen((value) => !value)}
          aria-expanded={isUserMenuOpen}
          className="flex w-full items-center gap-3 rounded-2xl px-2 py-2 text-left transition-colors hover:bg-white/10"
        >
          <div
            className="flex h-9 w-9 shrink-0 items-center justify-center rounded-2xl text-sm font-bold text-white ring-1 ring-white/15"
            style={{ background: 'linear-gradient(135deg, #078C55 0%, #05603A 100%)' }}
          >
            {userInitial}
          </div>
          <div className="flex-1 min-w-0">
            <p className="text-sm font-semibold text-white truncate">{displayName}</p>
            <p className="text-xs text-white/75 truncate">{getRoleLabel(currentUser?.role)}</p>
            <span className="mt-1 inline-flex items-center gap-1.5 rounded-full border border-emerald-400/25 bg-emerald-500/20 px-2 py-0.5 text-[11px] font-semibold text-white">
              <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-emerald-400" />
              Role Access Active
            </span>
          </div>
          <ChevronUp className={'w-4 h-4 shrink-0 text-white/70 transition-transform ' + (isUserMenuOpen ? 'rotate-180' : '')} />
        </button>
      </div>
    </aside>
  );
}
