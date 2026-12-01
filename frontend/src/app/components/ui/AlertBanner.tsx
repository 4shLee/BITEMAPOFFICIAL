import { AlertCircle, AlertTriangle, Info, X } from 'lucide-react';
import { Link } from 'react-router';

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
      icon: Info,
      bgColor: 'bg-accent-bg',
      textColor: 'text-accent',
      borderColor: 'border-accent/20'
    },
    warning: {
      icon: AlertTriangle,
      bgColor: 'bg-warning-bg',
      textColor: 'text-warning',
      borderColor: 'border-warning/20'
    },
    danger: {
      icon: AlertCircle,
      bgColor: 'bg-destructive-bg',
      textColor: 'text-destructive',
      borderColor: 'border-destructive/20'
    }
  };

  const { icon: Icon, bgColor, textColor, borderColor } = config[variant];

  return (
    <div className={`${bgColor} ${borderColor} border rounded-xl px-4 py-3 flex items-center gap-3`}>
      <Icon className={`w-5 h-5 ${textColor} flex-shrink-0`} />
      <p className={`flex-1 text-sm font-medium ${textColor}`}>{message}</p>
      {actionLabel && actionTo && (
        <Link
          to={actionTo}
          className={`shrink-0 inline-flex items-center gap-1 rounded-lg px-2.5 py-1 text-xs font-bold ${textColor} bg-white/70 hover:bg-white transition-colors whitespace-nowrap`}
        >
          {actionLabel}
        </Link>
      )}
      {onDismiss && (
        <button onClick={onDismiss} className={`${textColor} hover:opacity-70 transition-opacity`}>
          <X className="w-4 h-4" />
        </button>
      )}
    </div>
  );
}
