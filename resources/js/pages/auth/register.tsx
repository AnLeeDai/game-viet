import { CredentialsForm } from '@/components/account-panel';
import type { CredentialsProps } from '@/components/account-panel';

export default function Register(props: CredentialsProps) {
    return <CredentialsForm {...props} registering />;
}
