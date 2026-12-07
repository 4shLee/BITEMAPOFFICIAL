import type { LucideIcon } from 'lucide-react';
import { Link } from 'react-router';
import { AppIcon } from './AppIcon';

interface StatCardProps {
  icon: LucideIcon;
  title: string;
  value: string | number;
  trend?: {
    value: string;
    direction: 'up' | 'down';
  };
  iconBgColor?: string;
  iconColor?: string;
  onClick?: () => void;
  to?: string;
  active?: boolean;
}

export function StatCard({
  icon: Icon,
  title,
  value,
  trend,
  iconBgColor = 'bg-primary-bg',
  iconColor = 'text-primary',
  onClick,
  to,
  active = false,
}: StatCardProps) {
  const isClickable = Boolean(onClick || to);

  const cardContent = (
    <div
      onClick={onClick}
      role={isClickable ? 'button' : undefined}
      tabIndex={isClickable ? 0 : undefined}
      onKeyDown={isClickable && onClick ? (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onClick(); } } : undefined}
      className={`rounded-2xl border bg-card p-5 shadow-sm shadow-slate-900/5 transition-all text-left w-full select-none ${
        active
          ? 'border-primary ring-2 ring-primary/20 shadow-md bg-primary-bg/30'
          : 'border-border'
      } ${
        isClickable
          ? 'group cursor-pointer hover:-translate-y-0.5 hover:shadow-md hover:border-primary/40'
          : 'hover:shadow-md'
      }`}
    >
      <div className="flex items-start justify-between">
        <div className="flex-1">
          <div className="flex items-center gap-1.5 mb-2">
            <p className="text-sm font-semibold uppercase tracking-wide text-muted-foreground group-hover:text-foreground transition-colors">{title}</p>
            {isClickable && (
              <AppIcon name="chevronRight" size={14} className="text-muted-foreground opacity-0 group-hover:opacity-100 group-hover:translate-x-0.5 transition-all" />
            )}
          </div>
          <p className="mb-1 text-3xl font-bold tracking-tight text-foreground tabular-nums">{value}</p>
          {trend && (
            <div className="flex items-center gap-1 text-xs">
              {trend.direction === 'up' ? (
                <AppIcon name="trendUp" size={14} className="text-success" />
              ) : (
                <AppIcon name="trendDown" size={14} className="text-destructive" />
              )}
              <span className={trend.direction === 'up' ? 'text-success' : 'text-destructive'}>
                {trend.value}
              </span>
            </div>
          )}
        </div>
        <div className={`${iconBgColor} ${iconColor} flex h-11 w-11 items-center justify-center rounded-xl transition-transform group-hover:scale-105`}>
          <AppIcon icon={Icon} preset="dashboard" />
        </div>
      </div>
    </div>
  );

  if (to) {
    return <Link to={to} className="block no-underline focus:outline-none">{cardContent}</Link>;
  }

  return cardContent;
}
