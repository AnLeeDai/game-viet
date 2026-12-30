import { CredentialsForm } from '@/components/account-panel';
import type { CredentialsProps } from '@/components/account-panel';

export default function Login(props: CredentialsProps) {
    return <CredentialsForm {...props} />;
}
