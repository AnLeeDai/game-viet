export const emailRules = {
    required: 'Nhập địa chỉ email.',
    maxLength: {
        value: 255,
        message: 'Địa chỉ email tối đa 255 ký tự.',
    },
    pattern: {
        value: /^[^\s@]+@[^\s@]+\.[^\s@]+$/,
        message: 'Nhập địa chỉ email hợp lệ.',
    },
};

export const displayNameRules = {
    required: 'Nhập tên hiển thị.',
    maxLength: {
        value: 255,
        message: 'Tên hiển thị tối đa 255 ký tự.',
    },
    setValueAs: (value: string) => value.trim(),
};

export const playerNameRules = {
    ...displayNameRules,
    validate: (value: string) => {
        const key = value
            .normalize('NFKD')
            .toLowerCase()
            .replace(/[аα@4]/gu, 'a')
            .replace(/[еε3]/gu, 'e')
            .replace(/[іι1!]/gu, 'i')
            .replace(/м/gu, 'm')
            .replace(/ν/gu, 'v')
            .replace(/ɡ/gu, 'g')
            .replace(/[ԁđ]/gu, 'd')
            .replace(/[τт7]/gu, 't')
            .replace(/[^a-z]/g, '');
        return (
            (/[\p{L}\p{N}]/u.test(value) &&
                !/a+d+m+[il]+n+|g+a+m+e+v+[il]+e+t+|quantrivien|^quantri$|bandieuhanh|banquantri|^qtv$/.test(
                    key,
                )) ||
            'Chọn tên người chơi khác. Tên này dễ bị nhầm với quản trị viên Game Việt.'
        );
    },
};
