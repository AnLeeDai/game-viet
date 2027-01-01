import { Link, Form, usePage } from '@inertiajs/react';
import { KeyRound, MailCheck, Save, Send, UserRound } from 'lucide-react';
import { Button, Input, Stack, Text } from '@/components';
import { AccountPanel, AccountStatus } from '@/components/account-panel';
import { FormError } from '@/components/form-error';
import { UserAvatar } from '@/components/user-avatar';
import { useValidatedForm } from '@/hooks/use-validated-form';
import {
    displayNameRules,
    playerNameRules,
    emailRules,
} from '@/lib/validation';
import { update } from '@/routes/profile';
import { edit as security } from '@/routes/security';

type ProfileProps = {
    verification: { notice: string; send: string } | null;
    status?: string | null;
};

type ProfileValues = {
    name: string;
    email: string;
};

export default function Profile({ verification, status }: ProfileProps) {
    const { user } = usePage().props.auth;
    const { form, formProps } = useValidatedForm<ProfileValues>(update(), {
        name: user?.name ?? '',
        email: user?.email ?? '',
    });
    const {
        register,
        formState: { errors, isSubmitting, isSubmitSuccessful },
    } = form;

    if (!user) {
        return null;
    }

    return (
        <AccountPanel title="Hồ sơ tài khoản" icon={UserRound}>
            <Stack
                direction="row"
                wrap={false}
                className="portal-profile-avatar"
            >
                <UserAvatar name={user.name} size="lg" />
                <Stack gap="none">
                    <Text weight="bold">Ảnh đại diện</Text>
                    <Text size="sm" tone="muted">
                        Chữ cái đầu từ tên hiển thị.
                    </Text>
                </Stack>
            </Stack>
            <form
                className="portal-form"
                {...formProps}
                aria-busy={isSubmitting}
            >
                <FormError message={errors.root?.server?.message} />
                <Input
                    label="Tên hiển thị"
                    icon={UserRound}
                    autoComplete="name"
                    defaultValue={user.name}
                    aria-required="true"
                    error={errors.name?.message}
                    {...register(
                        'name',
                        user?.is_admin ? displayNameRules : playerNameRules,
                    )}
                />
                <Input
                    label="Email"
                    type="email"
                    autoComplete="email"
                    defaultValue={user.email}
                    aria-required="true"
                    error={errors.email?.message}
                    {...register('email', emailRules)}
                />
                <Button
                    type="submit"
                    fullWidth
                    icon={Save}
                    loading={isSubmitting}
                >
                    {isSubmitting ? 'Đang lưu…' : 'Lưu hồ sơ'}
                </Button>
                {isSubmitSuccessful && !isSubmitting && (
                    <AccountStatus>Đã lưu hồ sơ.</AccountStatus>
                )}
            </form>
            {verification ? (
                <>
                    <p className="portal-muted">
                        Email hiện tại chưa được xác nhận.
                    </p>
                    {status === 'verification-link-sent' && (
                        <AccountStatus>
                            Đã gửi lại email xác nhận.
                        </AccountStatus>
                    )}
                    <Form
                        action={verification.send}
                        method="post"
                        disableWhileProcessing
                    >
                        {({ processing }) => (
                            <Button
                                type="submit"
                                variant="outline"
                                icon={Send}
                                loading={processing}
                            >
                                Gửi lại email xác nhận
                            </Button>
                        )}
                    </Form>
                    <Link
                        className="portal-text-link portal-inline-icon"
                        href={verification.notice}
                    >
                        <MailCheck size={15} aria-hidden="true" />
                        Theo dõi xác nhận email
                    </Link>
                </>
            ) : (
                <Link
                    className="portal-text-link portal-inline-icon"
                    href={security.url()}
                >
                    <KeyRound size={15} aria-hidden="true" />
                    Đổi mật khẩu
                </Link>
            )}
        </AccountPanel>
    );
}
