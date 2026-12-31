import { Link, Form, usePage } from '@inertiajs/react';
import { Check, Gamepad2, ShieldCheck, UserRound, X } from 'lucide-react';
import { Button, Card, Stack, Text } from '@/components';
import { ArcadeLayout } from '@/components/arcade-layout';
import { index as games } from '@/routes/games';
import { accept, decline } from '@/routes/invitations';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';

type Invitation = {
    code: string;
    inviterName: string;
    team: { name: string };
};

export default function Dashboard({
    pendingInvitations,
}: {
    pendingInvitations: Invitation[];
}) {
    const { user } = usePage().props.auth;

    if (!user) {
        return null;
    }

    return (
        <ArcadeLayout title="Tài khoản">
            <Stack gap="lg" className="portal-dashboard">
                <Card aria-labelledby="dashboard-title">
                    <Stack gap="xs">
                        <Text
                            as="h1"
                            size="xl"
                            weight="bold"
                            id="dashboard-title"
                        >
                            Xin chào, {user.name}
                        </Text>
                        <Text tone="muted">{user.email}</Text>
                    </Stack>
                    <Stack direction="row">
                        <Button asChild icon={Gamepad2}>
                            <Link href={games.url()}>Chơi game</Link>
                        </Button>
                        <Button asChild variant="outline" icon={UserRound}>
                            <Link href={profile.url()}>Hồ sơ</Link>
                        </Button>
                        <Button asChild variant="outline" icon={ShieldCheck}>
                            <Link href={security.url()}>Bảo mật</Link>
                        </Button>
                    </Stack>
                </Card>
                {pendingInvitations.length > 0 && (
                    <Card title="Lời mời tham gia nhóm">
                        {pendingInvitations.map(
                            ({ code, team, inviterName }) => (
                                <Card key={code} tone="subtle" padding="md">
                                    <Text>
                                        <strong>{inviterName}</strong> đã mời
                                        bạn tham gia{' '}
                                        <strong>{team.name}</strong>.
                                    </Text>
                                    <Stack direction="row" gap="sm">
                                        <Form
                                            action={accept(code)}
                                            disableWhileProcessing
                                        >
                                            {({ processing }) => (
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    icon={Check}
                                                    loading={processing}
                                                >
                                                    Chấp nhận
                                                </Button>
                                            )}
                                        </Form>
                                        <Form
                                            action={decline(code)}
                                            disableWhileProcessing
                                        >
                                            {({ processing }) => (
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="outline"
                                                    icon={X}
                                                    loading={processing}
                                                >
                                                    Từ chối
                                                </Button>
                                            )}
                                        </Form>
                                    </Stack>
                                </Card>
                            ),
                        )}
                    </Card>
                )}
            </Stack>
        </ArcadeLayout>
    );
}
