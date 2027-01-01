import * as Dialog from '@radix-ui/react-dialog';
import clsx from 'clsx';
import { X } from 'lucide-react';
import type { ComponentProps, ReactElement, ReactNode } from 'react';
import { Button } from './button';
import type { Size, Spacing } from './types';

type ModalProps = Omit<ComponentProps<typeof Dialog.Root>, 'modal'> & {
    trigger?: ReactElement;
    title: string | ReactElement;
    description?: string;
    footer?: ReactNode;
    closeLabel?: string;
    size?: Size;
    gap?: Spacing;
    padding?: Spacing;
    className?: string;
    onOpenAutoFocus?: ComponentProps<typeof Dialog.Content>['onOpenAutoFocus'];
};

export function Modal({
    trigger,
    title,
    description,
    footer,
    closeLabel = 'Đóng hộp thoại',
    size = 'md',
    gap = 'md',
    padding = 'lg',
    className,
    onOpenAutoFocus,
    children,
    ...props
}: ModalProps) {
    return (
        <Dialog.Root {...props}>
            {trigger && <Dialog.Trigger asChild>{trigger}</Dialog.Trigger>}
            <Dialog.Portal>
                <Dialog.Overlay className="ui-modal-overlay" />
                <Dialog.Content
                    {...(!description && { 'aria-describedby': undefined })}
                    className={clsx('ui-modal', className)}
                    data-size={size}
                    data-gap={gap}
                    data-padding={padding}
                    onOpenAutoFocus={onOpenAutoFocus}
                >
                    <header className="ui-modal-header">
                        <Dialog.Title className="ui-modal-title">
                            {title}
                        </Dialog.Title>
                        <Dialog.Close asChild>
                            <Button
                                iconOnly
                                variant="ghost"
                                size="sm"
                                aria-label={closeLabel}
                            >
                                <X size={18} aria-hidden="true" />
                            </Button>
                        </Dialog.Close>
                    </header>
                    {description && (
                        <Dialog.Description className="ui-description">
                            {description}
                        </Dialog.Description>
                    )}
                    {children}
                    {footer != null && (
                        <footer className="ui-modal-footer">{footer}</footer>
                    )}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

export const ModalClose = Dialog.Close;
