import { CircleCheck, CircleX, Info, TriangleAlert, X } from 'lucide-react';
import { Toaster, toast as notify } from 'sonner';
import { Button } from './button';
import type { ControlLayoutProps } from './types';

type ToastOptions = ControlLayoutProps & {
    variant?: 'info' | 'success' | 'warning' | 'error';
    description?: string;
    duration?: number;
    compact?: boolean;
};

const icons = {
    info: Info,
    success: CircleCheck,
    warning: TriangleAlert,
    error: CircleX,
};

export function toast(
    message: string,
    {
        variant = 'info',
        description,
        duration,
        compact = false,
        size = 'md',
        gap = 'sm',
    }: ToastOptions = {},
) {
    const Icon = icons[variant];

    return notify.custom(
        (id) => (
            <div
                className="ui-toast"
                data-variant={variant}
                data-size={size}
                data-gap={gap}
            >
                <Icon size={18} aria-hidden="true" />
                <div>
                    <p className="ui-toast-title">{message}</p>
                    {description && (
                        <p className="ui-description">{description}</p>
                    )}
                </div>
                <Button
                    iconOnly
                    variant="ghost"
                    size="sm"
                    aria-label="Đóng thông báo"
                    onClick={() => notify.dismiss(id)}
                >
                    <X size={18} aria-hidden="true" />
                </Button>
            </div>
        ),
        compact
            ? {
                  duration: duration ?? 2100,
                  position: 'top-center',
                  className: 'game-toast',
              }
            : { duration },
    );
}

export function ToastViewport() {
    return (
        <Toaster
            className="ui-toast-viewport"
            position="bottom-right"
            containerAriaLabel="Thông báo"
        />
    );
}
