import { CircleAlert } from 'lucide-react';

export function FormError({ id, message }: { id?: string; message?: string }) {
    return message ? (
        <p className="ui-error" id={id} role="alert">
            <CircleAlert aria-hidden="true" />
            {message}
        </p>
    ) : null;
}
