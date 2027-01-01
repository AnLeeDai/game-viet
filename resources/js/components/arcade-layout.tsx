import { Link, Head, usePage } from '@inertiajs/react';
import { Gamepad2, House, LogIn, UserRoundPlus } from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { home, login, register } from '@/routes';
import { index } from '@/routes/games';
import { AccountMenu } from './account-menu';
import { Button } from './button';
import { Container } from './container';
import { GameLogo } from './game-logo';
import { Stack } from './layout';
import { VietcoinBalance } from './vietcoin';

type ArcadeLayoutProps = PropsWithChildren<{
    title: string;
    activePage?: 'home' | 'games';
    boardPage?: boolean;
    phoneTable?: boolean;
}>;

export function ArcadeLayout({
    title,
    activePage,
    boardPage = false,
    phoneTable = false,
    children,
}: ArcadeLayoutProps) {
    const { auth, canRegister, vietcoinBalance } = usePage().props;

    return (
        <div
            className="portal"
            data-board-page={boardPage || undefined}
            data-phone-table={phoneTable || undefined}
        >
            <Head title={title} />
            <header className="portal-header">
                <Container className="portal-width portal-header-inner">
                    <Link className="portal-logo-link" href={home.url()}>
                        <GameLogo />
                    </Link>
                    <Stack
                        as="nav"
                        direction="row"
                        gap="none"
                        wrap={false}
                        className="portal-nav"
                        aria-label="Điều hướng chính"
                    >
                        <Link
                            href={home.url()}
                            aria-current={
                                activePage === 'home' ? 'page' : undefined
                            }
                        >
                            <House size={16} aria-hidden="true" />
                            Trang chủ
                        </Link>
                        <Link
                            href={index.url()}
                            aria-current={
                                activePage === 'games' ? 'page' : undefined
                            }
                        >
                            <Gamepad2 size={16} aria-hidden="true" />
                            Game Online
                        </Link>
                    </Stack>
                    <Stack direction="row" className="portal-account">
                        {auth.user ? (
                            <>
                                {vietcoinBalance !== null && (
                                    <VietcoinBalance
                                        balance={vietcoinBalance}
                                    />
                                )}
                                <AccountMenu name={auth.user.name} />
                            </>
                        ) : (
                            <>
                                <Button
                                    asChild
                                    variant="ghost"
                                    size="sm"
                                    icon={LogIn}
                                >
                                    <Link href={login.url()}>Đăng nhập</Link>
                                </Button>
                                {canRegister && (
                                    <Button
                                        asChild
                                        size="sm"
                                        icon={UserRoundPlus}
                                    >
                                        <Link href={register.url()}>
                                            Đăng ký
                                        </Link>
                                    </Button>
                                )}
                            </>
                        )}
                    </Stack>
                </Container>
            </header>

            <Container className="portal-width portal-content">
                {children}
            </Container>

            <footer className="portal-footer">
                <Container className="portal-width portal-footer-inner">
                    <Link className="portal-logo-link" href={home.url()}>
                        <GameLogo />
                    </Link>
                    <nav
                        className="portal-footer-links"
                        aria-label="Liên kết cuối trang"
                    >
                        <Link href={home.url()}>
                            <House size={15} aria-hidden="true" />
                            Trang chủ
                        </Link>
                        <Link href={index.url()}>
                            <Gamepad2 size={15} aria-hidden="true" />
                            Game Online
                        </Link>
                    </nav>
                    <small>© {new Date().getFullYear()} Game Việt</small>
                </Container>
            </footer>
        </div>
    );
}
