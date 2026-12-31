import { Form, Link, usePage } from '@inertiajs/react';
import * as Menu from '@radix-ui/react-dropdown-menu';
import {
    ChevronDown,
    LogOut,
    ShieldCheck,
    UserRound,
    UsersRound,
} from 'lucide-react';
import { logout } from '@/routes';
import { index as admin } from '@/routes/admin';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';
import { Button } from './button';
import { UserAvatar } from './user-avatar';

export function AccountMenu({ name }: { name: string }) {
    const { auth } = usePage().props;
    return (
        <Form
            action={logout()}
            disableWhileProcessing
            className="portal-account-form"
        >
            {({ processing, submit }) => (
                <Menu.Root>
                    <Menu.Trigger asChild>
                        <Button
                            size="sm"
                            variant="ghost"
                            className="portal-account-trigger"
                            data-account-menu=""
                            aria-label={`Tài khoản của ${name}`}
                            title={name}
                            loading={processing}
                        >
                            <UserAvatar name={name} />
                            <span className="portal-account-name">{name}</span>
                            <ChevronDown size={14} aria-hidden="true" />
                        </Button>
                    </Menu.Trigger>
                    <Menu.Portal>
                        <Menu.Content
                            className="portal-account-menu"
                            align="end"
                            sideOffset={8}
                            collisionPadding={12}
                        >
                            {auth.user?.is_admin && (
                                <Menu.Item
                                    asChild
                                    className="portal-account-option"
                                >
                                    <Link href={admin.url()}>
                                        <UsersRound
                                            size={16}
                                            aria-hidden="true"
                                        />{' '}
                                        Quản trị
                                    </Link>
                                </Menu.Item>
                            )}
                            <Menu.Item
                                asChild
                                className="portal-account-option"
                            >
                                <Link href={profile.url()}>
                                    <UserRound size={16} aria-hidden="true" />{' '}
                                    Hồ sơ
                                </Link>
                            </Menu.Item>
                            <Menu.Item
                                asChild
                                className="portal-account-option"
                            >
                                <Link href={security.url()}>
                                    <ShieldCheck size={16} aria-hidden="true" />{' '}
                                    Bảo mật
                                </Link>
                            </Menu.Item>
                            <Menu.Separator className="portal-account-menu-separator" />
                            <Menu.Item
                                className="portal-account-option"
                                data-account-logout=""
                                disabled={processing}
                                onSelect={(event) => {
                                    event.preventDefault();
                                    submit();
                                }}
                            >
                                <LogOut size={16} aria-hidden="true" />
                                {processing ? 'Đang đăng xuất…' : 'Đăng xuất'}
                            </Menu.Item>
                        </Menu.Content>
                    </Menu.Portal>
                </Menu.Root>
            )}
        </Form>
    );
}
