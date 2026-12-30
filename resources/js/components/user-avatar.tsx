import { UserRound } from 'lucide-react';

function avatarInitials(name: string) {
    const words = name
        .normalize('NFC')
        .match(/[\p{L}\p{N}][\p{L}\p{N}\p{M}]*/gu);
    if (!words?.length) return '';

    const first = words[0].match(/[\p{L}\p{N}]\p{M}*/gu) ?? [];
    const last =
        words.length > 1
            ? words.at(-1)?.match(/^[\p{L}\p{N}]\p{M}*/u)?.[0]
            : first[1];
    return `${first[0] ?? ''}${last ?? ''}`.toLocaleUpperCase('vi');
}

function avatarTone(name: string) {
    let tone = 0;
    for (const character of name
        .normalize('NFC')
        .trim()
        .toLocaleLowerCase('vi')) {
        tone = (tone * 31 + (character.codePointAt(0) ?? 0)) % 4;
    }
    return tone;
}

export function UserAvatar({
    name,
    size = 'sm',
}: {
    name: string;
    size?: 'sm' | 'lg';
}) {
    const initials = avatarInitials(name);
    return (
        <span
            className="ui-user-avatar"
            data-size={size}
            data-tone={avatarTone(name)}
            aria-hidden="true"
        >
            {initials || <UserRound size="55%" />}
        </span>
    );
}
