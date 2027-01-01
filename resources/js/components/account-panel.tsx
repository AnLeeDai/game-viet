import { Link, usePage } from '@inertiajs/react';
import {
    AtSign,
    CircleCheck,
    Gift,
    KeyRound,
    LogIn,
    UserRound,
    UserRoundPlus,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { FormProvider } from 'react-hook-form';
import { useValidatedForm } from '@/hooks/use-validated-form';
import { playerNameRules, emailRules } from '@/lib/validation';
import { login, register } from '@/routes';
import { store as signIn } from '@/routes/login';
import { request as requestPassword } from '@/routes/password';
import { store as signUp } from '@/routes/register';
import { ArcadeLayout } from './arcade-layout';
import { Button } from './button';
import { Card } from './card';
import { Checkbox } from './checkbox';
import { FormError } from './form-error';
import { Input } from './input';
import { PasswordFields } from './password-fields';
import { coinAmount } from './vietcoin';

export function AccountPanel({
    title,
    description,
    icon: Icon,
    children,
}: PropsWithChildren<{
    title: string;
    description?: string;
    icon?: LucideIcon;
}>) {
    return (
        <ArcadeLayout title={title}>
            <div className="club-auth">
                <div className="club-auth-art" aria-hidden>
                    <img
                        className="game-art"
                        src="/images/games/bi-a.jpg"
                        alt=""
                    />
                    <strong>Game Việt</strong>
                    <span>Chơi cùng bạn bè</span>
                </div>
                <Card className="portal-panel" aria-labelledby="account-title">
                    <div className="portal-account-heading">
                        {Icon && (
                            <span className="portal-account-icon">
                                <Icon size={20} aria-hidden="true" />
                            </span>
                        )}
                        <h1 className="portal-section-title" id="account-title">
                            {title}
                        </h1>
                    </div>
                    {description && (
                        <p className="portal-muted">{description}</p>
                    )}
                    {children}
                </Card>
            </div>
        </ArcadeLayout>
    );
}

export function AccountStatus({ children }: PropsWithChildren) {
    return (
        <p className="portal-status" role="status">
            <CircleCheck size={16} aria-hidden="true" />
            {children}
        </p>
    );
}

export type CredentialsProps = {
    welcomeAmount?: number;
    teamInvitation?: { code: string; teamName: string } | null;
    passwordRules?: string;
    canResetPassword?: boolean;
    status?: string | null;
};

type CredentialsValues = {
    name: string;
    email: string;
    password: string;
    password_confirmation: string;
    remember: boolean;
    invitation: string;
};

export function CredentialsForm({
    registering = false,
    welcomeAmount,
    teamInvitation,
    passwordRules,
    canResetPassword,
    status,
}: CredentialsProps & { registering?: boolean }) {
    const title = registering ? 'Đăng ký' : 'Đăng nhập';
    const { canRegister } = usePage().props;
    const accountLink = teamInvitation
        ? { query: { invitation: teamInvitation.code } }
        : undefined;
    const { form, formProps } = useValidatedForm<CredentialsValues>(
        registering ? signUp() : signIn(),
        {
            name: '',
            email: '',
            password: '',
            password_confirmation: '',
            remember: false,
            invitation: teamInvitation?.code ?? '',
        },
        { resetOnError: ['password', 'password_confirmation'] },
    );
    const {
        register: field,
        formState: { errors, isSubmitting },
    } = form;
    const submittingLabel = registering
        ? 'Đang tạo tài khoản…'
        : 'Đang đăng nhập…';

    return (
        <AccountPanel title={title} icon={registering ? UserRoundPlus : LogIn}>
            {registering && welcomeAmount && (
                <p className="portal-status portal-inline-icon">
                    <Gift size={17} aria-hidden="true" />
                    Nhận {coinAmount(welcomeAmount)} khi đăng ký
                </p>
            )}
            {status && (
                <AccountStatus>
                    Mật khẩu đã được đặt lại. Bạn có thể đăng nhập bằng mật khẩu
                    mới.
                </AccountStatus>
            )}
            {teamInvitation && (
                <p className="portal-muted">
                    Bạn được mời tham gia {teamInvitation.teamName}.
                </p>
            )}
            <FormProvider {...form}>
                <form
                    className="portal-form"
                    {...formProps}
                    aria-busy={isSubmitting}
                >
                    <FormError
                        message={
                            errors.root?.server?.message ??
                            errors.invitation?.message
                        }
                    />
                    {teamInvitation && (
                        <input
                            type="hidden"
                            value={teamInvitation.code}
                            {...field('invitation')}
                        />
                    )}
                    {registering && (
                        <Input
                            label="Tên hiển thị"
                            icon={UserRound}
                            autoComplete="name"
                            aria-required="true"
                            error={errors.name?.message}
                            {...field('name', playerNameRules)}
                        />
                    )}
                    <Input
                        label={
                            registering ? 'Email' : 'Email hoặc tên đăng nhập'
                        }
                        type={registering ? 'email' : 'text'}
                        icon={registering ? undefined : AtSign}
                        autoComplete={registering ? 'email' : 'username'}
                        aria-required="true"
                        error={errors.email?.message}
                        {...field(
                            'email',
                            registering
                                ? emailRules
                                : {
                                      required:
                                          'Nhập email hoặc tên đăng nhập.',
                                      maxLength: emailRules.maxLength,
                                      setValueAs: (value: string) =>
                                          value.trim(),
                                  },
                        )}
                    />
                    {registering ? (
                        <PasswordFields
                            label="Mật khẩu"
                            rules={passwordRules}
                        />
                    ) : (
                        <Input
                            label="Mật khẩu"
                            type="password"
                            autoComplete="current-password"
                            aria-required="true"
                            error={errors.password?.message}
                            {...field('password', {
                                required: 'Nhập mật khẩu.',
                            })}
                        />
                    )}
                    {!registering && (
                        <div className="portal-account-options">
                            <Checkbox
                                label="Ghi nhớ đăng nhập"
                                size="sm"
                                {...field('remember')}
                            />
                            {canResetPassword && (
                                <Link
                                    className="portal-text-link portal-inline-icon"
                                    href={requestPassword.url()}
                                >
                                    <KeyRound size={14} aria-hidden="true" />
                                    Quên mật khẩu?
                                </Link>
                            )}
                        </div>
                    )}
                    <Button
                        type="submit"
                        fullWidth
                        icon={registering ? UserRoundPlus : LogIn}
                        loading={isSubmitting}
                    >
                        {isSubmitting ? submittingLabel : title}
                    </Button>
                </form>
            </FormProvider>
            {(registering || canRegister) && (
                <p className="portal-muted portal-account-alternative">
                    {registering ? 'Đã có tài khoản?' : 'Chưa có tài khoản?'}{' '}
                    <Link
                        className="portal-text-link portal-inline-icon"
                        href={
                            registering
                                ? login.url(accountLink)
                                : register.url(accountLink)
                        }
                    >
                        {registering ? (
                            <LogIn size={15} aria-hidden="true" />
                        ) : (
                            <UserRoundPlus size={15} aria-hidden="true" />
                        )}
                        {registering ? 'Đăng nhập' : 'Đăng ký'}
                    </Link>
                </p>
            )}
        </AccountPanel>
    );
}
