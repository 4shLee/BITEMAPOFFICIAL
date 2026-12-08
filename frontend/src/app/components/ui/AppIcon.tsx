import type { LucideIcon, LucideProps } from 'lucide-react';
import {
  Activity,
  AlertCircle,
  AlertTriangle,
  ArrowLeft,
  ArrowRight,
  BarChart3,
  Bell,
  Building2,
  CalendarClock,
  CalendarDays,
  Check,
  CheckCircle2,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  ChevronUp,
  Circle,
  ClipboardCheck,
  ClipboardList,
  ClipboardPlus,
  Clock,
  Compass,
  CornerDownLeft,
  Database,
  Download,
  ExternalLink,
  Eye,
  EyeOff,
  FileText,
  Filter,
  Globe2,
  HeartPulse,
  History,
  Info,
  KeyRound,
  Layers,
  LayoutDashboard,
  Loader2,
  LocateFixed,
  Lock,
  LogIn,
  LogOut,
  Mail,
  Map,
  MapPin,
  Maximize2,
  MessageSquare,
  MoreHorizontal,
  Navigation,
  Package,
  PanelLeftClose,
  PanelLeftOpen,
  PawPrint,
  Pencil,
  Phone,
  Plus,
  RefreshCw,
  RotateCcw,
  Save,
  Search,
  ServerCog,
  Settings,
  Shield,
  ShieldAlert,
  ShieldCheck,
  SlidersHorizontal,
  Star,
  Stethoscope,
  Syringe,
  Trash2,
  TrendingDown,
  TrendingUp,
  User,
  UserCheck,
  UserCog,
  UserPlus,
  Users,
  UserX,
  X,
  XCircle,
} from 'lucide-react';
import { cn } from './utils';

/** Standard outline stroke width across BITEMAP (1.75-2px specification). */
export const ICON_STROKE_WIDTH = 1.75;

/** Standardized icon dimensions in pixels by UI context. */
export const ICON_SIZES = {
  sidebar: 20,
  table: 16,
  button: 18,
  dashboard: 22,
  header: 18,
  input: 16,
  empty: 24,
} as const;

export type AppIconPreset = keyof typeof ICON_SIZES;

/** Canonical semantic icon registry for all BITEMAP modules and actions. */
export const APP_ICONS = {
  // Navigation & Core Domains
  dashboard: LayoutDashboard,
  incidents: AlertCircle,
  patients: Users,
  pepSchedule: Syringe,
  inventory: Package,
  gisMap: Map,
  reports: FileText,
  notifications: Bell,
  auditLogs: ClipboardList,
  users: UserCog,
  settings: Settings,
  clinic: Building2,
  animal: PawPrint,
  clinical: Stethoscope,
  activity: Activity,
  database: Database,
  sms: MessageSquare,
  queue: ServerCog,
  barChart: BarChart3,
  heartPulse: HeartPulse,
  globe: Globe2,

  // Standardized Actions
  view: Eye,
  edit: Pencil,
  delete: Trash2,
  add: Plus,
  addUser: UserPlus,
  addRecord: ClipboardPlus,
  search: Search,
  filter: Filter,
  adjust: SlidersHorizontal,
  download: Download,
  refresh: RefreshCw,
  reset: RotateCcw,
  save: Save,
  close: X,
  check: Check,
  logout: LogOut,
  login: LogIn,
  back: ArrowLeft,
  forward: ArrowRight,
  chevronRight: ChevronRight,
  chevronDown: ChevronDown,
  chevronUp: ChevronUp,
  chevronLeft: ChevronLeft,
  more: MoreHorizontal,
  panelLeftClose: PanelLeftClose,
  panelLeftOpen: PanelLeftOpen,
  externalLink: ExternalLink,
  maximize: Maximize2,

  // Status, Security & Metadata
  success: CheckCircle2,
  warning: AlertTriangle,
  danger: AlertCircle,
  securityAlert: ShieldAlert,
  shieldCheck: ShieldCheck,
  shield: Shield,
  info: Info,
  clock: Clock,
  calendar: CalendarDays,
  calendarClock: CalendarClock,
  user: User,
  userCheck: UserCheck,
  userX: UserX,
  phone: Phone,
  mail: Mail,
  pin: MapPin,
  compass: Compass,
  navigation: Navigation,
  locate: LocateFixed,
  key: KeyRound,
  lock: Lock,
  eyeOff: EyeOff,
  history: History,
  clipboardCheck: ClipboardCheck,
  layers: Layers,
  xCircle: XCircle,
  circle: Circle,
  trendUp: TrendingUp,
  trendDown: TrendingDown,
  star: Star,
  loader: Loader2,
  enter: CornerDownLeft,
} as const satisfies Record<string, LucideIcon>;

export type AppIconName = keyof typeof APP_ICONS;

interface AppIconProps extends Omit<LucideProps, 'ref' | 'name'> {
  /** Semantic icon key from APP_ICONS, or pass `icon` directly for dynamic components. */
  name?: AppIconName;
  icon?: LucideIcon;
  preset?: AppIconPreset;
}

/**
 * Renders a unified Lucide outline icon with consistent stroke width (1.75px),
 * rounded line caps/joins, and standardized sizing by context.
 */
export function AppIcon({
  name,
  icon,
  preset,
  size,
  strokeWidth = ICON_STROKE_WIDTH,
  className,
  ...props
}: AppIconProps) {
  const IconComponent = icon ?? (name ? APP_ICONS[name] : null);
  if (!IconComponent) return null;

  const resolvedSize = size ?? (preset ? ICON_SIZES[preset] : ICON_SIZES.button);

  return (
    <IconComponent
      size={resolvedSize}
      strokeWidth={strokeWidth}
      strokeLinecap="round"
      strokeLinejoin="round"
      className={cn('shrink-0', className)}
      {...props}
    />
  );
}
