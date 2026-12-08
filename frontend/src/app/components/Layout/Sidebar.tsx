import {
  AlertCircle,
  Bell,
  ChevronUp,
  ClipboardList,
  FileText,
  LayoutDashboard,
  Map,
  Menu,
  Package,
  Settings,
  Syringe,
  UserCog,
  Users,
  type LucideIcon,
} from 'lucide-react';
import { AppIcon, ICON_STROKE_WIDTH } from '../ui/AppIcon';
import { Tooltip, TooltipContent, TooltipTrigger } from '../ui/tooltip';
import { useEffect, useRef, useState } from 'react';
import { NavLink, useNavigate } from 'react-router';
import { toast } from 'sonner';
import { canAccessPath, getRoleLabel, getStoredUser, getUserDisplayName, getUserInitial, isSystemAdminRole } from '../../../lib/auth/roleAccess';

interface SidebarProps {
  isCollapsed?: boolean;
  onToggleCollapse?: () => void;
}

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

function NavItem({
  path,
  icon: Icon,
  label,
  isCollapsed,
}: {
  path: string;
  icon: LucideIcon;
  label: string;
  isCollapsed: boolean;
}) {
  const link = (
    <NavLink
      to={path}
      aria-label={isCollapsed ? label : undefined}
      className={({ isActive }) =>
        `group relative flex items-center rounded-xl py-2 text-sm font-semibold whitespace-nowrap transition-all duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-ring ${
          isCollapsed ? 'mx-auto h-10 w-11 justify-center px-0' : 'gap-3 px-4'
        } ${
          isActive
            ? 'bg-sidebar-accent text-white shadow-sm shadow-black/15'
            : 'text-white/90 hover:bg-sidebar-hover hover:text-white'
        }`
      }
    >
      {({ isActive }) => (
        <>
          {isActive && (
            <span
              className={`absolute top-1/2 h-5 w-1 -translate-y-1/2 rounded-full bg-sidebar-mint ${
                isCollapsed ? 'left-0.5' : 'left-1.5'
              }`}
            />
          )}
          <Icon
            size={20}
            strokeWidth={ICON_STROKE_WIDTH}
            className={`h-5 w-5 shrink-0 transition-colors duration-150 ${
              isActive ? 'text-sidebar-mint' : 'text-sidebar-muted group-hover:text-sidebar-mint'
            }`}
          />
          {!isCollapsed && <span className="truncate">{label}</span>}
        </>
      )}
    </NavLink>
  );

  if (!isCollapsed) {
    return link;
  }

  return (
    <Tooltip>
      <TooltipTrigger asChild>{link}</TooltipTrigger>
      <TooltipContent
        side="right"
        sideOffset={12}
        className="border border-sidebar-border bg-sidebar px-3 py-1.5 text-xs font-semibold text-white shadow-lg"
        arrowClassName="bg-sidebar fill-sidebar border-r border-b border-sidebar-border"
      >
        {label}
      </TooltipContent>
    </Tooltip>
  );
}

export function Sidebar({ isCollapsed = false, onToggleCollapse }: SidebarProps) {
  const navigate = useNavigate();
  const currentUser = getStoredUser();
  const displayName = getUserDisplayName(currentUser);
  const userInitial = getUserInitial(currentUser);
  const roleLabel = getRoleLabel(currentUser?.role);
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

  const toggleButton = onToggleCollapse ? (
    <button
      type="button"
      onClick={onToggleCollapse}
      aria-label={isCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
      aria-expanded={!isCollapsed}
      title={isCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
      className={`flex shrink-0 items-center justify-center rounded-lg text-sidebar-muted transition-colors duration-150 hover:bg-sidebar-hover hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-ring ${
        isCollapsed ? 'mx-auto h-10 w-10' : 'h-8 w-8'
      }`}
    >
      <Menu size={20} strokeWidth={ICON_STROKE_WIDTH} />
    </button>
  ) : null;

  const profileTrigger = (
    <button
      type="button"
      onClick={() => setIsUserMenuOpen((value) => !value)}
      aria-expanded={isUserMenuOpen}
      aria-label={isCollapsed ? `${displayName} (${roleLabel}) account menu` : undefined}
      className={`flex items-center rounded-xl text-left transition-colors duration-150 hover:bg-sidebar-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-ring ${
        isCollapsed ? 'mx-auto h-11 w-11 justify-center p-0' : 'w-full gap-3 px-2.5 py-2'
      }`}
    >
      <div className="relative flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-sidebar-mint/25 bg-sidebar-primary text-sm font-bold text-white shadow-sm shadow-black/20">
        {userInitial}
        {isCollapsed && (
          <span
            aria-hidden="true"
            className="absolute -bottom-0.5 -right-0.5 h-2.5 w-2.5 rounded-full bg-sidebar-mint ring-2 ring-sidebar"
          />
        )}
      </div>
      {!isCollapsed && (
        <>
          <div className="min-w-0 flex-1">
            <p className="truncate text-sm font-semibold text-white">{displayName}</p>
            <p className="truncate text-xs text-sidebar-muted">{roleLabel}</p>
            <span className="mt-1.5 inline-flex items-center gap-1.5 rounded-full border border-sidebar-mint/25 bg-sidebar-hover px-2 py-0.5 text-[11px] font-semibold text-sidebar-muted">
              <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-sidebar-mint" />
              Role Access Active
            </span>
          </div>
          <ChevronUp size={16} strokeWidth={ICON_STROKE_WIDTH} className={'shrink-0 text-sidebar-muted transition-transform duration-150 ' + (isUserMenuOpen ? 'rotate-180' : '')} />
        </>
      )}
    </button>
  );

  return (
    <aside
      className={`fixed left-0 top-0 z-20 flex h-screen flex-col border-r border-sidebar-border bg-sidebar text-sidebar-foreground transition-[width] duration-200 ease-in-out ${
        isCollapsed ? 'w-[76px]' : 'w-64'
      }`}
    >
      <div className={`border-b border-sidebar-border ${isCollapsed ? 'px-2.5 py-4' : 'px-4 py-4'}`}>
        {isCollapsed ? (
          <div className="flex items-center justify-center">
            {toggleButton}
          </div>
        ) : (
          <div className="flex items-center justify-between gap-2">
            <div className="flex min-w-0 items-center gap-3">
              <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-sidebar-mint/25 bg-sidebar-primary shadow-sm shadow-black/20">
                <AppIcon name="incidents" preset="sidebar" className="text-sidebar-mint" />
              </div>
              <div className="min-w-0">
                <p className="truncate text-lg font-extrabold leading-tight tracking-tight text-white">BITEMAP</p>
                <p className="mt-0.5 truncate text-xs font-medium leading-tight text-sidebar-muted">Bite Incident Tracking</p>
              </div>
            </div>
            {toggleButton}
          </div>
        )}
      </div>

      <nav className={`flex-1 space-y-5 overflow-y-auto overflow-x-hidden py-4 ${isCollapsed ? 'px-2.5' : 'px-3.5'}`}>
        {visibleMainNav.length > 0 && (
          <div>
            {!isCollapsed && (
              <p className="mb-2 px-3.5 text-[11px] font-semibold uppercase tracking-[0.12em] text-sidebar-muted/85">
                Menu
              </p>
            )}
            <ul className="space-y-1">
              {visibleMainNav.map(item => (
                <li key={item.path}><NavItem {...item} isCollapsed={isCollapsed} /></li>
              ))}
            </ul>
          </div>
        )}

        {visibleSystemNav.length > 0 && (
          <div className={isCollapsed && visibleMainNav.length > 0 ? 'border-t border-sidebar-border/80 pt-3' : undefined}>
            {!isCollapsed && (
              <p className="mb-2 px-3.5 text-[11px] font-semibold uppercase tracking-[0.12em] text-sidebar-muted/85">
                General
              </p>
            )}
            <ul className="space-y-1">
              {visibleSystemNav.map(item => (
                <li key={item.path}><NavItem {...item} isCollapsed={isCollapsed} /></li>
              ))}
            </ul>
          </div>
        )}
      </nav>

      <div ref={userMenuRef} className={`relative border-t border-sidebar-border ${isCollapsed ? 'px-2.5 py-3' : 'px-3.5 pb-3.5 pt-3'}`}>
        {isUserMenuOpen && (
          <div
            className={`z-30 rounded-2xl border border-border bg-card p-2 shadow-xl shadow-slate-900/15 ${
              isCollapsed
                ? 'absolute bottom-3 left-[calc(100%+10px)] w-56'
                : 'absolute bottom-[80px] left-3.5 right-3.5'
            }`}
          >
            <div className="border-b border-border px-3 py-2">
              <p className="truncate text-sm font-semibold text-foreground">{displayName}</p>
              <p className="truncate text-xs text-muted-foreground">{roleLabel}</p>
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

        {isCollapsed && !isUserMenuOpen ? (
          <Tooltip>
            <TooltipTrigger asChild>{profileTrigger}</TooltipTrigger>
            <TooltipContent
              side="right"
              sideOffset={12}
              className="border border-sidebar-border bg-sidebar px-3 py-1.5 text-xs font-semibold text-white shadow-lg"
              arrowClassName="bg-sidebar fill-sidebar border-r border-b border-sidebar-border"
            >
              {displayName} · {roleLabel}
            </TooltipContent>
          </Tooltip>
        ) : (
          profileTrigger
        )}
      </div>
    </aside>
  );
}
