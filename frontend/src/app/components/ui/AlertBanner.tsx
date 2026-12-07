import { Link } from 'react-router';
import { AppIcon } from './AppIcon';

interface AlertBannerProps {
  variant?: 'info' | 'warning' | 'danger';
  message: string;
  actionLabel?: string;
  actionTo?: string;
  onDismiss?: () => void;
}

export function AlertBanner({ variant = 'info', message, actionLabel, actionTo, onDismiss }: AlertBannerProps) {
  const config = {
    info: {
      iconName: 'info' as const,
      bgColor: 'bg-accent-bg',
      textColor: 'text-accent',
      borderColor: 'border-accent/20'
    },
    warning: {
      iconName: 'warning' as const,
      bgColor: 'bg-warning-bg',
      textColor: 'text-warning',
      borderColor: 'border-warning/20'
    },
    danger: {
      iconName: 'danger' as const,
      bgColor: 'bg-destructive-bg',
      textColor: 'text-destructive',
      borderColor: 'border-destructive/20'
    }
  };

  const { iconName, bgColor, textColor, borderColor } = config[variant];

  return (
    <div className={`${bgColor} ${borderColor} border rounded-2xl px-4 py-3 flex items-center gap-3 shadow-xs`}>
      <AppIcon name={iconName} preset="button" className={textColor} />
      <p className={`flex-1 text-sm font-medium ${textColor}`}>{message}</p>
      {actionLabel && actionTo && (
        <Link
          to={actionTo}
          className={`shrink-0 inline-flex items-center gap-1 rounded-xl px-3 py-1.5 text-xs font-bold ${textColor} bg-card/85 hover:bg-card shadow-xs transition-colors whitespace-nowrap`}
        >
          {actionLabel}
        </Link>
      )}
      {onDismiss && (
        <button onClick={onDismiss} className={`${textColor} hover:opacity-70 transition-opacity`}>
          <AppIcon name="close" size={16} />
        </button>
      )}
    </div>
  );
}
